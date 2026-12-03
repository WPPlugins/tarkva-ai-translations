<?php

namespace TarkvaAit\Compat\PdfInvoices;

use TarkvaAit\Compat\WooCommerce\WooCommerceModule;
use TarkvaAit\Core\Module;
use TarkvaAit\Language\Language;
use TarkvaAit\Plugin;
use TarkvaAit\Store\Text;

defined( 'ABSPATH' ) || exit;

final class PdfInvoicesModule implements Module {
	private const TEXT_KEYS = array( 'footer', 'extra_1', 'extra_2', 'extra_3', 'shop_address_additional' );

	private const OPTION = 'wpo_wcpdf_settings_general';

	private const EDITOR = 'wpo_wcpdf_editor_settings';

	private const NOT_TEXT = '/(^|_)(css|style|styles|color|colour|font|class|width|height|size|align|alignment|format|url|link|image|logo|date|type|id|key|position|border|margin|padding|show|hide|enabled|display)(_|$)/i';

	public const OPTION_TRANSLATE = 'tarkva_ait_translate_invoices';

	private Plugin $plugin;

	/** @var array<int, bool> */
	private array $open = array();

	public function register( Plugin $plugin ): void {
		$this->plugin = $plugin;
		if ( $plugin->registry()->is_configured() ) {
			add_action( 'plugins_loaded', array( $this, 'init' ), 20 );
		}
	}

	public function init(): void {
		if ( ! function_exists( 'WPO_WCPDF' ) || ! class_exists( 'WooCommerce' ) ) {
			return;
		}
		add_action( 'wpo_wcpdf_before_html', array( $this, 'before_html' ), 1, 2 );
		add_action( 'wpo_wcpdf_after_html', array( $this, 'after_html' ), PHP_INT_MAX, 2 );
		add_filter( 'tarkva_ait_registered_options', array( $this, 'options' ) );
		add_filter( 'wpo_wcpdf_filename', array( $this, 'filename' ), 20, 5 );
		add_filter( 'wpo_wcpdf_get_html', array( $this, 'inspect' ), PHP_INT_MAX, 2 );
		add_filter( 'wpo_wcpdf_default_locale', array( $this, 'pro_locale' ), 20, 3 );
		foreach ( self::TEXT_KEYS as $key ) {
			add_filter( "wpo_wcpdf_{$key}_settings_text", array( $this, 'settings_text' ), 20, 2 );
		}
	}

	/** @param mixed ...$rest */
	public function before_html( mixed $type = '', mixed $document = null, mixed ...$rest ): void {
		if ( ! is_object( $document ) ) {
			return;
		}
		$lang     = $this->language_for( $document, is_string( $type ) ? $type : '' );
		$current  = $this->plugin->context()->current();
		$switched = $lang && ( ! $current || $current->id !== $lang->id );
		$this->before[ spl_object_id( $document ) ] = get_locale();
		if ( $switched ) {
			$this->plugin->context()->switch_to( $lang );
		}
		$this->open[ spl_object_id( $document ) ] = $switched;
	}

	/** @var array<int, string> */
	private array $before = array();

	/** @param mixed ...$rest */
	public function after_html( mixed $type = '', mixed $document = null, mixed ...$rest ): void {
		if ( ! is_object( $document ) || ! isset( $this->open[ spl_object_id( $document ) ] ) ) {
			return;
		}
		$switched = $this->open[ spl_object_id( $document ) ];
		$locale   = $this->before[ spl_object_id( $document ) ] ?? '';
		unset( $this->open[ spl_object_id( $document ) ], $this->before[ spl_object_id( $document ) ] );
		if ( $switched ) {
			$this->plugin->context()->restore();
		}
		for ( $i = 0; $i < 3 && '' !== $locale && is_locale_switched() && get_locale() !== $locale; $i++ ) {
			restore_previous_locale();
		}
	}

	public function inspect( mixed $html, mixed $document = null ): mixed {
		if ( ! is_string( $html ) || ! is_object( $document ) ) {
			return $html;
		}
		$lang = $this->language_for( $document, method_exists( $document, 'get_type' ) ? (string) $document->get_type() : '' );
		if ( $lang && ! $lang->is_source() ) {
			$this->plugin->get( 'gettext' )->inspect_document( $html, $lang );
		}
		return $html;
	}

	private bool $in_filename = false;

	/** @param mixed ...$rest */
	public function filename( mixed $filename, mixed $type = '', mixed $order_ids = array(), mixed $context = '', mixed $args = array(), mixed ...$rest ): mixed {
		if ( $this->in_filename || ! is_string( $filename ) || ! is_array( $order_ids ) || 1 !== count( $order_ids ) || ! function_exists( 'wcpdf_get_document' ) ) {
			return $filename;
		}
		$order    = wc_get_order( (int) reset( $order_ids ) );
		$document = $order ? wcpdf_get_document( (string) $type, $order ) : null;
		if ( ! is_object( $document ) || ! method_exists( $document, 'get_filename' ) ) {
			return $filename;
		}
		$lang    = $this->language_for( $document, (string) $type );
		$current = $this->plugin->context()->current();
		if ( ! $lang || ( $current && $current->id === $lang->id ) ) {
			return $filename;
		}
		$this->in_filename = true;
		try {
			return (string) $this->plugin->context()->with( $lang, static fn() => $document->get_filename( is_string( $context ) ? $context : 'download', is_array( $args ) ? $args : array() ) );
		} catch ( \Throwable ) {
			return $filename;
		} finally {
			$this->in_filename = false;
		}
	}

