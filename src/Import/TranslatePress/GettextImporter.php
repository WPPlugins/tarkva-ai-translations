<?php

namespace TarkvaAit\Import\TranslatePress;

use TarkvaAit\Gettext\GettextLayer;
use TarkvaAit\Gettext\Overrides;
use TarkvaAit\Import\ImportMap;
use TarkvaAit\Import\ImportOptions;
use TarkvaAit\Import\ImportReport;
use TarkvaAit\Import\JunkFilter;
use TarkvaAit\Store\Schema;
use TarkvaAit\Store\Text;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- the importer reads the source plugin's tables (no API exists for them) and writes plugin-owned tables (Schema::table()); values always go through $wpdb->prepare().

final class GettextImporter {

	private const BATCH = 2000;

	private const EMPTY_CONTEXT = 'trp_context';

	/** @var array<string, int> */
	private array $keys = array();

	private int $written = 0;

	private ?\Closure $progress;

	/**
	 * @param string[] $excluded_domains
	 * @param string[] $source_domains
	 * @param array<int, array{string:string, domain:string}> $excluded_strings
	 * @param callable(string, int, int):void|null $progress
	 */
	public function __construct(
		private readonly TrpData $data,
		private readonly Writer $writer,
		private readonly ImportReport $report,
		private readonly JunkFilter $junk,
		private readonly ImportOptions $o,
		private readonly array $excluded_domains = array(),
		private readonly array $source_domains = array(),
		private readonly array $excluded_strings = array(),
		?callable $progress = null,
	) {
		$this->progress = null === $progress ? null : \Closure::fromCallable( $progress );
	}

	public static function key( string $domain, string $context, string $msgid, ?string $plural ): string {
		return hash( 'xxh128', $domain . "\0" . $context . "\0" . $msgid . "\0" . (string) $plural, true );
	}

