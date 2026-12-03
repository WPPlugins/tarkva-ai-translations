<?php

namespace TarkvaAit\Compat\ProductFilter;

use TarkvaAit\Gettext\DynamicStrings;
use TarkvaAit\Core\Module;
use TarkvaAit\Plugin;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- read-only select from WBW's own table (name from $wpdb->prefix, %i placeholder); needed because WBW's classes are not loaded in WP-CLI.

final class ProductFilterModule implements Module {
	public const OBJECT_TYPE = \TarkvaAit\Store\TextStore::OBJ_PRODUCT_FILTER;

	public const DOMAIN = 'woo-product-filter';

	private const RULES = array(
		'wpf_json' => '/^\s*[\[{].*"(?:f_[a-z_]+|posts_per_page|filters|order|uniqId)"\s*:/s',
		'wpf_key'  => '/^wpf_[a-z0-9_]+$/i',
	);

	private Plugin $plugin;

	private ?DynamicStrings $strings = null;

	private bool $resync = false;

	public function register( Plugin $plugin ): void {
		$this->plugin = $plugin;
		if ( $plugin->registry()->is_configured() ) {
			add_action( 'plugins_loaded', array( $this, 'init' ), 20 );
		}
	}

	public function init(): void {
		if ( ! defined( 'WPF_VERSION' ) || ! defined( 'WPF_DB_PREF' ) ) {
			return;
		}
		$this->strings = new DynamicStrings( $this->plugin, self::DOMAIN, self::OBJECT_TYPE, 'compat:product-filter' );

		add_action( 'tarkva_ait_sync_finished', array( $this, 'sync' ) );
		add_filter( 'wpf_woobewoo_pf_filter_settings_saving_data', array( $this, 'schedule_sync' ) );

		add_filter( 'wpf_controlFilterSettings', array( $this, 'block' ), 20 );
		add_filter( 'wpf_addHtmlBeforeFilter', array( $this, 'wrapper' ), 20, 3 );

		add_filter( 'tarkva_ait_junk_rules', array( $this, 'junk_rules' ) );
	}

	/** @param mixed $data */
	public function schedule_sync( mixed $data ): mixed {
		if ( ! $this->resync ) {
			$this->resync = true;
			add_action( 'shutdown', array( $this, 'sync' ) );
		}
		return $data;
	}

	public function sync(): void {
		global $wpdb;
		$table = $wpdb->prefix . WPF_DB_PREF . 'filters';
		try {
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) !== $table ) {
				return;
			}
			$objects = array();
			foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT id, setting_data FROM %i', $table ) ) as $row ) {
				foreach ( FilterStrings::extract( maybe_unserialize( (string) $row->setting_data ) ) as $index => $values ) {
					$objects[ (int) $row->id * 1000 + (int) $index ] = $values;
				}
			}
			$this->strings?->sync( $objects, 'wpf:' );
		} catch ( \Throwable ) {
		}
	}

	/** @param mixed $block */
	public function block( mixed $block ): mixed {
		if ( ! is_array( $block ) || ! isset( $block['settings'] ) || ! is_array( $block['settings'] ) || ! $this->strings || ! $this->plugin->context()->is_translating() ) {
			return $block;
		}
		try {
			$block['settings'] = FilterStrings::translate_block( $block['settings'], array( $this->strings, 'translate' ) );
		} catch ( \Throwable ) {
			return $block;
		}
		return $block;
	}

	/** @param mixed ...$rest */
	public function wrapper( mixed $html, mixed ...$rest ): mixed {
		if ( ! is_string( $html ) || ! $this->strings || ! $this->plugin->context()->is_translating() || ! preg_match( '/\sdata-filter-settings="([^"]*)"/', $html, $m ) ) {
			return $html;
		}
		try {
			$data = json_decode( html_entity_decode( $m[1], ENT_COMPAT, 'UTF-8' ), true );
			if ( ! is_array( $data ) || ! isset( $data['settings'] ) || ! is_array( $data['settings'] ) ) {
				return $html;
			}
			$data['settings'] = FilterStrings::translate_settings( $data['settings'], array( $this->strings, 'translate' ) );
			$json             = wp_json_encode( $data, JSON_UNESCAPED_UNICODE );
			if ( ! is_string( $json ) ) {
				return $html;
			}
			return str_replace( $m[0], ' data-filter-settings="' . esc_attr( $json ) . '"', $html );
		} catch ( \Throwable ) {
			return $html;
		}
	}

	/** @param mixed $rules */
	public function junk_rules( mixed $rules ): mixed {
		return is_array( $rules ) ? array_merge( $rules, self::RULES ) : $rules;
	}
}
