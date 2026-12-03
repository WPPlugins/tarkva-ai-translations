<?php

namespace TarkvaAit\Compat\Retainful;

use TarkvaAit\Gettext\DynamicStrings;
use TarkvaAit\Compat\WooCommerce\WooCommerceModule;
use TarkvaAit\Core\Module;
use TarkvaAit\Import\JunkFilter;
use TarkvaAit\Language\Language;
use TarkvaAit\Plugin;

defined( 'ABSPATH' ) || exit;

final class RetainfulModule implements Module {
	public const OBJECT_TYPE = \TarkvaAit\Store\TextStore::OBJ_RETAINFUL;

	public const OPTION = 'retainful_settings';

	private const SETTINGS_KEYS = array( 'rnoc_cart_capture_msg', 'rnoc_sms_capture_msg' );

	private const RULES = array(
		'retainful_payload' => '/"(?:cart_token|cart_hash)"\s*:/',
		'retainful_key'     => '/^(?:rnoc|retainful)[_-][a-z0-9_-]+$/i',
	);

	private const POPUP_HANDLE = 'rtfl_popups-site';

	private const POPUP_TEXT_KEYS = array( 'heading', 'subheading', 'title', 'description', 'placeholder', 'label', 'text', 'buttonText', 'customHtml' );

	private Plugin $plugin;

	private bool $popups_done = false;

	private ?DynamicStrings $strings = null;

	public function register( Plugin $plugin ): void {
		$this->plugin = $plugin;
		if ( $plugin->registry()->is_configured() ) {
			add_action( 'plugins_loaded', array( $this, 'init' ), 20 );
			add_action( 'wp_print_scripts', array( $this, 'popups' ), 1 );
			add_action( 'wp_print_footer_scripts', array( $this, 'popups' ), 1 );
		}
	}

	public function init(): void {
		if ( ! defined( 'RNOC_VERSION' ) || ! defined( 'RNOC_TEXT_DOMAIN' ) ) {
			return;
		}
		$this->strings = new DynamicStrings( $this->plugin, (string) RNOC_TEXT_DOMAIN, self::OBJECT_TYPE, 'compat:retainful' );
		$this->strings->register();
		add_action( 'tarkva_ait_sync_finished', array( $this, 'sync' ) );
		add_action( 'update_option_' . self::OPTION, array( $this, 'sync' ) );
		add_action( 'add_option_' . self::OPTION, array( $this, 'sync' ) );

		add_filter( 'rnoc_api_get_order_data', array( $this, 'order_data' ), 20, 2 );

		add_filter( 'tarkva_ait_junk_rules', array( $this, 'junk_rules' ) );
		add_filter( 'tarkva_ait_html_record', array( $this, 'veto_html' ), 10, 2 );
	}

	public function popups(): void {
		$lang = $this->plugin->context()->current();
		if ( $this->popups_done || ! $lang || $lang->is_source() || is_admin() || ! function_exists( 'wp_scripts' ) ) {
			return;
		}
		$scripts = wp_scripts();
		$data    = $scripts->get_data( self::POPUP_HANDLE, 'data' );
		if ( ! is_string( $data ) || ! preg_match( '/^(\s*var\s+retainful_popup_localize_data\s*=\s*)(\{.*\})(\s*;\s*)$/s', $data, $m ) ) {
			return;
		}
		$outer  = json_decode( $m[2], true );
		$popups = is_array( $outer ) && isset( $outer['popup_data']['data'] ) && is_string( $outer['popup_data']['data'] ) ? json_decode( $outer['popup_data']['data'], true ) : null;
		if ( ! is_array( $popups ) ) {
			return;
		}
		foreach ( $popups as $i => $popup ) {
			if ( isset( $popup['data']['content'] ) && is_array( $popup['data']['content'] ) ) {
				$popups[ $i ]['data']['content'] = $this->popup_texts( $popup['data']['content'] );
			}
			foreach ( (array) ( $popup['data']['targeting']['pages']['rules'] ?? array() ) as $r => $rule ) {
				if ( is_array( $rule ) && isset( $rule['value'] ) && is_string( $rule['value'] ) ) {
					$popups[ $i ]['data']['targeting']['pages']['rules'][ $r ]['value'] = $this->page_path( $rule['value'], $lang );
				}
			}
		}
		$outer['popup_data']['data'] = (string) wp_json_encode( $popups );
		$this->popups_done           = true;
		$scripts->add_data( self::POPUP_HANDLE, 'data', $m[1] . wp_json_encode( $outer, JSON_HEX_TAG | JSON_UNESCAPED_SLASHES ) . $m[3] );
	}

	/**
	 * @param array<string, mixed> $node
	 * @return array<string, mixed>
	 */
	private function popup_texts( array $node ): array {
		foreach ( $node as $key => $value ) {
			if ( is_array( $value ) ) {
				$node[ $key ] = $this->popup_texts( $value );
			} elseif ( is_string( $value ) && '' !== trim( $value ) && in_array( (string) $key, self::POPUP_TEXT_KEYS, true ) ) {
				$node[ $key ] = $this->plugin->get( 'html_fallback' )->translate( $value, 'compat:retainful' );
			}
		}
		return $node;
	}

