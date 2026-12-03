<?php

namespace TarkvaAit\Compat\ProductFeeds;

use TarkvaAit\Core\Module;
use TarkvaAit\Language\Language;
use TarkvaAit\Plugin;
use TarkvaAit\Slug\SlugStore;
use TarkvaAit\Store\Schema;
use TarkvaAit\Store\TextStore;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- plugin-owned tables (Schema::table()); read once per feed run, values via $wpdb->prepare().

final class ProductFeedsModule implements Module {
	public const META = '_tarkva_ait_feed_language';

	private const STAMP_META = '_tarkva_ait_feed_stamp';

	public const OTHER_META = array( '_rex_feed_wpml_language', '_rex_feed_translate_press_language' );

	private const POST_TYPE   = 'product-feed';
	private const AJAX_HANDLE = 'rexfeed_generate_feed';
	private const BATCH_HOOK  = 'rex_feed_regenerate_feed_batch';
	private const FIELD       = 'tarkva_ait_feed_language';
	private const NONCE       = 'tarkva_ait_feed_language_nonce';

	private Plugin $plugin;

	/** @var bool[] */
	private array $scopes = array();

	public function register( Plugin $plugin ): void {
		$this->plugin = $plugin;
		if ( $plugin->registry()->is_configured() ) {
			add_action( 'plugins_loaded', array( $this, 'init' ), 20 );
		}
	}

	public function init(): void {
		if ( ! defined( 'WPFM_VERSION' ) || ! class_exists( 'WooCommerce' ) ) {
			return;
		}
		add_filter( 'tarkva_ait_translatable_post_types', array( $this, 'post_types' ) );
		add_filter( 'WP_Ajax_Helper\ajax_payload', array( $this, 'ajax_payload' ), 10, 2 );
		add_action( self::BATCH_HOOK, array( $this, 'batch_start' ), 0, 1 );
		add_action( self::BATCH_HOOK, array( $this, 'close' ), PHP_INT_MAX, 0 );
		add_action( 'action_scheduler_after_execute', array( $this, 'close_all' ), 0, 0 );
		add_action( 'action_scheduler_failed_execution', array( $this, 'close_all' ), 0, 0 );
		if ( is_admin() ) {
			add_action( 'add_meta_boxes_' . self::POST_TYPE, array( $this, 'add_meta_box' ) );
			add_action( 'save_post_' . self::POST_TYPE, array( $this, 'save_meta_box' ), 10, 1 );
		}
	}

	public function post_types( mixed $types ): mixed {
		return is_array( $types ) ? array_values( array_diff( $types, array( self::POST_TYPE ) ) ) : $types;
	}

	/** @param mixed ...$rest */
	public function ajax_payload( mixed $payload, mixed $handle = '', mixed ...$rest ): mixed {
		if ( ! is_string( $handle ) || self::AJAX_HANDLE !== str_replace( '-', '_', $handle ) || ! wp_doing_ajax() ) {
			return $payload;
		}
		$feed_id = FeedLanguage::feed_id( $payload );
		if ( ! $feed_id ) {
			return $payload;
		}
		$value = FeedLanguage::form_value( $payload, self::FIELD );
		$nonce = FeedLanguage::form_value( $payload, self::NONCE );
		if ( null !== $value && null !== $nonce && wp_verify_nonce( $nonce, self::FIELD ) && current_user_can( 'edit_post', $feed_id ) ) {
			$this->set_language( $feed_id, $value );
		}
		$batch = is_array( $payload ) && isset( $payload['info']['batch'] ) ? (int) $payload['info']['batch'] : 0;
		$this->open( $feed_id, 1 === $batch );
		return $payload;
	}

	/** @param mixed ...$rest */
	public function batch_start( mixed $data = null, mixed ...$rest ): void {
		$feed_id = is_array( $data ) && isset( $data['feed_id'] ) ? (int) $data['feed_id'] : 0;
		if ( $feed_id > 0 ) {
			$this->open( $feed_id, 1 === (int) ( $data['current_batch'] ?? 0 ) );
		} else {
			$this->scopes[] = false;
		}
	}

	private function open( int $feed_id, bool $first_batch ): void {
		$lang     = $this->language( $feed_id );
		$current  = $this->plugin->context()->current();
		$switched = $lang && ( ! $current || $current->id !== $lang->id );
		if ( $switched ) {
			$this->plugin->context()->switch_to( $lang );
		}
		$this->scopes[] = $switched;
		if ( 1 === count( $this->scopes ) ) {
			add_filter( 'tarkva_ait_html_record', '__return_false', PHP_INT_MAX );
			add_filter( 'tarkva_ait_gettext_record', '__return_false', PHP_INT_MAX );
			add_filter( 'found_posts', array( $this, 'prime' ), 10, 2 );
			FeedTexts::start();
		}
		if ( $first_batch ) {
			$this->maybe_purge_cache( $feed_id, $this->plugin->context()->current() );
			if ( $lang ) {
				FeedQueue::missing( $this->plugin, $lang );
			}
		}
	}

