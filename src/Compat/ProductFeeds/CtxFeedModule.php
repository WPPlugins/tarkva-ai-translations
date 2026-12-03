<?php

namespace TarkvaAit\Compat\ProductFeeds;

use TarkvaAit\Core\Module;
use TarkvaAit\Plugin;

defined( 'ABSPATH' ) || exit;

final class CtxFeedModule implements Module {

	private Plugin $plugin;

	private bool $switched = false;

	public function register( Plugin $plugin ): void {
		$this->plugin = $plugin;
		if ( $plugin->registry()->is_configured() ) {
			add_action( 'plugins_loaded', array( $this, 'init' ), 20 );
		}
	}

	public function init(): void {
		if ( ! class_exists( '\CTXFeed\V8\Feed\FeedGenerator' ) || ! class_exists( 'WooCommerce' ) ) {
			return;
		}
		add_action( 'ctxfeed_before_generate_batch', array( $this, 'batch_start' ), 0, 2 );
		add_action( 'ctxfeed_after_generate_batch', array( $this, 'restore' ), PHP_INT_MAX, 0 );
		add_action( 'action_scheduler_after_execute', array( $this, 'restore' ), 0, 0 );
		add_action( 'action_scheduler_failed_execution', array( $this, 'restore' ), 0, 0 );
	}

	public static function language_of( string $option_value ): string {
		$feed  = maybe_unserialize( $option_value );
		$rules = is_array( $feed ) && isset( $feed['feedrules'] ) ? $feed['feedrules'] : $feed;
		return is_array( $rules ) ? (string) ( $rules['feedLanguage'] ?? '' ) : '';
	}

	public function batch_start( mixed $feed_name = '', mixed $offset = 0 ): void {
		$value = get_option( 'wf_feed_' . (string) $feed_name, '' );
		$lang  = FeedLanguage::match( self::language_of( is_string( $value ) ? $value : (string) maybe_serialize( $value ) ), $this->plugin->registry()->all() );
		if ( $this->switched || ! $lang ) {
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
