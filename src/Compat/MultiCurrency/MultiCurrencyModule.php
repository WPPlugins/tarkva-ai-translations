<?php

namespace TarkvaAit\Compat\MultiCurrency;

use TarkvaAit\Core\Module;
use TarkvaAit\Plugin;
use TarkvaAit\Store\TextStore;

defined( 'ABSPATH' ) || exit;

final class MultiCurrencyModule implements Module {

	private const OPTION = 'woo_multi_currency_params';

	private const TEXT_KEYS = array( 'design_title' );

	private Plugin $plugin;

	public function register( Plugin $plugin ): void {
		$this->plugin = $plugin;
		if ( $plugin->registry()->is_configured() ) {
			add_action( 'plugins_loaded', array( $this, 'init' ), 20 );
		}
	}

	public function init(): void {
		if ( null === self::data_class() ) {
			return;
		}
		add_filter( 'woocommerce_cart_fragment_name', array( $this, 'scope_key' ), 20 );
		add_filter( 'woocommerce_cart_hash_key', array( $this, 'scope_key' ), 20 );
		add_filter( 'tarkva_ait_registered_options', array( $this, 'options' ) );
		add_filter( 'wmc_get_design_title', array( $this, 'design_title' ), 20 );
	}

	private static function data_class(): ?string {
		foreach ( array( 'WOOMULTI_CURRENCY_F_Data', 'WOOMULTI_CURRENCY_Data' ) as $class ) {
			if ( class_exists( $class ) && method_exists( $class, 'get_ins' ) ) {
				return $class;
			}
		}
		return null;
	}

	private function current_currency(): string {
		$class = self::data_class();
		try {
			$data = null === $class ? null : $class::get_ins();
			return is_object( $data ) && method_exists( $data, 'get_current_currency' ) ? (string) $data->get_current_currency() : '';
		} catch ( \Throwable ) {
			return '';
		}
	}

	public function scope_key( mixed $key ): mixed {
		return is_string( $key ) ? self::scoped( $key, $this->current_currency() ) : $key;
	}

	public static function scoped( string $key, string $currency ): string {
		$currency = strtolower( (string) preg_replace( '/[^A-Za-z]/', '', $currency ) );
		return '' === $currency ? $key : $key . '_' . $currency;
	}

	public function options( mixed $options ): mixed {
		if ( ! is_array( $options ) ) {
			return $options;
		}
		$tree                    = array_fill_keys( self::TEXT_KEYS, true );
		$options[ self::OPTION ] = isset( $options[ self::OPTION ] ) && is_array( $options[ self::OPTION ] ) ? array_replace_recursive( $options[ self::OPTION ], $tree ) : $tree;
		return $options;
	}

	public function design_title( mixed $title ): mixed {
		$lang = $this->plugin->context()->current();
		if ( ! is_string( $title ) || '' === trim( $title ) || ! $lang || $lang->is_source() ) {
			return $title;
		}
		$translated = $this->plugin->get( 'preloader' )->get( TextStore::OBJ_OPTION, 0, 'option:' . self::OPTION . '/design_title', $lang->id );
		return null === $translated ? $title : \TarkvaAit\Store\Kses::text( $translated, (string) $title );
	}
}