	public function close(): void {
		if ( ! $this->scopes ) {
			return;
		}
		if ( array_pop( $this->scopes ) ) {
			$this->plugin->context()->restore();
		}
		if ( ! $this->scopes ) {
			remove_filter( 'tarkva_ait_html_record', '__return_false', PHP_INT_MAX );
			remove_filter( 'tarkva_ait_gettext_record', '__return_false', PHP_INT_MAX );
			remove_filter( 'found_posts', array( $this, 'prime' ), 10 );
			FeedTexts::stop();
		}
	}

	public function close_all(): void {
		while ( $this->scopes ) {
			$this->close();
		}
	}

	public function language( int $feed_id ): ?Language {
		$lang = FeedLanguage::match( FeedLanguage::stored( $feed_id ), $this->plugin->registry()->all() );

		$lang = apply_filters( 'tarkva_ait_feed_language', $lang, $feed_id );
		return $lang instanceof Language ? $lang : null;
	}

	private function set_language( int $feed_id, string $value ): void {
		$lang = FeedLanguage::match( $value, $this->plugin->registry()->all() );
		if ( $lang ) {
			update_post_meta( $feed_id, self::META, $lang->locale );
		} else {
			delete_post_meta( $feed_id, self::META );
		}
	}

	/** @param mixed ...$rest */
	public function prime( mixed $found, mixed $query = null, mixed ...$rest ): mixed {
		$lang = $this->plugin->context()->current();
		if ( ! $lang || $lang->is_source() || ! $query instanceof \WP_Query || ! is_array( $query->posts ) || ! in_array( 'product', (array) $query->get( 'post_type' ), true ) ) {
			return $found;
		}
		$ids = array();
		foreach ( $query->posts as $p ) {
			$id = $p instanceof \WP_Post ? $p->ID : ( is_numeric( $p ) ? (int) $p : 0 );
			if ( $id > 0 ) {
				$ids[] = $id;
			}
		}
		if ( $ids ) {
			$this->plugin->get( 'preloader' )->prime( TextStore::OBJ_POST, $ids, $lang->id );
			$this->plugin->get( 'slugs' )->prime( SlugStore::TYPE_POST, $ids, $lang->id );
		}
		return $found;
	}

	private function maybe_purge_cache( int $feed_id, ?Language $lang ): void {
		$purge = 'Rex_Feed_Generator_Helper::wpfm_delete_feed_transients';
		if ( ! $lang || ! is_callable( $purge ) ) {
			return;
		}
		$stamp = $lang->locale;
		if ( ! $lang->is_source() ) {
			global $wpdb;
			$stamp .= '|' . (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GREATEST( COALESCE( ( SELECT MAX(updated_at) FROM %i WHERE lang_id = %d ), 0 ), COALESCE( ( SELECT MAX(updated_at) FROM %i WHERE lang_id = %d ), 0 ) )', Schema::table( 'translations' ), $lang->id, Schema::table( 'slugs' ), $lang->id ) );
		}
		if ( get_post_meta( $feed_id, self::STAMP_META, true ) !== $stamp ) {
			call_user_func( $purge, $feed_id );
			update_post_meta( $feed_id, self::STAMP_META, $stamp );
		}
	}

	public function add_meta_box(): void {
		add_meta_box( 'tarkva-ait-feed-language', __( 'Feed language', 'tarkva-ai-translations' ), array( $this, 'render_meta_box' ), self::POST_TYPE, 'side', 'high' );
	}

	public function render_meta_box( mixed $post ): void {
		$feed_id = $post instanceof \WP_Post ? $post->ID : 0;
		$current = $this->language( $feed_id );
		$source  = $this->plugin->registry()->source();
		wp_nonce_field( self::FIELD, self::NONCE );
		echo '<select name="' . esc_attr( self::FIELD ) . '" id="tarkva-ait-feed-language-select" aria-labelledby="tarkva-ait-feed-language-title" style="width:100%">';
		/* translators: %s: source language name */
		echo '<option value="">' . esc_html( sprintf( __( 'Source language (%s)', 'tarkva-ai-translations' ), $source ? $source->name : '' ) ) . '</option>';
		foreach ( $this->plugin->registry()->all() as $lang ) {
			if ( $lang->is_source() ) {
				continue;
			}
			echo '<option value="' . esc_attr( $lang->locale ) . '"' . selected( $current && $current->id === $lang->id, true, false ) . '>' . esc_html( $lang->name . ' (' . $lang->locale . ')' ) . '</option>';
		}
		echo '</select><p class="description">' . esc_html__( 'Titles, descriptions, categories and product links in this feed use this language. Untranslated texts fall back to the source language.', 'tarkva-ai-translations' ) . '</p>';
	}

	public function save_meta_box( mixed $post_id ): void {
		$post_id = (int) $post_id;
		if ( ! isset( $_POST[ self::NONCE ], $_POST[ self::FIELD ] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST[ self::NONCE ] ) ), self::FIELD ) ) {
			return;
		}
		if ( wp_is_post_autosave( $post_id ) || wp_is_post_revision( $post_id ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		$this->set_language( $post_id, sanitize_text_field( wp_unslash( $_POST[ self::FIELD ] ) ) );
	}
}
