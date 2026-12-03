<?php

namespace TarkvaAit\Compat\Search;

use TarkvaAit\Core\Module;
use TarkvaAit\Plugin;
use TarkvaAit\Store\Schema;
use TarkvaAit\Store\TextStore;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- plugin-owned tables (Schema::table()); values always go through $wpdb->prepare().

final class RelevanssiModule implements Module {

	private Plugin $plugin;

	/** @var array<int, true> */
	private array $dirty = array();

	public function register( Plugin $plugin ): void {
		$this->plugin = $plugin;
		if ( $plugin->registry()->is_configured() ) {
			add_action( 'plugins_loaded', array( $this, 'init' ), 20 );
		}
	}

	public function init(): void {
		if ( ! function_exists( 'relevanssi_index_doc' ) ) {
			return;
		}
		add_filter( 'relevanssi_content_to_index', array( $this, 'content' ), 10, 2 );
		add_action( 'tarkva_ait_translation_saved', array( $this, 'translation_saved' ), 30, 1 );
		add_action( 'tarkva_ait_translation_deleted', array( $this, 'translation_saved' ), 30, 1 );
		add_action( 'shutdown', array( $this, 'reindex' ), 1 );
	}

	/**
	 * @param mixed $content
	 * @param mixed $post
	 */
	public function content( mixed $content, mixed $post = null ): mixed {
		if ( ! is_string( $content ) || ! $post instanceof \WP_Post ) {
			return $content;
		}
		global $wpdb;
		$texts = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT t.text FROM %i f JOIN %i fl ON fl.id = f.field_id AND fl.name IN ('post_title', 'post_excerpt', 'post_content') JOIN %i t ON t.source_id = f.source_id AND t.context_id = 0 AND t.form = 0 WHERE f.object_type = %d AND f.object_id = %d",
				Schema::table( 'object_fields' ),
				Schema::table( 'fields' ),
				Schema::table( 'translations' ),
				TextStore::OBJ_POST,
				$post->ID
			)
		);
		return $texts ? $content . ' ' . wp_strip_all_tags( implode( ' ', array_map( 'strval', $texts ) ) ) : $content;
	}

	public function translation_saved( mixed $source_id = 0 ): void {
		foreach ( $this->plugin->get( 'text_store' )->objects_using( (int) $source_id ) as [ $type, $id ] ) {
			if ( TextStore::OBJ_POST === $type ) {
				$this->dirty[ $id ] = true;
			}
		}
	}

	public function reindex(): void {
		foreach ( array_slice( array_keys( $this->dirty ), 0, 50 ) as $id ) {
			if ( 'publish' === get_post_status( $id ) ) {
				relevanssi_index_doc( $id, true, relevanssi_get_custom_fields(), true );
			}
		}
		$this->dirty = array();
	}
}
