<?php

namespace TarkvaAit\Import\File;

use TarkvaAit\Export\Formats;
use TarkvaAit\Export\Unit;
use TarkvaAit\Import\ImportManager;
use TarkvaAit\Import\ImportOptions;
use TarkvaAit\Import\ImportReport;
use TarkvaAit\Import\ImportSource;
use TarkvaAit\Language\Language;
use TarkvaAit\Plugin;
use TarkvaAit\Store\Schema;
use TarkvaAit\Store\Status;
use TarkvaAit\Store\Text;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- plugin-owned tables (Schema::table()); values always go through $wpdb->prepare().

final class FileSource implements ImportSource {

	public const ID = 'file';

	public const ENGINE = 'file';

	public const WOULD_WRITE     = 'would_write';
	public const MATCHED_BY_TEXT = 'matched_by_text';

	private const BATCH = 500;

	/** @var array<string, ?Language> */
	private array $langs = array();

	/**
	 * @param string $path
	 * @param string $name
	 * @param string $lang
	 * @param string $format
	 */
	public function __construct(
		private readonly Plugin $plugin,
		private readonly string $path,
		private readonly string $name = '',
		private readonly string $lang = '',
		private readonly string $format = '',
		private readonly bool $restore = false,
	) {}

	/** @param callable(string, int, int):void|null $progress */
	public static function import( Plugin $plugin, self $source, ImportOptions $o, ?callable $progress = null ): ImportReport {
		if ( $o->dry_run ) {
			return $source->plan( $o );
		}
		$add = static fn( mixed $sources ): array => array_merge( (array) $sources, array( $source ) );
		add_filter( 'tarkva_ait_import_sources', $add, PHP_INT_MAX );
		try {
			return ( new ImportManager( $plugin ) )->run( self::ID, $o, $progress );
		} finally {
			remove_filter( 'tarkva_ait_import_sources', $add, PHP_INT_MAX );
		}
	}

	public function id(): string {
		return self::ID;
	}

	public function label(): string {
		return __( 'Translation file', 'tarkva-ai-translations' );
	}

	public function detect(): bool {
		return is_readable( $this->path ) && null !== Formats::for_file( $this->path, $this->name, $this->format );
	}

	public function describe(): array {
		$format = Formats::for_file( $this->path, $this->name, $this->format );
		return array(
			'file'   => wp_basename( '' !== $this->name ? $this->name : $this->path ),
			'format' => $format ? $format->id() : '',
			'size'   => is_readable( $this->path ) ? (int) filesize( $this->path ) : 0,
		);
	}

	public function plan( ImportOptions $o, ?callable $progress = null ): ImportReport {
		return $this->execute( new ImportOptions( true, $o->langs, $o->limit, $o->force, $o->steps, $o->examples, $o->sync, $o->run_id ), $progress );
	}

	public function run( ImportOptions $o, ?callable $progress = null ): ImportReport {
		return $this->execute( $o, $progress );
	}

	public function verify(): array {
		$d = $this->describe();
		return array(
			array(
				'check'  => 'file readable',
				'ok'     => $this->detect(),
				'detail' => sprintf( '%s (%s, %d bytes)', $d['file'], $d['format'] ?: 'unknown format', $d['size'] ),
			),
		);
	}

	/** @param callable(string, int, int):void|null $progress */
	private function execute( ImportOptions $o, ?callable $progress ): ImportReport {
		$report = new ImportReport( self::ID, $o->dry_run, $o->examples );
		$format = is_readable( $this->path ) ? Formats::for_file( $this->path, $this->name, $this->format ) : null;
		$report->set( 'file', $this->describe() );
		$source_lang = $this->plugin->registry()->source();
		if ( ! $format || ! $source_lang ) {
			$report->error( ! $source_lang ? 'No source language is configured.' : 'The file cannot be read or its format is not supported (CSV, JSON, XLIFF).' );
			$report->finish();
			return $report;
		}

		$batch = array();
		$n     = 0;
		try {
			foreach ( $format->read( $this->path ) as $unit ) {
				if ( $o->limit > 0 && $n >= $o->limit ) {
					break;
				}
				$batch[] = $unit;
				++$n;
				if ( count( $batch ) >= self::BATCH ) {
					$this->process( $batch, $source_lang, $o, $report );
					$batch = array();
					if ( $progress ) {
						$progress( 'units', $n, 0 );
					}
				}
			}
			if ( $batch ) {
				$this->process( $batch, $source_lang, $o, $report );
			}
		} catch ( \RuntimeException $e ) {
			$report->error( $e->getMessage() . ( $n ? sprintf( ' (after %d units)', $n ) : '' ) );
		}
		$report->set( 'units', $n );
		if ( 0 === $n && ! $report->has_errors() ) {
			$report->warn( 'The file contains no translation units.' );
		}
		$report->finish();
		return $report;
	}

