<?php

namespace TarkvaAit\Compat\ProductFeeds;

use TarkvaAit\Core\Module;
use TarkvaAit\Plugin;

defined( 'ABSPATH' ) || exit;

final class ProductFeedProModule implements Module {

	private const FIELD = 'tarkva_ait_feed_language';
	private const NONCE = 'tarkva_ait_feed_language_nonce';

	private Plugin $plugin;

	private bool $switched = false;

	public function register( Plugin $plugin ): void {
		$this->plugin = $plugin;
		if ( $plugin->registry()->is_configured() ) {
			add_action( 'plugins_loaded', array( $this, 'init' ), 20 );
		}
	}

	public function init(): void {
		if ( ! class_exists( '\AdTribes\PFP\Factories\Product_Feed' ) || ! class_exists( 'WooCommerce' ) ) {
			return;
		}
		add_action( 'adt_general_feed_settings_after_refresh_interval', array( $this, 'field' ) );
		add_action( 'adt_after_process_general_tab_form', array( $this, 'save' ), 10, 1 );
		add_action( 'adt_before_product_feed_batch_processing', array( $this, 'batch_start' ), 0, 2 );
		add_action( 'adt_after_product_feed_generation', array( $this, 'restore' ), PHP_INT_MAX );
		add_action( 'action_scheduler_after_execute', array( $this, 'restore' ), 0 );
		add_action( 'action_scheduler_failed_execution', array( $this, 'restore' ), 0 );
	}

	private static function feed_id( mixed $feed ): int {
		if ( is_object( $feed ) && isset( $feed->id ) ) {
			return (int) $feed->id;
		}
		return is_array( $feed ) && isset( $feed['id'] ) ? (int) $feed['id'] : 0;
	}

	/** @param mixed $feed */
	public function field( mixed $feed ): void {
		$current = (string) get_post_meta( self::feed_id( $feed ), ProductFeedsModule::META, true );
		echo '<tr><td><span>' . esc_html__( 'Feed language', 'tarkva-ai-translations' ) . ':</span></td><td>';
		wp_nonce_field( self::FIELD, self::NONCE );
		echo '<select name="' . esc_attr( self::FIELD ) . '"><option value="">' . esc_html__( 'Default language', 'tarkva-ai-translations' ) . '</option>';
		foreach ( $this->plugin->registry()->targets() as $lang ) {
			printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( $lang->locale ), selected( $current, $lang->locale, false ), esc_html( $lang->name ) );
		}
		echo '</select></td></tr>';
	}

	/** @param mixed $feed */
	public function save( mixed $feed ): void {
		$id = self::feed_id( $feed );
		if ( ! $id || ! isset( $_POST[ self::NONCE ], $_POST[ self::FIELD ] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST[ self::NONCE ] ) ), self::FIELD ) || ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$locale = sanitize_text_field( wp_unslash( $_POST[ self::FIELD ] ) );
		$lang   = '' === $locale ? null : $this->plugin->registry()->by_locale( $locale );
		if ( $lang && ! $lang->is_source() ) {
			update_post_meta( $id, ProductFeedsModule::META, $lang->locale );
		} else {
			delete_post_meta( $id, ProductFeedsModule::META );
		}
	}

	public function batch_start( mixed $feed_id = 0, mixed $offset = 0 ): void {
		$this->restore();
		$locale = (string) get_post_meta( (int) $feed_id, ProductFeedsModule::META, true );
		$lang   = '' === $locale ? null : $this->plugin->registry()->by_locale( $locale );
		if ( ! $lang || $lang->is_source() ) {
			return;
		}
		if ( 0 === (int) $offset ) {
			FeedQueue::missing( $this->plugin, $lang );
		}
		$this->plugin->context()->switch_to( $lang );
		$this->switched = true;
		add_filter( 'tarkva_ait_html_record', '__return_false', PHP_INT_MAX );
		add_filter( 'tarkva_ait_gettext_record', '__return_false', PHP_INT_MAX );
		FeedTexts::start();
		add_action( 'shutdown', array( $this, 'restore' ), 0 );
	}

	public function restore(): void {
		if ( ! $this->switched ) {
			return;
		}
		$this->switched = false;
		$this->plugin->context()->restore();
		remove_filter( 'tarkva_ait_html_record', '__return_false', PHP_INT_MAX );
		remove_filter( 'tarkva_ait_gettext_record', '__return_false', PHP_INT_MAX );
		FeedTexts::stop();
	}
}
