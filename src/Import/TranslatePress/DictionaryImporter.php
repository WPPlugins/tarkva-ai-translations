<?php

namespace TarkvaAit\Import\TranslatePress;

use TarkvaAit\Import\ImportMap;
use TarkvaAit\Import\ImportOptions;
use TarkvaAit\Import\ImportReport;
use TarkvaAit\Import\JunkFilter;
use TarkvaAit\Store\Text;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- the importer reads the source plugin's tables (no API exists for them) and writes plugin-owned tables (Schema::table()); values always go through $wpdb->prepare().

final class DictionaryImporter {

	private const BATCH = 2000;

	private const TRUST = array(
		TrpData::HUMAN_REVIEWED     => 3,
		TrpData::MACHINE_TRANSLATED => 2,
		TrpData::SIMILAR_TRANSLATED => 1,
	);

	/** @var array<int, int>|null */
	private ?array $parents = null;

	private ?\Closure $progress;

	/** @param callable(string, int, int):void|null $progress */
	public function __construct(
		private readonly TrpData $data,
		private readonly Writer $writer,
		private readonly ImportReport $report,
		private readonly JunkFilter $junk,
		private readonly ImportOptions $o,
		?callable $progress = null,
	) {
		$this->progress = null === $progress ? null : \Closure::fromCallable( $progress );
	}

	/** @param array{id:int, alphabet:string} $lang */
	public function import( string $locale, string $table, array $lang, FieldIndex $index, int $source_lang_id ): void {
		$rows = $this->load( $locale, $table, $lang['alphabet'] );
		$this->parents ??= $this->data->post_parents();

		$best = array(
			'regular' => array(),
			'blocks'  => array(),
		);
		foreach ( $rows as $i => $row ) {
			$set = TrpData::BLOCK_TYPE_ACTIVE === $row['block_type'] ? 'blocks' : 'regular';
			$cur = $best[ $set ][ $row['key'] ] ?? null;
			if ( null !== $cur ) {
				$this->report->skip( $locale, 'duplicate' );
			}
			if ( null === $cur || self::TRUST[ $row['status'] ] > self::TRUST[ $rows[ $cur ]['status'] ] ) {
				$best[ $set ][ $row['key'] ] = $i;
			}
		}
		$regular = $best['regular'];
		$blocks  = $best['blocks'];

		$assembled = array();
		$entries   = $index->html_entries();
		$done      = 0;
		$junk      = $this->junk;
		foreach ( $entries as $eid => $parsed ) {
			$used   = array();
			$lookup = static function ( string $key, string $raw ) use ( $rows, $regular, &$used, $junk ): ?string {
				if ( ! isset( $regular[ $key ] ) ) {
					return null !== $junk->check_source( $raw ) ? $raw : null;
				}
				$used[] = $regular[ $key ];
				return $rows[ $regular[ $key ] ]['translated'];
			};
			$block_lookup = static function ( string $key ) use ( $rows, $blocks, &$used ): ?string {
				if ( ! isset( $blocks[ $key ] ) ) {
					return null;
				}
				$used[] = $blocks[ $key ];
				return $rows[ $blocks[ $key ] ]['translated'];
			};
			[ , $text ] = $index->entry( $eid );
			$res        = HtmlSegments::assemble( $text, $parsed, $lookup, $block_lookup );
			if ( null !== $res['html'] && $used ) {
				$statuses = array();
				foreach ( $used as $ri ) {
					$assembled[ $ri ] = true;
					$statuses[]       = (int) Writer::status( $rows[ $ri ]['status'] );
				}
				$this->report->add( $locale, ImportReport::FIELDS_ASSEMBLED, 1, mb_substr( wp_strip_all_tags( $text ), 0, 60 ) );
				$this->writer->translation( FieldIndex::source_id( (string) $eid ), $lang['id'], $locale, $res['html'], Writer::weakest( array_unique( $statuses ) ) );
			} elseif ( $used ) {
				$this->report->add( $locale, ImportReport::FIELDS_PARTIAL, 1, sprintf( '%d/%d segments; missing: %s', count( $res['found'] ), count( $res['found'] ) + count( $res['missing'] ), $res['missing'][0] ?? '' ) );
			}
			if ( 0 === ++$done % 200 ) {
				$this->tick( "dictionary:$locale:fields", $done, count( $entries ) );
			}
		}

		$done = 0;
		foreach ( array( $regular, $blocks ) as $set ) {
			foreach ( $set as $key => $ri ) {
				$this->place( $locale, $table, $lang, $index, $source_lang_id, $rows[ $ri ], (string) $key, isset( $assembled[ $ri ] ) );
				if ( 0 === ++$done % 1000 ) {
					$this->tick( "dictionary:$locale:rows", $done, count( $regular ) + count( $blocks ) );
				}
			}
		}
		$this->writer->flush();
	}

