<?php

namespace TarkvaAit\Admin;

use TarkvaAit\Store\Schema;
use TarkvaAit\Store\Status;
use TarkvaAit\Store\TextStore;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- plugin-owned tables (Schema::table()); values always go through $wpdb->prepare().

if ( ! class_exists( '\WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

final class TranslationsTable extends \WP_List_Table {

	/** @var array<int, array<int, string>> */
	private array $usage = array();

	/** @var array<int, array<int, array<string, mixed>>> */
	private array $translations = array();

	/** @param array{langs: \TarkvaAit\Language\Language[], status:string, kind:string, s:string, object_type:string, object_id:int} $filters */
	public function __construct( private readonly array $filters ) {
		parent::__construct( array( 'singular' => 'translation', 'plural' => 'translations', 'ajax' => false ) );
	}

	public function get_columns(): array {
		return array(
			'source'      => __( 'Original', 'tarkva-ai-translations' ),
			'translation' => __( 'Translations', 'tarkva-ai-translations' ),
			'used'        => __( 'Used in', 'tarkva-ai-translations' ),
		);
	}

	public function prepare_items(): void {
		global $wpdb;
		$f        = $this->filters;
		$per_page = 20;
		$page     = $this->get_pagenum();
		$ids      = array_map( static fn( $l ): int => (int) $l->id, $f['langs'] );
		$of       = Schema::table( 'object_fields' );
		$os       = Schema::table( 'object_strings' );
		$gk       = Schema::table( 'gettext_keys' );
		$t        = Schema::table( 'translations' );
		$kind     = match ( $f['kind'] ) {
			'post', 'term' => 'fields',
			'gettext', 'builder' => $f['kind'],
			default => 'all',
		};
		$status   = match ( $f['status'] ) {
			'review' => Status::REVIEW,
			'machine', 'human', 'locked', 'imported' => (int) constant( Status::class . '::' . strtoupper( $f['status'] ) ),
			default => 0,
		};
		$mode     = ! $ids ? 0 : ( 'untranslated' === $f['status'] ? 1 : ( $status ? 2 : 0 ) );
		$langs    = implode( ',', $ids ?: array( 0 ) );
		$otype    = 'term' === $f['object_type'] ? TextStore::OBJ_TERM : TextStore::OBJ_POST;
		$q        = (string) $f['s'];
		$like     = '%' . $wpdb->esc_like( $q ) . '%';
		$total    = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i s WHERE ( ( %s = \'fields\' AND s.id IN (SELECT f.source_id FROM %i f WHERE f.object_type = %d) ) OR ( %s = \'gettext\' AND ( s.id IN (SELECT g.source_id FROM %i g) OR s.id IN (SELECT g.plural_source_id FROM %i g) ) ) OR ( %s = \'builder\' AND s.id IN (SELECT o.source_id FROM %i o) ) OR ( %s = \'all\' AND ( s.id IN (SELECT f.source_id FROM %i f) OR s.id IN (SELECT o.source_id FROM %i o) OR s.id IN (SELECT g.source_id FROM %i g) ) ) ) AND ( %d = 0 OR s.id IN (SELECT f.source_id FROM %i f WHERE f.object_type = %d AND f.object_id = %d) OR s.id IN (SELECT o.source_id FROM %i o WHERE o.object_type = %d AND o.object_id = %d) ) AND ( %d <> 1 OR (SELECT COUNT(*) FROM %i x WHERE x.source_id = s.id AND FIND_IN_SET(x.lang_id, %s) AND x.context_id = 0 AND x.form = 0) < %d ) AND ( %d <> 2 OR s.id IN (SELECT x.source_id FROM %i x WHERE FIND_IN_SET(x.lang_id, %s) AND x.context_id = 0 AND x.form = 0 AND x.status = %d) ) AND ( %s = \'\' OR s.text LIKE %s OR EXISTS (SELECT 1 FROM %i x WHERE x.source_id = s.id AND x.context_id = 0 AND x.text LIKE %s) )', Schema::table( 'sources' ), $kind, $of, 'term' === $f['kind'] ? TextStore::OBJ_TERM : TextStore::OBJ_POST, $kind, $gk, $gk, $kind, $os, $kind, $of, $os, $gk, (int) $f['object_id'], $of, $otype, (int) $f['object_id'], $os, $otype, (int) $f['object_id'], $mode, $t, $langs, count( $ids ), $mode, $t, $langs, $status, $q, $like, $t, $like ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- plugin-owned tables
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT s.id, s.text source, s.format FROM %i s WHERE ( ( %s = \'fields\' AND s.id IN (SELECT f.source_id FROM %i f WHERE f.object_type = %d) ) OR ( %s = \'gettext\' AND ( s.id IN (SELECT g.source_id FROM %i g) OR s.id IN (SELECT g.plural_source_id FROM %i g) ) ) OR ( %s = \'builder\' AND s.id IN (SELECT o.source_id FROM %i o) ) OR ( %s = \'all\' AND ( s.id IN (SELECT f.source_id FROM %i f) OR s.id IN (SELECT o.source_id FROM %i o) OR s.id IN (SELECT g.source_id FROM %i g) ) ) ) AND ( %d = 0 OR s.id IN (SELECT f.source_id FROM %i f WHERE f.object_type = %d AND f.object_id = %d) OR s.id IN (SELECT o.source_id FROM %i o WHERE o.object_type = %d AND o.object_id = %d) ) AND ( %d <> 1 OR (SELECT COUNT(*) FROM %i x WHERE x.source_id = s.id AND FIND_IN_SET(x.lang_id, %s) AND x.context_id = 0 AND x.form = 0) < %d ) AND ( %d <> 2 OR s.id IN (SELECT x.source_id FROM %i x WHERE FIND_IN_SET(x.lang_id, %s) AND x.context_id = 0 AND x.form = 0 AND x.status = %d) ) AND ( %s = \'\' OR s.text LIKE %s OR EXISTS (SELECT 1 FROM %i x WHERE x.source_id = s.id AND x.context_id = 0 AND x.text LIKE %s) ) ORDER BY CASE WHEN %s = \'\' THEN 0 WHEN s.text = %s OR EXISTS (SELECT 1 FROM %i x WHERE x.source_id = s.id AND x.context_id = 0 AND x.text = %s) THEN 0 WHEN s.text LIKE %s THEN 1 ELSE 2 END, CASE WHEN %s = \'\' THEN 0 ELSE CHAR_LENGTH(s.text) END, s.id DESC LIMIT %d OFFSET %d', Schema::table( 'sources' ), $kind, $of, 'term' === $f['kind'] ? TextStore::OBJ_TERM : TextStore::OBJ_POST, $kind, $gk, $gk, $kind, $os, $kind, $of, $os, $gk, (int) $f['object_id'], $of, $otype, (int) $f['object_id'], $os, $otype, (int) $f['object_id'], $mode, $t, $langs, count( $ids ), $mode, $t, $langs, $status, $q, $like, $t, $like, $q, $q, $t, $q, $wpdb->esc_like( $q ) . '%', $q, $per_page, ( $page - 1 ) * $per_page ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- plugin-owned tables

		$found              = array_map( static fn( $r ) => (int) $r['id'], $rows );
		$this->usage        = $this->load_usage( $found );
		$this->translations = $this->load_translations( $found, $ids );
		$this->items        = $rows;
		$this->set_pagination_args( array( 'total_items' => $total, 'per_page' => $per_page ) );
		$this->_column_headers = array( $this->get_columns(), array(), array() );
	}

	/**
	 * @param int[] $sources
	 * @param int[] $langs
	 * @return array<int, array<int, array<string, mixed>>>
	 */
	private function load_translations( array $sources, array $langs ): array {
		global $wpdb;
		if ( ! $sources || ! $langs ) {
			return array();
		}
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT source_id, lang_id, text, status, engine FROM %i WHERE context_id = 0 AND form = 0 AND source_id IN (' . implode( ',', array_fill( 0, count( $sources ), '%d' ) ) . ') AND lang_id IN (' . implode( ',', array_fill( 0, count( $langs ), '%d' ) ) . ')', array_merge( array( Schema::table( 'translations' ) ), $sources, $langs ) ), ARRAY_A );
		$out  = array();
		foreach ( (array) $rows as $r ) {
			$out[ (int) $r['source_id'] ][ (int) $r['lang_id'] ] = $r;
		}
		return $out;
	}

	/** @param array<string, mixed> $item */
	protected function column_source( $item ): string {
		$text = (string) $item['source'];
		return '<div class="tarkva-ait-src is-toggle" dir="auto" data-tarkva-ait-toggle="tarkva-ait-tr-' . (int) $item['id'] . '">' . nl2br( esc_html( $text ) ) . '</div>';
	}

	/** @param array<string, mixed> $item */
	protected function column_translation( $item ): string {
		$id   = (int) $item['id'];
		$rows = max( 1, min( 8, (int) ceil( mb_strlen( (string) $item['source'] ) / 80 ) ) );
		$out   = '';
		$chips = '';
		foreach ( $this->filters['langs'] as $lang ) {
			$tr     = $this->translations[ $id ][ (int) $lang->id ] ?? null;
			$status = null === $tr ? null : (int) $tr['status'];
			$chips .= sprintf( '<span class="tarkva-ait-lang-chip %1$s" data-lang="%2$d" title="%3$s">%4$s</span>', self::chip_class( $status ), (int) $lang->id, esc_attr( $lang->name . ': ' . ( null === $status ? __( 'Untranslated', 'tarkva-ai-translations' ) : Status::label( $status ) ) ), esc_html( strtoupper( (string) ( $lang->url_slug ?? $lang->locale ) ) ) );
			$out   .= sprintf(
				'<div class="tarkva-ait-tr-lang" data-status="%12$d"><div class="tarkva-ait-tr-head"><strong>%1$s</strong> <span class="tarkva-ait-tr-status">%2$s</span></div><textarea class="tarkva-ait-tr large-text" rows="%3$d" dir="auto" data-source="%4$d" data-lang="%5$d" aria-label="%1$s">%6$s</textarea><div class="tarkva-ait-tr-actions"><button type="button" class="button button-small tarkva-ait-save" data-source="%4$d" data-lang="%5$d">%7$s</button> <label><input type="checkbox" class="tarkva-ait-lock" %8$s> %9$s</label> <button type="button" class="button-link tarkva-ait-translate-now" data-source="%4$d" data-lang="%5$d" data-confirm="%10$s">%11$s</button> <span class="tarkva-ait-msg"></span></div></div>',
				esc_html( $lang->name ),
				$this->badge( $status, null === $tr ? '' : (string) $tr['engine'] ),
				$rows,
				$id,
				(int) $lang->id,
				esc_textarea( null === $tr ? '' : (string) $tr['text'] ),
				esc_html__( 'Save', 'tarkva-ai-translations' ),
				checked( $status, Status::LOCKED, false ),
				esc_html__( 'Lock', 'tarkva-ai-translations' ),
				null === $status || in_array( $status, Status::MT_OVERWRITABLE, true ) ? '' : esc_attr__( 'Replace this translation with a new machine translation?', 'tarkva-ai-translations' ),
				null === $status ? esc_html__( 'Translate now', 'tarkva-ai-translations' ) : esc_html__( 'Re-translate', 'tarkva-ai-translations' ),
				null === $status ? 0 : $status
			);
		}
		$all = '<button type="button" class="button-link tarkva-ait-translate-all" data-panel="tarkva-ait-tr-' . $id . '">' . esc_html__( 'Translate all languages', 'tarkva-ai-translations' ) . '</button>';
		return '<div class="tarkva-ait-tr-summary"><span class="tarkva-ait-chips">' . $chips . '</span><span class="tarkva-ait-row-links"><button type="button" class="button-link" data-tarkva-ait-toggle="tarkva-ait-tr-' . $id . '">' . esc_html__( 'Edit', 'tarkva-ai-translations' ) . '</button><span aria-hidden="true">·</span>' . $all . '</span><span class="tarkva-ait-msg tarkva-ait-all-msg"></span></div><div class="tarkva-ait-tr-all" id="tarkva-ait-tr-' . $id . '" hidden>' . $out . '<div class="tarkva-ait-tr-actions tarkva-ait-tr-saveall"><button type="button" class="button button-primary tarkva-ait-save-all">' . esc_html__( 'Save all', 'tarkva-ai-translations' ) . '</button> <button type="button" class="button tarkva-ait-translate-all" data-panel="tarkva-ait-tr-' . $id . '">' . esc_html__( 'Translate all languages', 'tarkva-ai-translations' ) . '</button> <span class="tarkva-ait-msg"></span><span class="description tarkva-ait-tr-hint">' . esc_html__( 'Empty a translation and save to remove it. "Translate all languages" fills missing ones and redoes machine translations; edited, locked and imported ones stay.', 'tarkva-ai-translations' ) . '</span></div></div>';
	}

	public static function chip_class( ?int $status ): string {
		return match ( true ) {
			null === $status => 'is-open',
			Status::REVIEW === $status => 'is-review',
			Status::LOCKED === $status => 'is-done is-locked',
			default => 'is-done',
		};
	}

	private function badge( ?int $status, string $engine ): string {
		if ( null === $status ) {
			return '<span class="tarkva-ait-badge tarkva-ait-badge--none">' . esc_html__( 'Untranslated', 'tarkva-ai-translations' ) . '</span>';
		}
		return '<span class="tarkva-ait-badge tarkva-ait-badge--' . $status . '">' . esc_html( Status::label( $status ) ) . '</span>' . ( '' !== $engine ? ' <span class="description">' . esc_html( $engine ) . '</span>' : '' );
	}

	/** @param array<string, mixed> $item */
	protected function column_used( $item ): string {
		$all  = $this->usage[ (int) $item['id'] ] ?? array();
		$more = count( $all ) - 4;
		/* translators: %d: number of further places */
		return '<div class="tarkva-ait-used">' . implode( '<br>', array_slice( $all, 0, 4 ) ) . ( $more > 0 ? '<br><span class="description">' . esc_html( sprintf( _n( '+%d more', '+%d more', $more, 'tarkva-ai-translations' ), $more ) ) . '</span>' : '' ) . '</div>';
	}

	public function total(): int {
		return (int) $this->get_pagination_arg( 'total_items' );
	}

	public function no_items(): void {
		$f = $this->filters;
		if ( '' !== $f['status'] || '' !== $f['kind'] || '' !== $f['s'] || $f['object_id'] ) {
			esc_html_e( 'Nothing found.', 'tarkva-ai-translations' );
			return;
		}
		/* translators: %s: URL of the Advanced screen */
		echo wp_kses( sprintf( __( 'No texts yet. Run <a href="%s">Advanced → Content scan</a>.', 'tarkva-ai-translations' ), esc_url( admin_url( 'admin.php?page=tarkva-ait-settings' ) ) ), array( 'a' => array( 'href' => true ) ) );
	}

	/**
	 * @param int[] $ids
	 * @return array<int, array<int, string>>
	 */
	private function load_usage( array $ids ): array {
		global $wpdb;
		if ( ! $ids ) {
			return array();
		}
		$out = array();
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT f.source_id, f.object_type, f.object_id, fl.name FROM %i f JOIN %i fl ON fl.id = f.field_id WHERE f.source_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( Schema::table( 'object_fields' ), Schema::table( 'fields' ) ), $ids ) ) );
		foreach ( $rows as $r ) {
			$out[ (int) $r->source_id ][] = $this->object_label( (int) $r->object_type, (int) $r->object_id, (string) $r->name );
		}
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT source_id, object_type, object_id FROM %i WHERE source_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( Schema::table( 'object_strings' ) ), $ids ) ) );
		foreach ( $rows as $r ) {
			$out[ (int) $r->source_id ][] = $this->object_label( (int) $r->object_type, (int) $r->object_id, 'builder' );
		}
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT source_id, plural_source_id, domain FROM %i WHERE source_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') OR plural_source_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( Schema::table( 'gettext_keys' ) ), $ids, $ids ) ) );
		foreach ( $rows as $r ) {
			$out[ (int) $r->source_id ][] = esc_html( sprintf( /* translators: %s: text domain */ __( 'Interface text (%s)', 'tarkva-ai-translations' ), $r->domain ) );
		}
		return $out;
	}

	private function object_label( int $type, int $id, string $field ): string {
		if ( TextStore::OBJ_POST === $type ) {
			$post = get_post( $id );
			if ( ! $post ) {
				return esc_html( "#$id" );
			}
			$link = get_edit_post_link( $id );
			return sprintf( '<a href="%s">%s</a> <span class="description">%s · %s</span>', esc_url( (string) $link ), esc_html( wp_trim_words( (string) $post->post_title, 8 ) ?: "#$id" ), esc_html( $post->post_type ), esc_html( $field ) );
		}
		if ( TextStore::OBJ_TERM === $type ) {
			$term = get_term( $id );
			if ( ! $term instanceof \WP_Term ) {
				return esc_html( "#$id" );
			}
			return sprintf( '<a href="%s">%s</a> <span class="description">%s · %s</span>', esc_url( (string) get_edit_term_link( $term ) ), esc_html( $term->name ), esc_html( $term->taxonomy ), esc_html( $field ) );
		}
		return esc_html( TextStore::type_label( $type ) . " #$id · $field" );
	}
}