	/** @param Unit[] $units */
	private function process( array $units, Language $source_lang, ImportOptions $o, ImportReport $report ): void {
		global $wpdb;

		$todo   = array();
		$hashes = array();
		foreach ( $units as $i => $unit ) {
			$code = '' !== $this->lang ? $this->lang : $unit->target_lang;
			$lang = $this->language( $code );
			if ( ! $lang ) {
				$report->reject( '' !== $code ? $code : '?', 'unknown_language', $unit->key() );
				continue;
			}
			if ( ! $o->wants_lang( $lang->locale ) ) {
				$report->skip( $lang->locale, 'other_language' );
				continue;
			}
			if ( '' === trim( $unit->translation ) ) {
				$report->skip( $lang->locale, 'untranslated' );
				continue;
			}
			$cands = array();
			if ( preg_match( '/^[0-9a-f]{32}$/', $unit->id ) ) {
				$cands[] = (string) hex2bin( $unit->id );
			}
			if ( '' !== trim( $unit->source ) ) {
				$fmt     = Unit::format_id( $unit->format );
				$formats = $fmt ? array( $fmt ) : array_values( Unit::FORMATS );
				foreach ( array( $source_lang->id, 0 ) as $lid ) {
					foreach ( $formats as $f ) {
						$cands[] = Text::hash( Text::normalize( $unit->source, $f ), $f, $lid );
					}
				}
			}
			if ( ! $cands ) {
				$report->reject( $lang->locale, 'no_id_or_source', $unit->key() );
				continue;
			}
			$todo[ $i ] = array( $unit, $lang, $cands );
			foreach ( $cands as $h ) {
				$hashes[ $h ] = true;
			}
		}
		if ( ! $todo ) {
			return;
		}

		$by_hash = array();
		foreach ( array_chunk( array_keys( $hashes ), 1000 ) as $chunk ) {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, hash, format, text FROM %i WHERE hash IN (' . implode( ',', array_fill( 0, count( $chunk ), '%s' ) ) . ')', array_merge( array( Schema::table( 'sources' ) ), array_map( 'strval', $chunk ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- a list of %s placeholders.
			foreach ( (array) $rows as $r ) {
				$by_hash[ (string) $r->hash ] = $r;
			}
		}

		$matched = array();
		$need    = array();
		$plural  = array();
		foreach ( $todo as $i => [ $unit, $lang, $cands ] ) {
			$hit = null;
			$pos = 0;
			foreach ( $cands as $k => $h ) {
				if ( isset( $by_hash[ $h ] ) ) {
					$hit = $by_hash[ $h ];
					$pos = $k;
					break;
				}
			}
			if ( ! $hit ) {
				$report->reject( $lang->locale, 'source_not_found', $unit->key() . ' ' . mb_substr( $unit->source, 0, 60 ) );
				continue;
			}
			$by_text                           = $pos > 0 || ! preg_match( '/^[0-9a-f]{32}$/', $unit->id );
			$matched[ $i ]                     = array( $unit, $lang, $hit, $by_text );
			$need[ $lang->id ][ (int) $hit->id ] = true;
			if ( $unit->form > 0 ) {
				$plural[ (int) $hit->id ] = true;
			}
		}

		$plurals = array();
		if ( $plural ) {
			$ids = array_keys( $plural );
			foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT g.source_id, s.text FROM %i g JOIN %i s ON s.id = g.plural_source_id WHERE g.source_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( Schema::table( 'gettext_keys' ), Schema::table( 'sources' ) ), $ids ) ) ) as $r ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- a list of %d placeholders.
				$plurals[ (int) $r->source_id ] = (string) $r->text;
			}
		}
		$existing = array();
		foreach ( $need as $lang_id => $set ) {
			$ids = array_keys( $set );
			foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT source_id, form, text, status FROM %i WHERE lang_id = %d AND context_id = 0 AND source_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( Schema::table( 'translations' ), $lang_id ), $ids ) ) ) as $r ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- a list of %d placeholders.
				$existing[ $lang_id ][ (int) $r->source_id ][ (int) $r->form ] = array( (string) $r->text, (int) $r->status );
			}
		}

		$store = $this->plugin->get( 'text_store' );
		foreach ( $matched as [ $unit, $lang, $src, $by_text ] ) {
			$sid    = (int) $src->id;
			$fmt    = (int) $src->format;
			$locale = $lang->locale;
			if ( $unit->form > 0 && ! isset( $plurals[ $sid ] ) ) {
				$report->reject( $locale, 'not_a_plural', $unit->key() );
				continue;
			}
			$source_text = $unit->form > 0 ? $plurals[ $sid ] : (string) $src->text;
			$text        = str_replace( array( "\r\n", "\r" ), "\n", $unit->translation );
			$want        = $this->restore ? (int) ( Unit::STATUSES[ $unit->status ] ?? Status::HUMAN ) : ( 'locked' === $unit->status ? Status::LOCKED : Status::HUMAN );
			$cur         = $existing[ $lang->id ][ $sid ][ $unit->form ] ?? null;
			if ( $cur && $cur[0] === $text && ( Status::LOCKED !== $want || Status::LOCKED === $cur[1] ) ) {
				$report->add( $locale, ImportReport::MAPPED );
				$report->add( $locale, ImportReport::UNCHANGED );
				continue;
			}
			if ( $cur && Status::LOCKED === $cur[1] && ! $o->force ) {
				$report->add( $locale, ImportReport::KEPT_LOCAL_EDIT, 1, $unit->key() . ': ' . mb_substr( $cur[0], 0, 80 ) );
				continue;
			}
			$errors = $this->restore ? array() : UnitValidator::check( $source_text, $text, $fmt, $locale );
			if ( $errors ) {
				$report->reject( $locale, 'invalid', $unit->key() . ': ' . $errors[0] );
				continue;
			}
			if ( Text::FORMAT_HTML === $fmt || Text::FORMAT_HTML === Text::format_of( $source_text ) || Text::FORMAT_HTML === Text::format_of( $text ) ) {
				$text = \TarkvaAit\Store\Kses::filter( $text, $source_text );
			}
			$report->add( $locale, ImportReport::MAPPED );
			if ( $by_text ) {
				$report->add( $locale, self::MATCHED_BY_TEXT );
			}
			if ( $cur && $cur[0] === $text && ( Status::LOCKED !== $want || Status::LOCKED === $cur[1] ) ) {
				$report->add( $locale, ImportReport::UNCHANGED );
				continue;
			}
			$existing[ $lang->id ][ $sid ][ $unit->form ] = array( $text, $want );
			if ( $o->dry_run ) {
				$report->add( $locale, self::WOULD_WRITE, 1, $unit->key() . ': ' . mb_substr( $text, 0, 80 ) );
				continue;
			}
			$store->save_translation( $sid, $lang->id, $text, $want, self::ENGINE, null, 0, $unit->form );
			if ( 0 === $unit->form ) {
				$wpdb->query( $wpdb->prepare( 'UPDATE %i SET state = 2, updated_at = %s WHERE source_id = %d AND lang_id = %d AND state IN (0, 4)', Schema::table( 'queue' ), current_time( 'mysql', true ), $sid, $lang->id ) );
			}
			$report->add( $locale, ImportReport::WRITTEN, 1, $unit->key() . ': ' . mb_substr( $text, 0, 80 ) );
		}
	}

	private function language( string $code ): ?Language {
		$code = trim( $code );
		if ( '' === $code ) {
			return null;
		}
		if ( ! array_key_exists( $code, $this->langs ) ) {
			$registry = $this->plugin->registry();
			$lang     = $registry->by_locale( $code ) ?? $registry->by_locale( str_replace( '-', '_', $code ) );
			if ( ! $lang ) {
				foreach ( $registry->targets() as $t ) {
					$codes = array_map( 'strtolower', array_merge( $t->hreflang_codes(), array( $t->locale, str_replace( '_', '-', $t->locale ) ) ) );
					if ( in_array( strtolower( $code ), $codes, true ) ) {
						$lang = $t;
						break;
					}
				}
			}
			$this->langs[ $code ] = $lang && ! $lang->is_source() ? $lang : null;
		}
		return $this->langs[ $code ];
	}
}
