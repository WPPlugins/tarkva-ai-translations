<?php

namespace TarkvaAit\Data;

use TarkvaAit\Core\Module;
use TarkvaAit\Plugin;
use TarkvaAit\Store\Schema;
use TarkvaAit\Store\TextStore;

defined( 'ABSPATH' ) || exit;

final class Search implements Module {

	private Plugin $plugin;

	public function register( Plugin $plugin ): void {
		$this->plugin = $plugin;
		if ( $plugin->registry()->is_configured() ) {
			add_filter( 'posts_search', array( $this, 'posts_search' ), 600, 2 );
		}
	}

	/** @param mixed $query */
	public function posts_search( mixed $search, mixed $query = null ): mixed {
		global $wpdb;
		$lang = $this->plugin->context()->current();
		if ( ! is_string( $search ) || '' === $search || ! $query instanceof \WP_Query || ! $lang || $lang->is_source() || ( is_admin() && ! wp_doing_ajax() ) ) {
			return $search;
		}
		$terms = (array) $query->get( 'search_terms' );
		if ( ! $terms ) {
			return $search;
		}
		$fields = array();
		foreach ( array( 'post_title', 'post_excerpt', 'post_content' ) as $name ) {
			$row = $this->plugin->get( 'fields' )->find( TextStore::OBJ_POST, $name );
			if ( $row ) {
				$fields[] = (int) $row->id;
			}
		}
		if ( ! $fields ) {
			return $search;
		}
		$likes = array_map( static fn( $term ): string => '%' . $wpdb->esc_like( (string) $term ) . '%', array_values( $terms ) );
		$core  = (string) preg_replace( '/^\s*AND\s*/i', '', $search );
		return ' AND ( ( ' . $core . ' ) OR ' . $wpdb->prepare(
			'( ( %i.ID IN ( SELECT f.object_id FROM %i f JOIN %i t ON t.source_id = f.source_id AND t.lang_id = %d AND t.context_id = 0 AND t.form = 0 WHERE f.object_type = %d AND f.field_id IN (' . implode( ',', array_fill( 0, count( $fields ), '%d' ) ) . ') AND (' . implode( ' AND ', array_fill( 0, count( $likes ), 't.text LIKE %s' ) ) . ') )'
			. ' OR %i.ID IN ( SELECT o.object_id FROM %i o JOIN %i t ON t.source_id = o.source_id AND t.lang_id = %d AND t.context_id = 0 AND t.form = 0 WHERE o.object_type = %d AND o.kind = %d AND (' . implode( ' AND ', array_fill( 0, count( $likes ), 't.text LIKE %s' ) ) . ') ) )'
			. ' AND ( %d = 1 OR %i.post_password = %s ) )',
			array_merge(
				array( $wpdb->posts, Schema::table( 'object_fields' ), Schema::table( 'translations' ), (int) $lang->id, TextStore::OBJ_POST ),
				$fields,
				$likes,
				array( $wpdb->posts, Schema::table( 'object_strings' ), Schema::table( 'translations' ), (int) $lang->id, TextStore::OBJ_POST, \TarkvaAit\Compat\Elementor\Syncer::KIND_ELEMENTOR ),
				$likes,
				array( (int) is_user_logged_in(), $wpdb->posts, '' )
			)
		) . ' ) ';
	}
}