	/**
	 * @param array{id:int, alphabet:string} $lang
	 * @param bool $as_overrides
	 */
	public function import( string $locale, string $table, array $lang, int $source_lang_id, bool $as_overrides = false ): void {
		global $wpdb;
		$ot      = $this->data->prefix() . 'gettext_original_strings';
		$join    = $this->data->has_table( $ot ) && $this->data->has_column( $table, 'original_id' );

		$total = $this->data->row_count( $table );
		$limit = $this->o->limit > 0 ? min( $this->o->limit, $total ) : $total;
		$read  = 0;
		$last  = 0;
		$this->writer->map()->load( $table . ':' );
		while ( $read < $limit ) {
			$batch = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE id > %d ORDER BY id LIMIT %d', $table, $last, min( self::BATCH, $limit - $read ) ) );
			if ( ! $batch ) {
				break;
			}
			$originals = array();
			$oids      = array_values( array_unique( array_filter( array_map( static fn( object $r ): int => (int) ( $r->original_id ?? 0 ), $batch ) ) ) );
			if ( $join && $oids ) {
				// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- a list of %d placeholders
				foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $oids ), '%d' ) ) . ')', array_merge( array( $ot ), $oids ) ) ) as $o ) {
					$originals[ (int) $o->id ] = $o;
				}
			}
			foreach ( $batch as $r ) {
				$o                  = $originals[ (int) ( $r->original_id ?? 0 ) ] ?? null;
				$r->original        = $o->original ?? $r->original;
				$r->domain          = $o->domain ?? ( $r->domain ?? null );
				$r->plural_form     = (int) ( $r->plural_form ?? 0 );
				$r->context         = $o->context ?? null;
				$r->original_plural = $o->original_plural ?? null;
			}
			foreach ( $batch as $r ) {
				++$read;
				$last = (int) $r->id;
				$this->row( $locale, $table, $lang, $source_lang_id, $r, $as_overrides );
			}
			if ( $this->progress ) {
				( $this->progress )( "gettext:$locale", $read, $limit );
			}
		}
		$this->report->add( $locale, 'gettext_rows', $read );
		$this->writer->flush();
	}

	public function wrote(): bool {
		return $this->written > 0;
	}

	/** @param array{id:int, alphabet:string} $lang */
	private function row( string $locale, string $table, array $lang, int $source_lang_id, object $r, bool $as_overrides = false ): void {
		$status     = (int) $r->status;
		$translated = HtmlSegments::strip_markers( (string) $r->translated );
		$msgid      = (string) $r->original;
		$domain     = (string) $r->domain;
		if ( TrpData::FROM_LANGUAGE_FILE === $status ) {
			$this->report->skip( $locale, 'from_language_file' );
			return;
		}
		if ( '' === trim( $translated ) || null === Writer::status( $status ) ) {
			$this->report->skip( $locale, 0 === $status || '' === trim( $translated ) ? 'untranslated' : 'status_' . $status );
			return;
		}
		if ( '' === $msgid ) {
			$this->report->skip( $locale, 'empty_original' );
			return;
		}
		if ( in_array( $domain, $this->excluded_domains, true ) ) {
			$this->report->skip( $locale, 'excluded_domain', 1, $domain );
			return;
		}
		if ( in_array( $domain, array( 'tarkva-ai-translations', 'tarkva-ai-translations-pro' ), true ) ) {
			$this->report->skip( $locale, 'own_domain', 1, $domain . ': ' . mb_substr( $msgid, 0, 60 ) );
			return;
		}
		foreach ( $this->excluded_strings as $ex ) {
			if ( trim( $msgid ) === $ex['string'] && ( '' === $ex['domain'] || trim( $domain ) === $ex['domain'] ) ) {
				$this->report->skip( $locale, 'excluded_string', 1, $domain . ': ' . $msgid );
				return;
			}
		}
		$reason = JunkFilter::is_mojibake( $msgid ) ? JunkFilter::REASON_MOJIBAKE : ( JunkFilter::is_identifier( trim( $msgid ) ) ? JunkFilter::REASON_IDENTIFIER : $this->junk->check_translation( $translated, $lang['alphabet'], $locale, $msgid ) );
		if ( null !== $reason ) {
			$this->report->reject( $locale, $reason, $domain . ': ' . mb_substr( $msgid, 0, 60 ) . ' → ' . mb_substr( $translated, 0, 60 ) );
			return;
		}

		$context = (string) $r->context;
		$context = self::EMPTY_CONTEXT === $context ? '' : $context;
		$plural  = null === $r->original_plural || '' === (string) $r->original_plural ? null : (string) $r->original_plural;
		$form    = null === $plural ? 0 : max( 0, (int) $r->plural_form );
		$ck      = ImportMap::checksum( $msgid, $domain, $context, (string) $plural, $form, $translated, $status );
		$map_key = $table . ':' . $r->id;

		if ( $as_overrides ) {
			$this->override( $locale, $table, $lang, $r, $msgid, $domain, $context, $form, $translated, $status, $ck );
			return;
		}
		$this->report->add( $locale, ImportReport::GETTEXT, 1, $domain . ': ' . mb_substr( $msgid, 0, 60 ) . ' → ' . mb_substr( $translated, 0, 60 ) );
		if ( $this->writer->map()->same( $map_key, $ck, ImportMap::T_GETTEXT ) ) {
			$this->report->add( $locale, ImportReport::UNCHANGED );
			return;
		}
		if ( $this->writer->dry_run ) {
			return;
		}
		$src_lang  = in_array( $domain, $this->source_domains, true ) ? $source_lang_id : GettextLayer::MSGID_LANG;
		$source_id = $this->ensure_key( $domain, $context, $msgid, $plural, $src_lang );
		$result    = $this->writer->translation( $source_id, $lang['id'], $locale, $translated, (int) Writer::status( $status ), $form );
		if ( Writer::WRITTEN === $result ) {
			++$this->written;
		}
		$this->writer->map()->put( $map_key, $ck, ImportMap::T_GETTEXT, (string) $source_id );
	}

	/** @param array{id:int, alphabet:string} $lang */
	private function override( string $locale, string $table, array $lang, object $r, string $msgid, string $domain, string $context, int $form, string $translated, int $status, string $ck ): void {
		$native = Overrides::native( $locale, $domain, $context, $msgid );
		if ( null !== $native && in_array( trim( $translated ), array_map( 'trim', $native ), true ) ) {
			$this->report->skip( $locale, 'same_as_language_file' );
			return;
		}
		$this->report->add( $locale, 'interface_overrides', 1, $domain . ': ' . mb_substr( $msgid, 0, 60 ) . ' → ' . mb_substr( $translated, 0, 60 ) );
		$map_key = $table . ':' . $r->id;
		if ( $this->writer->map()->same( $map_key, $ck, ImportMap::T_GETTEXT ) ) {
			$this->report->add( $locale, ImportReport::UNCHANGED );
			return;
		}
		if ( $this->writer->dry_run ) {
			return;
		}
		global $wpdb;
		$source_id = $this->writer->source( $msgid, Text::FORMAT_PRINTF, GettextLayer::MSGID_LANG );
		$wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (key_hash, domain, source_id, plural_source_id, last_seen) VALUES (%s, %s, %d, NULL, %s)', Schema::table( 'gettext_keys' ), Overrides::key( $domain, $context, $msgid ), $domain, $source_id, gmdate( 'Y-m-d' ) ) );
		if ( \TarkvaAit\Plugin::instance()->get( 'text_store' )->save_translation( $source_id, $lang['id'], $translated, (int) Writer::status( $status ), Overrides::ENGINE, null, Overrides::CONTEXT, $form ) ) {
			++$this->written;
		}
		$this->writer->map()->put( $map_key, $ck, ImportMap::T_GETTEXT, (string) $source_id );
	}

	private function ensure_key( string $domain, string $context, string $msgid, ?string $plural, int $src_lang ): int {
		global $wpdb;
		$hash = self::key( $domain, $context, $msgid, $plural );
		if ( isset( $this->keys[ $hash ] ) ) {
			return $this->keys[ $hash ];
		}
		$table = Schema::table( 'gettext_keys' );
		$sid   = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT source_id FROM %i WHERE key_hash = %s', $table, $hash ) );
		if ( ! $sid ) {
			$sid       = $this->writer->source( $msgid, Text::FORMAT_PRINTF, $src_lang );
			$plural_id = null !== $plural ? $this->writer->source( $plural, Text::FORMAT_PRINTF, $src_lang ) : null;
			$wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (key_hash, domain, source_id, plural_source_id, last_seen) VALUES (%s, %s, %d, NULLIF(%d, 0), %s)', $table, $hash, $domain, $sid, (int) $plural_id, gmdate( 'Y-m-d' ) ) );
		}
		return $this->keys[ $hash ] = $sid;
	}
}