	/**
	 * @param array{id:int, alphabet:string} $lang
	 * @param array<string, mixed> $row
	 */
	private function place( string $locale, string $table, array $lang, FieldIndex $index, int $source_lang_id, array $row, string $key, bool $assembled ): void {
		$map_key = $table . ':' . $row['id'];
		$status  = (int) Writer::status( $row['status'] );
		$example = self::example( $row['original'], $row['translated'] );
		$map     = $this->writer->map();

		$candidates = TrpData::BLOCK_TYPE_ACTIVE === $row['block_type'] ? array() : $this->candidates( $index, $key, (int) $row['original_id'] );
		if ( $candidates || $assembled ) {
			foreach ( $candidates as $eid ) {
				[ $format, $source_text ] = $index->entry( $eid );
				$this->writer->translation( FieldIndex::source_id( $eid ), $lang['id'], $locale, self::field_text( $row['translated'], $source_text, $format ), $status );
			}
			if ( ! $candidates ) {
				$format    = str_contains( $row['original'], '<' ) ? Text::FORMAT_HTML : Text::FORMAT_PLAIN;
				$source_id = $this->writer->source( $row['original'], $format, $source_lang_id );
				$this->writer->translation( $source_id, $lang['id'], $locale, $row['translated'], $status );
			}
			$this->report->add( $locale, ImportReport::MAPPED, 1, $example );
			$map->put( $map_key, $row['ck'], ImportMap::T_MAPPED, $candidates ? (string) $candidates[0] : 'assembled' );
			return;
		}

		$type   = $index->is_segment( $key ) ? ImportMap::T_TM_ONLY : ImportMap::T_UNASSIGNED;
		$bucket = ImportMap::T_TM_ONLY === $type ? ImportReport::TM_ONLY : ImportReport::UNASSIGNED;
		$this->report->add( $locale, $bucket, 1, $example );
		if ( $map->same( $map_key, $row['ck'], $type ) ) {
			$this->report->add( $locale, ImportReport::UNCHANGED );
			return;
		}
		$format    = str_contains( $row['original'], '<' ) ? Text::FORMAT_HTML : Text::FORMAT_PLAIN;
		$source_id = $this->writer->source( $row['original'], $format, $source_lang_id );
		$this->writer->translation( $source_id, $lang['id'], $locale, $row['translated'], $status );
		if ( ImportMap::T_UNASSIGNED === $type ) {
			$this->writer->unassigned( $source_id );
		}
		$map->put( $map_key, $row['ck'], $type, (string) $source_id );
	}

	/** @return string[] */
	private function candidates( FieldIndex $index, string $key, int $original_id ): array {
		$cands = $index->whole( $key );
		if ( count( $cands ) > 1 && $original_id && isset( $this->parents[ $original_id ] ) ) {
			$ref      = '1:' . $this->parents[ $original_id ];
			$narrowed = array_values( array_filter( $cands, static fn( $eid ) => in_array( $ref, $index->objects( (string) $eid ), true ) ) );
			if ( $narrowed ) {
				return $narrowed;
			}
		}
		return array_map( 'strval', $cands );
	}

	private static function field_text( string $translated, string $source_text, int $format ): string {
		if ( Text::FORMAT_HTML === $format || preg_match( '/&(?:#\d+|#x[0-9a-f]+|[a-z][a-z0-9]*);/i', $source_text ) ) {
			return $translated;
		}
		return html_entity_decode( $translated, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}

	/** @return array<int, array{id:int, original:string, translated:string, status:int, block_type:int, original_id:int, ck:string, key:string}> */
	private function load( string $locale, string $table, string $alphabet ): array {
		global $wpdb;
		$total     = $this->data->row_count( $table );
		$limit     = $this->o->limit > 0 ? min( $this->o->limit, $total ) : $total;
		$out       = array();
		$read      = 0;
		$last      = 0;
		while ( $read < $limit ) {
			$batch = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE id > %d ORDER BY id LIMIT %d', $table, $last, min( self::BATCH, $limit - $read ) ) );
			if ( ! $batch ) {
				break;
			}
			foreach ( $batch as $r ) {
				++$read;
				$last           = (int) $r->id;
				$r->block_type  = (int) ( $r->block_type ?? 0 );
				$r->original_id = (int) ( $r->original_id ?? 0 );
				$this->filter_row( $locale, $alphabet, $r, $out );
			}
			$this->tick( "dictionary:$locale:read", $read, $limit );
		}
		$this->report->add( $locale, 'dictionary_rows', $read );
		return $out;
	}

	/** @param array<int, array<string, mixed>> $out */
	private function filter_row( string $locale, string $alphabet, object $r, array &$out ): void {
		$status     = (int) $r->status;
		$translated = HtmlSegments::strip_markers( trim( (string) $r->translated ) );
		$original   = HtmlSegments::strip_markers( trim( (string) $r->original ) );
		if ( TrpData::BLOCK_TYPE_DEPRECATED === (int) $r->block_type ) {
			$this->report->skip( $locale, 'deprecated_block' );
			return;
		}
		if ( '' === $translated || null === Writer::status( $status ) ) {
			$this->report->skip( $locale, 0 === $status || '' === $translated ? 'untranslated' : 'status_' . $status );
			return;
		}
		$reason = $this->junk->check( $original, $translated, $alphabet, $locale );
		$source = \TarkvaAit\Plugin::instance()->registry()->source();
		if ( null === $reason && $source && JunkFilter::same_as_original( $original, $translated, $source->locale, $locale ) ) {
			$reason = JunkFilter::REASON_SAME;
		}		if ( null !== $reason ) {
			$this->report->reject( $locale, $reason, self::example( $original, $translated ) );
			return;
		}
		$key = HtmlSegments::key( $original );
		if ( '' === $key ) {
			$this->report->skip( $locale, 'empty_original' );
			return;
		}
		$out[] = array(
			'id'          => (int) $r->id,
			'original'    => $original,
			'translated'  => $translated,
			'status'      => $status,
			'block_type'  => (int) $r->block_type,
			'original_id' => (int) $r->original_id,
			'ck'          => ImportMap::checksum( (string) $r->original, (string) $r->translated, $status, (int) $r->block_type ),
			'key'         => $key,
		);
	}

	private static function example( string $original, string $translated ): string {
		return mb_substr( $original, 0, 70 ) . ' → ' . mb_substr( $translated, 0, 70 );
	}

	private function tick( string $stage, int $done, int $total ): void {
		if ( $this->progress ) {
			( $this->progress )( $stage, $done, $total );
		}
	}
}