	/** @param mixed ...$rest */
	public function pro_locale( mixed $locale, mixed $order_id = 0, mixed $type = '', mixed ...$rest ): mixed {
		$pro     = function_exists( 'WPO_WCPDF_Pro' ) ? WPO_WCPDF_Pro() : null;
		$setting = is_object( $pro ) && isset( $pro->functions->pro_settings ) && is_array( $pro->functions->pro_settings ) ? (string) ( $pro->functions->pro_settings['document_language'] ?? 'order' ) : 'order';
		if ( 'order' !== $setting ) {
			return $locale;
		}
		$order = wc_get_order( (int) $order_id );
		$lang  = $order ? $this->order_language( $order, is_string( $type ) ? $type : '' ) : null;
		return $lang ? $lang->locale : $locale;
	}

	private function language_for( object $document, string $type ): ?Language {
		return $this->order_language( property_exists( $document, 'order' ) ? $document->order : null, $type );
	}

	private function order_language( mixed $order, string $type ): ?Language {
		if ( '0' === (string) get_option( self::OPTION_TRANSLATE, '1' ) ) {
			return $this->plugin->registry()->source();
		}
		if ( $order instanceof \WC_Order_Refund ) {
			$order = wc_get_order( $order->get_parent_id() );
		}
		if ( ! $order instanceof \WC_Order ) {
			return null;
		}
		$locale = (string) $order->get_meta( WooCommerceModule::ORDER_META );
		if ( '' === $locale && $order->get_customer_id() ) {
			$locale = (string) get_user_meta( $order->get_customer_id(), WooCommerceModule::USER_META, true );
		}
		$lang = '' !== $locale ? $this->plugin->registry()->by_locale( $locale ) : null;

		$lang = apply_filters( 'tarkva_ait_pdf_document_language', $lang, $type, $order );
		return $lang instanceof Language ? $lang : null;
	}

	public function options( mixed $options ): mixed {
		if ( ! is_array( $options ) ) {
			return $options;
		}
		$tree = array();
		foreach ( self::TEXT_KEYS as $key ) {
			$tree[ $key ] = array( 'default' => true );
		}
		$options[ self::OPTION ] = isset( $options[ self::OPTION ] ) && is_array( $options[ self::OPTION ] ) ? array_replace_recursive( $options[ self::OPTION ], $tree ) : $tree;
		$editor                  = self::text_tree( get_option( self::EDITOR, array() ) );
		if ( is_array( $editor ) && ! isset( $options[ self::EDITOR ] ) ) {
			$options[ self::EDITOR ] = $editor;
		}
		return $options;
	}

	/** @return array<string, mixed>|true|null */
	public static function text_tree( mixed $value, string $key = '' ): array|bool|null {
		if ( '' !== $key && preg_match( self::NOT_TEXT, $key ) ) {
			return null;
		}
		if ( is_object( $value ) ) {
			$value = (array) $value;
		}
		if ( is_string( $value ) ) {
			$text = trim( wp_strip_all_tags( $value ) );
			return '' !== $text && preg_match( '/\p{L}/u', $text ) && ! preg_match( '/^[a-z0-9_.#\-]*$/', $text ) && ! preg_match( '/[{};]\s*$|^\s*[.#]?[\w-]+\s*\{/', $text ) ? true : null;
		}
		if ( ! is_array( $value ) ) {
			return null;
		}
		$tree = array();
		foreach ( $value as $k => $v ) {
			$sub = self::text_tree( $v, (string) $k );
			if ( null !== $sub ) {
				$tree[ (string) $k ] = $sub;
			}
		}
		return $tree ? $tree : null;
	}

	/** @param mixed ...$rest */
	public function settings_text( mixed $text, mixed $document = null, mixed ...$rest ): mixed {
		$lang   = $this->plugin->context()->current();
		$source = $this->plugin->registry()->source();
		if ( ! is_string( $text ) || '' === $text || ! $lang || $lang->is_source() || ! $source || ! is_object( $document ) || ! method_exists( $document, 'get_setting' ) ) {
			return $text;
		}
		$key = (string) preg_replace( '/^wpo_wcpdf_(.+)_settings_text$/', '$1', current_filter() );
		try {
			$raw = $document->get_setting( $key );
		} catch ( \Throwable ) {
			return $text;
		}
		$raw = is_array( $raw ) ? ( $raw['default'] ?? reset( $raw ) ) : $raw;
		if ( ! is_string( $raw ) || '' === trim( $raw ) ) {
			return $text;
		}
		$format = $raw !== wp_strip_all_tags( $raw ) ? Text::FORMAT_HTML : Text::FORMAT_PLAIN;
		$found  = $this->plugin->get( 'text_store' )->translations_by_text( array( $raw ), $format, $source->id, $lang->id );
		$tr     = $found[ Text::normalize( $raw, $format ) ] ?? null;
		if ( null === $tr ) {
			return $text;
		}
		$plain = wptexturize( trim( $raw ) );
		if ( wpautop( $plain ) === $text ) {
			return wp_kses_post( wpautop( wptexturize( trim( $tr ) ) ) );
		}
		return $plain === $text ? wp_kses_post( wptexturize( trim( $tr ) ) ) : $text;
	}
}
