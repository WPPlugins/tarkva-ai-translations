<?php

namespace TarkvaAit\Import\Linked;

use TarkvaAit\Core\Module;
use TarkvaAit\Plugin;
use TarkvaAit\Store\Schema;
use TarkvaAit\Store\TextStore;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- plugin-owned table (Schema::table()); values always go through $wpdb->prepare().

final class Copies implements Module {
	public const OPTION = 'tarkva_ait_copies_count';

	/** @var array<string, object|false> */
	private static array $cache = array();

	private Plugin $plugin;

	public function register( Plugin $plugin ): void {
		$this->plugin = $plugin;
		if ( ! (int) get_option( self::OPTION, 0 ) ) {
			return;
		}
		add_filter( 'tarkva_ait_post_fields_for_post', array( $this, 'no_fields_post' ), 99, 2 );
		add_filter( 'tarkva_ait_term_fields_for_term', array( $this, 'no_fields_term' ), 99, 2 );
		if ( is_admin() && ! wp_doing_ajax() ) {
			add_filter( 'display_post_states', array( $this, 'post_state' ), 10, 2 );
			return;
		}
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return;
		}
		add_filter( 'posts_where', array( $this, 'posts_where' ), 10, 2 );
		add_filter( 'terms_clauses', array( $this, 'terms_clauses' ), 10, 1 );
		add_filter( 'woocommerce_product_related_posts_query', array( $this, 'related_products' ), 10, 1 );
		add_filter( 'wpseo_exclude_from_sitemap_by_post_ids', array( $this, 'sitemap_exclude' ), 10, 1 );
		add_action( 'template_redirect', array( $this, 'redirect' ), 1 );
	}

	/** @param array<int, array{0:int, 1:int, 2:int}> $rows */
	public static function add( int $object_type, array $rows, string $source ): void {
		global $wpdb;
		if ( ! $rows ) {
			return;
		}
		foreach ( array_chunk( $rows, 500 ) as $chunk ) {
			$args = array( Schema::table( 'copies' ) );
			foreach ( $chunk as [ $id, $original, $lang_id ] ) {
				array_push( $args, $object_type, $id, $original, $lang_id, $source );
			}
			$wpdb->query( $wpdb->prepare( 'INSERT INTO %i (object_type, object_id, original_id, lang_id, source) VALUES ' . implode( ',', array_fill( 0, count( $chunk ), '(%d, %d, %d, %d, %s)' ) ) . ' ON DUPLICATE KEY UPDATE original_id = VALUES(original_id), lang_id = VALUES(lang_id), source = VALUES(source)', $args ) ); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- one row of placeholders per item; the checker cannot count a variable-length VALUES list
		}
		update_option( self::OPTION, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', Schema::table( 'copies' ) ) ), true );
		self::$cache = array();
	}

	public static function of( int $object_type, int $object_id ): ?object {
		global $wpdb;
		if ( ! (int) get_option( self::OPTION, 0 ) ) {
			return null;
		}
		$key = "$object_type:$object_id";
		if ( ! isset( self::$cache[ $key ] ) ) {
			$row                 = $wpdb->get_row( $wpdb->prepare( 'SELECT original_id, lang_id, source FROM %i WHERE object_type = %d AND object_id = %d', Schema::table( 'copies' ), $object_type, $object_id ) );
			self::$cache[ $key ] = $row ?: false;
		}
		return self::$cache[ $key ] ?: null;
	}

	/** @return array<string, int> */
	public static function counts(): array {
		global $wpdb;
		$out = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT source, COUNT(*) n FROM %i GROUP BY source', Schema::table( 'copies' ) ) ) as $r ) {
			$out[ (string) $r->source ] = (int) $r->n;
		}
		return $out;
	}

	/**
	 * @param mixed $fields
	 * @param mixed $post
	 */
	public function no_fields_post( mixed $fields, mixed $post = null ): mixed {
		return $post instanceof \WP_Post && self::of( TextStore::OBJ_POST, $post->ID ) ? array() : $fields;
	}

	/**
	 * @param mixed $fields
	 * @param mixed $term
	 */
	public function no_fields_term( mixed $fields, mixed $term = null ): mixed {
		return $term instanceof \WP_Term && self::of( TextStore::OBJ_TERM, $term->term_id ) ? array() : $fields;
	}

	/**
	 * @param mixed $states
	 * @param mixed $post
	 */
	public function post_state( mixed $states, mixed $post = null ): mixed {
		$copy = $post instanceof \WP_Post ? self::of( TextStore::OBJ_POST, $post->ID ) : null;
		if ( ! $copy || ! is_array( $states ) ) {
			return $states;
		}
		$lang                = $this->plugin->registry()->by_id( (int) $copy->lang_id );
		$states['tarkva_ait_copy'] = sprintf(
			/* translators: %s: language name */
			__( 'Imported %s translation (hidden on the site)', 'tarkva-ai-translations' ),
			$lang ? esc_html( $lang->name ) : '?'
		);
		return $states;
	}

	/**
	 * @param mixed $where
	 * @param mixed $query
	 */
	public function posts_where( mixed $where, mixed $query = null ): mixed {
		global $wpdb;
		if ( ! is_string( $where ) || ! $query instanceof \WP_Query || ( $query->is_main_query() && $query->is_singular() ) ) {
			return $where;
		}
		return $where . $wpdb->prepare( ' AND %i.ID NOT IN (SELECT object_id FROM %i WHERE object_type = %d)', $wpdb->posts, Schema::table( 'copies' ), TextStore::OBJ_POST );
	}

	/** @param mixed $clauses */
	public function terms_clauses( mixed $clauses ): mixed {
		global $wpdb;
		if ( ! is_array( $clauses ) || ! isset( $clauses['where'] ) ) {
			return $clauses;
		}
		$clauses['where'] .= $wpdb->prepare( ' AND t.term_id NOT IN (SELECT object_id FROM %i WHERE object_type = %d)', Schema::table( 'copies' ), TextStore::OBJ_TERM );
		return $clauses;
	}

	/** @param mixed $query */
	public function related_products( mixed $query ): mixed {
		global $wpdb;
		if ( is_array( $query ) && isset( $query['where'] ) ) {
			$query['where'] .= $wpdb->prepare( ' AND p.ID NOT IN (SELECT object_id FROM %i WHERE object_type = %d)', Schema::table( 'copies' ), TextStore::OBJ_POST );
		}
		return $query;
	}

	/** @param mixed $ids */
	public function sitemap_exclude( mixed $ids ): mixed {
		global $wpdb;
		$copies = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT object_id FROM %i WHERE object_type = %d', Schema::table( 'copies' ), TextStore::OBJ_POST ) ) );
		return array_values( array_unique( array_merge( array_map( 'intval', (array) $ids ), $copies ) ) );
	}

	public function redirect(): void {
		if ( ! is_singular() ) {
			return;
		}
		$copy = self::of( TextStore::OBJ_POST, (int) get_queried_object_id() );
		if ( ! $copy || 'publish' !== get_post_status( (int) $copy->original_id ) ) {
			return;
		}
		$lang = $this->plugin->registry()->by_id( (int) $copy->lang_id );
		$url  = $lang && $lang->is_public() ? $this->plugin->get( 'links' )->in_language( $lang, static fn() => get_permalink( (int) $copy->original_id ) ) : get_permalink( (int) $copy->original_id );
		if ( is_string( $url ) && '' !== $url ) {
			wp_safe_redirect( $url, 301, 'tarkva-ai-translations' );
			exit;
		}
	}
}