	private function page_path( string $path, Language $lang ): string {
		$page = get_page_by_path( trim( $path, '/' ) );
		if ( ! $page instanceof \WP_Post ) {
			return $path;
		}
		$url = $this->plugin->get( 'links' )->in_language( $lang, static fn() => get_permalink( $page ) );
		$out = is_string( $url ) ? wp_parse_url( $url, PHP_URL_PATH ) : null;
		return is_string( $out ) && '' !== $out ? $out : $path;
	}

	public function sync(): void {
		$settings = get_option( self::OPTION, array() );
		$values   = array();
		foreach ( self::SETTINGS_KEYS as $key ) {
			if ( is_array( $settings ) && isset( $settings[ $key ] ) && is_string( $settings[ $key ] ) && '' !== trim( $settings[ $key ] ) ) {
				$values[ 'settings/' . $key ] = $settings[ $key ];
			}
		}
		$this->strings?->sync( $values ? array( 0 => $values ) : array(), 'rnoc:' );
	}

	/**
	 * @param mixed $data
	 * @param mixed $order
	 */
	public function order_data( mixed $data, mixed $order = null ): mixed {
		if ( ! is_array( $data ) || ! $order instanceof \WC_Order ) {
			return $data;
		}
		$lang = $this->order_language( $order );
		if ( ! $lang ) {
			return $data;
		}
		$data['customer_locale'] = $lang->locale;
		try {
			return $this->plugin->context()->with( $lang, fn() => $this->localize_order_data( $data, $order ) );
		} catch ( \Throwable ) {
			return $data;
		}
	}

	/**
	 * @param array<string, mixed> $data
	 * @return array<string, mixed>
	 */
	private function localize_order_data( array $data, \WC_Order $order ): array {
		$items = array();
		foreach ( $order->get_items() as $item ) {
			if ( $item instanceof \WC_Order_Item_Product ) {
				$items[ (int) $item->get_variation_id() ?: (int) $item->get_product_id() ] = $item;
			}
		}
		if ( isset( $data['line_items'] ) && is_array( $data['line_items'] ) ) {
			foreach ( $data['line_items'] as $i => $line ) {
				if ( ! is_array( $line ) ) {
					continue;
				}
				$id      = (int) ( $line['variant_id'] ?? 0 ) ?: (int) ( $line['product_id'] ?? 0 );
				$product = $id ? wc_get_product( $id ) : null;
				if ( ! $product ) {
					continue;
				}
				if ( isset( $line['title'] ) && is_string( $line['title'] ) ) {
					$data['line_items'][ $i ]['title'] = isset( $items[ $id ] ) ? (string) apply_filters( 'woocommerce_order_item_name', $items[ $id ]->get_name(), $items[ $id ], false ) : $product->get_name(); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's own filter, applied as WooCommerce does
				}
				if ( isset( $line['product_url'] ) && is_string( $line['product_url'] ) ) {
					$data['line_items'][ $i ]['product_url'] = esc_url_raw( (string) $product->get_permalink() );
				}
			}
		}
		if ( isset( $data['abandoned_checkout_url'] ) && is_string( $data['abandoned_checkout_url'] ) ) {
			$data['abandoned_checkout_url'] = $this->prefixed( $data['abandoned_checkout_url'] );
		}
		return $data;
	}

	private function prefixed( string $url ): string {
		$home = untrailingslashit( (string) get_option( 'home' ) );
		$path = str_starts_with( $url, $home ) ? substr( $url, strlen( $home ) ) : null;
		if ( null === $path ) {
			return $url;
		}
		$new = home_url( '/' . ltrim( (string) strtok( $path, '?' ), '/' ) );
		$q   = strpos( $path, '?' );
		return esc_url_raw( $new . ( false === $q ? '' : substr( $path, $q ) ) );
	}

	private function order_language( \WC_Order $order ): ?Language {
		$locale = (string) $order->get_meta( WooCommerceModule::ORDER_META );
		if ( '' === $locale && $order->get_customer_id() ) {
			$locale = (string) get_user_meta( $order->get_customer_id(), WooCommerceModule::USER_META, true );
		}
		return '' === $locale ? null : $this->plugin->registry()->by_locale( $locale );
	}

	/** @param mixed $rules */
	public function junk_rules( mixed $rules ): mixed {
		return is_array( $rules ) ? array_merge( $rules, self::RULES ) : $rules;
	}

	/** @param mixed ...$rest */
	public function veto_html( mixed $record, mixed $text = '', mixed ...$rest ): mixed {
		if ( ! $record || ! is_string( $text ) ) {
			return $record;
		}
		$reason = ( new JunkFilter( self::RULES ) )->check_source( $text );
		return null !== $reason && str_starts_with( $reason, JunkFilter::REASON_EXTRA ) ? false : $record;
	}
}
