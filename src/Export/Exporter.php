<?php

namespace TarkvaAit\Export;

use TarkvaAit\Language\Language;
use TarkvaAit\Plugin;
use TarkvaAit\Store\Schema;
use TarkvaAit\Store\Text;
use TarkvaAit\Store\TextStore;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- plugin-owned tables (Schema::table()); values always go through $wpdb->prepare().

final class Exporter {

	public const KINDS    = array( 'all', 'posts', 'terms', 'options', 'gettext', 'builder', 'html', 'pages', 'feeds', 'other' );
	public const STATUSES = array( 'all', Unit::UNTRANSLATED, 'machine', 'needs_review', 'human', 'locked', 'imported' );

	private const MAX_CONTEXT = 5;

	private int $batch = 500;

	public function __construct( private readonly Plugin $plugin ) {}

	public function set_batch( int $batch ): void {
		$this->batch = max( 1, $batch );
	}

	/**
	 * @param callable(string): void $out
	 * @return int
	 */
	public function export( ExportFormat $format, Language $lang, string $status, string $kind, callable $out, int $limit = 0 ): int {
		$status = Unit::normalize_status( $status );
		$status = '' === $status ? 'all' : $status;
		$kind   = strtolower( trim( $kind ) ) ?: 'all';
		if ( ! in_array( $status, self::STATUSES, true ) ) {
			throw new \InvalidArgumentException( esc_html( "Unknown status: $status (use " . implode( ', ', self::STATUSES ) . ')' ) );
		}
		if ( ! in_array( $kind, self::KINDS, true ) ) {
			throw new \InvalidArgumentException( esc_html( "Unknown kind: $kind (use " . implode( ', ', self::KINDS ) . ')' ) );
		}
		$source = $this->plugin->registry()->source() ?? throw new \RuntimeException( 'No source language is configured.' );
		if ( $lang->is_source() ) {
			throw new \InvalidArgumentException( 'Choose a target language, not the source language.' );
		}

		$format->begin(
			$out,
			array(
				'source_language' => $source->locale,
				'source_hreflang' => $source->hreflang,
				'target_language' => $lang->locale,
				'target_hreflang' => $lang->hreflang,
				'site'            => (string) get_option( 'home' ),
				'generator'       => 'tarkva-ait ' . ( defined( 'TARKVA_AIT_VERSION' ) ? TARKVA_AIT_VERSION : '' ),
				'exported_at'     => gmdate( 'Y-m-d\TH:i:s\Z' ),
				'filters'         => array( 'status' => $status, 'kind' => $kind ),
			)
		);

		$nplurals = max( 1, (int) $lang->plural_rule()['nplurals'] );
		$written  = 0;
		$last     = 0;
		do {
			$ids = $this->next_ids( $last, $lang->id, $status, $kind );
			if ( ! $ids ) {
				break;
			}
			$last = (int) end( $ids );
			foreach ( $this->units( $ids, $lang, $source, $status, $nplurals ) as $unit ) {
				$format->unit( $out, $unit );
				++$written;
				if ( $limit > 0 && $written >= $limit ) {
					break 2;
				}
			}
			if ( function_exists( 'wp_cache_flush_runtime' ) ) {
				wp_cache_flush_runtime();
			}
		} while ( count( $ids ) === $this->batch );

		$format->end( $out );
		return $written;
	}

	/** @return int[] */
	private function next_ids( int $after, int $lang_id, string $status, string $kind ): array {
		global $wpdb;
		$f    = Schema::table( 'object_fields' );
		$o    = Schema::table( 'object_strings' );
		$g    = Schema::table( 'gettext_keys' );
		$tr   = Schema::table( 'translations' );
		$mode = Unit::UNTRANSLATED === $status ? 1 : ( 'all' === $status ? 0 : 2 );
		return array_map(
			'intval',
			(array) $wpdb->get_col(
				$wpdb->prepare(
					"SELECT s.id FROM %i s WHERE s.id > %d AND s.lang_id <> %d AND (
					   ( %s = 'posts' AND EXISTS (SELECT 1 FROM %i f WHERE f.source_id = s.id AND f.object_type = 1) )
					OR ( %s = 'terms' AND EXISTS (SELECT 1 FROM %i f WHERE f.source_id = s.id AND f.object_type = 2) )
					OR ( %s = 'options' AND ( EXISTS (SELECT 1 FROM %i f WHERE f.source_id = s.id AND f.object_type = 3) OR EXISTS (SELECT 1 FROM %i o WHERE o.source_id = s.id AND o.kind = 3) ) )
					OR ( %s = 'other' AND EXISTS (SELECT 1 FROM %i f WHERE f.source_id = s.id AND f.object_type NOT IN (1, 2, 3)) )
					OR ( %s = 'builder' AND EXISTS (SELECT 1 FROM %i o WHERE o.source_id = s.id AND o.kind = 1) )
					OR ( %s = 'html' AND EXISTS (SELECT 1 FROM %i o WHERE o.source_id = s.id AND o.kind = 2) )
					OR ( %s = 'gettext' AND EXISTS (SELECT 1 FROM %i g WHERE g.source_id = s.id) )
					OR ( %s = 'pages' AND EXISTS (SELECT 1 FROM %i o WHERE o.source_id = s.id AND o.kind = 5) )
					OR ( %s = 'feeds' AND EXISTS (SELECT 1 FROM %i o WHERE o.source_id = s.id AND o.kind = 6) )
					OR ( %s = 'all' AND ( EXISTS (SELECT 1 FROM %i f WHERE f.source_id = s.id) OR EXISTS (SELECT 1 FROM %i o WHERE o.source_id = s.id) OR EXISTS (SELECT 1 FROM %i g WHERE g.source_id = s.id)
					     OR ( %d = 1 AND EXISTS (SELECT 1 FROM %i x WHERE x.source_id = s.id AND x.lang_id = %d AND x.context_id = 0) ) ) )
					)
					AND ( %d <> 1 OR NOT EXISTS (SELECT 1 FROM %i t WHERE t.source_id = s.id AND t.lang_id = %d AND t.context_id = 0 AND t.form = 0) )
					AND ( %d <> 2 OR EXISTS (SELECT 1 FROM %i t WHERE t.source_id = s.id AND t.lang_id = %d AND t.context_id = 0 AND t.form = 0 AND t.status = %d) )
					ORDER BY s.id LIMIT %d",
					Schema::table( 'sources' ), $after, $lang_id, $kind, $f, $kind, $f, $kind, $f, $o, $kind, $f, $kind, $o, $kind, $o, $kind, $g, $kind, $o, $kind, $o, $kind, $f, $o, $g, (int) ( 1 !== $mode ), $tr, $lang_id, $mode, $tr, $lang_id, $mode, $tr, $lang_id, (int) ( Unit::STATUSES[ $status ] ?? 0 ), $this->batch
				)
			)
		);
	}

	/**
	 * @param int[] $ids
	 * @return \Generator<int, Unit>
	 */
	private function units( array $ids, Language $lang, Language $source_lang, string $status, int $nplurals ): \Generator {
		global $wpdb;
		$sources = $wpdb->get_results( $wpdb->prepare( "SELECT id, hash, lang_id, format, text FROM %i WHERE id IN (" . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ") ORDER BY id", array_merge( array( Schema::table( 'sources' ) ), $ids ) ) );
		$trs     = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT source_id, form, text, status FROM %i WHERE lang_id = %d AND context_id = 0 AND source_id IN (" . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ")", array_merge( array( Schema::table( 'translations' ), $lang->id ), $ids ) ) ) as $r ) { // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- a list of %d placeholders
			$trs[ (int) $r->source_id ][ (int) $r->form ] = $r;
		}
		[ $context, $plurals ] = $this->context( $ids );

		foreach ( (array) $sources as $s ) {
			$sid  = (int) $s->id;
			$rows = $trs[ $sid ] ?? array();
			if ( ! isset( $rows[0] ) && ! Text::is_translatable( (string) $s->text ) ) {
				continue;
			}
			$forms = array( 0 );
			if ( isset( $plurals[ $sid ] ) ) {
				$forms = range( 0, max( $nplurals - 1, $rows ? max( array_keys( $rows ) ) : 0 ) );
			}
			foreach ( $forms as $form ) {
				$row = $rows[ $form ] ?? null;
				$st  = Unit::status_name( $row ? (int) $row->status : null );
				if ( $form > 0 && 'all' !== $status && $st !== $status ) {
					continue;
				}
				yield new Unit(
					bin2hex( (string) $s->hash ),
					$form,
					Unit::format_name( (int) $s->format ),
					$st,
					$form > 0 ? $plurals[ $sid ] : (string) $s->text,
					$row ? (string) $row->text : '',
					$context[ $sid ] ?? array(),
					0 === (int) $s->lang_id ? 'gettext msgid' : $source_lang->locale,
					$lang->locale
				);
			}
		}
	}

	/**
	 * @param int[] $ids
	 * @return array{0: array<int, string[]>, 1: array<int, string>}
	 */
	private function context( array $ids ): array {
		global $wpdb;
		$notes  = array();
		$counts = array();
		$add    = static function ( int $sid, string $note ) use ( &$notes, &$counts ): void {
			$counts[ $sid ] = ( $counts[ $sid ] ?? 0 ) + 1;
			if ( count( $notes[ $sid ] ?? array() ) < self::MAX_CONTEXT ) {
				$notes[ $sid ][] = $note;
			}
		};

		$fields = $this->plugin->get( 'fields' );
		$of     = (array) $wpdb->get_results( $wpdb->prepare( "SELECT source_id, object_type, object_id, field_id FROM %i WHERE source_id IN (" . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ") ORDER BY source_id, object_type, object_id", array_merge( array( Schema::table( 'object_fields' ) ), $ids ) ) );
		$posts  = array();
		$terms  = array();
		foreach ( $of as $r ) {
			if ( TextStore::OBJ_POST === (int) $r->object_type ) {
				$posts[] = (int) $r->object_id;
			} elseif ( TextStore::OBJ_TERM === (int) $r->object_type ) {
				$terms[] = (int) $r->object_id;
			}
		}
		if ( $posts && function_exists( '_prime_post_caches' ) ) {
			_prime_post_caches( array_values( array_unique( $posts ) ), false, false );
		}
		if ( $terms && function_exists( '_prime_term_caches' ) ) {
			_prime_term_caches( array_values( array_unique( $terms ) ), false );
		}
		foreach ( $of as $r ) {
			$field = $fields->by_id( (int) $r->field_id );
			$name  = $field ? (string) $field->name : 'field ' . (int) $r->field_id;
			$id    = (int) $r->object_id;
			$add(
				(int) $r->source_id,
				match ( (int) $r->object_type ) {
					TextStore::OBJ_POST   => sprintf( 'post:%d %s %s', $id, (string) get_post_type( $id ), $name ),
					TextStore::OBJ_TERM   => sprintf( 'term:%d %s %s', $id, self::taxonomy( $id ), $name ),
					TextStore::OBJ_OPTION => 'option ' . $name,
					default               => sprintf( 'object:%d:%d %s', (int) $r->object_type, $id, $name ),
				}
			);
		}

		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT source_id, object_type, object_id, kind FROM %i WHERE source_id IN (" . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ") ORDER BY source_id, kind, object_id", array_merge( array( Schema::table( 'object_strings' ) ), $ids ) ) ) as $r ) {
			$type = (int) $r->object_type;
			$oid  = (int) $r->object_id;
			$add(
				(int) $r->source_id,
				match ( (int) $r->kind ) {
					1       => sprintf( 'builder %s:%d', TextStore::OBJ_POST === $type ? 'post' : 'object' . $type, $oid ),
					2       => 0 === $oid ? 'html (imported, unassigned)' : 'html region:' . $oid,
					3       => sprintf( 'option strings %d:%d', $type, $oid ),
					5       => 'page text',
					6       => 'product feed',
					default => sprintf( 'strings %d %d:%d', (int) $r->kind, $type, $oid ),
				}
			);
		}

		$plural_ids = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT source_id, domain, plural_source_id FROM %i WHERE source_id IN (" . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ") ORDER BY source_id, domain", array_merge( array( Schema::table( 'gettext_keys' ) ), $ids ) ) ) as $r ) {
			$add( (int) $r->source_id, 'gettext ' . (string) $r->domain );
			if ( null !== $r->plural_source_id ) {
				$plural_ids[ (int) $r->source_id ] = (int) $r->plural_source_id;
			}
		}
		$plurals = array();
		if ( $plural_ids ) {
			$texts = array();
			foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, text FROM %i WHERE id IN (" . implode( ',', array_fill( 0, count( $plural_ids ), '%d' ) ) . ")", array_merge( array( Schema::table( 'sources' ) ), array_values( $plural_ids ) ) ) ) as $r ) {
				$texts[ (int) $r->id ] = (string) $r->text;
			}
			foreach ( $plural_ids as $sid => $pid ) {
				if ( isset( $texts[ $pid ] ) ) {
					$plurals[ $sid ] = $texts[ $pid ];
				}
			}
		}

		foreach ( $counts as $sid => $n ) {
			if ( $n > self::MAX_CONTEXT ) {
				$notes[ $sid ][] = sprintf( '+%d more', $n - self::MAX_CONTEXT );
			}
		}
		$deduped = array();
		foreach ( $notes as $sid => $list ) {
			$deduped[ $sid ] = array_values( array_unique( $list ) );
		}
		return array( $deduped, $plurals );
	}

	private static function taxonomy( int $term_id ): string {
		$term = get_term( $term_id );
		return $term instanceof \WP_Term ? $term->taxonomy : '';
	}
}
