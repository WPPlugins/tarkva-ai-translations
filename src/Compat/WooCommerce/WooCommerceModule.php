<?php

namespace TarkvaAit\Compat\WooCommerce;

use TarkvaAit\Core\Module;
use TarkvaAit\Language\Language;
use TarkvaAit\Plugin;
use TarkvaAit\Queue\QueueStore;
use TarkvaAit\Store\Text;
use TarkvaAit\Store\TextStore;

defined( 'ABSPATH' ) || exit;

final class WooCommerceModule implements Module {

	public const ORDER_META = '_tarkva_ait_lang';

	public const OPTION_EMAILS = 'tarkva_ait_translate_emails';
	public const USER_META  = '_tarkva_ait_lang';

	private const OBJ_ATTRIBUTE = TextStore::OBJ_WC_ATTRIBUTE;

	private const OBJ_TAX_RATE = TextStore::OBJ_WC_TAX_RATE;

	/** @var array<int, array<int, string>> */
	private array $tax_labels = array();

	private Plugin $plugin;

	/** @var array<int, true> */
	private array $switched = array();

	/** @var array<int, string>|null */
	private ?array $labels = null;

	private int $saving = 0;

	private bool $naming = false;

	public function register( Plugin $plugin ): void {
		$this->plugin = $plugin;
		if ( $plugin->registry()->is_configured() ) {
			add_action( 'plugins_loaded', array( $this, 'init' ), 5 );
		}
	}

	/** @param mixed $options */
	public function text_options( mixed $options ): mixed {
		if ( ! is_array( $options ) ) {
			return $options;
		}
		foreach ( array( 'woocommerce_demo_store_notice', 'woocommerce_registration_privacy_policy_text', 'woocommerce_checkout_privacy_policy_text', 'woocommerce_checkout_terms_and_conditions_checkbox_text', 'woocommerce_email_footer_text' ) as $name ) {
			$options[ $name ] ??= true;
		}
		$email = array_fill_keys( array( 'subject', 'heading', 'additional_content', 'subject_full', 'subject_partial', 'heading_full', 'heading_partial', 'subject_paid', 'heading_paid' ), true );
		foreach ( array( 'customer_on_hold_order', 'customer_processing_order', 'customer_completed_order', 'customer_refunded_order', 'customer_invoice', 'customer_note', 'customer_reset_password', 'customer_new_account' ) as $id ) {
			$options[ 'woocommerce_' . $id . '_settings' ] ??= $email;
		}
		foreach ( self::shipping_instances() as $key ) {
			$options[ $key ] ??= array( 'title' => true );
		}
		$gateways = array_keys( (array) get_option( 'woocommerce_gateway_order', array() ) );
		foreach ( $gateways ? $gateways : array( 'bacs', 'cheque', 'cod' ) as $gateway ) {
			$options[ 'woocommerce_' . sanitize_key( (string) $gateway ) . '_settings' ] ??= array_fill_keys( array( 'title', 'description', 'instructions' ), true );
		}
		return $options;
	}

	/** @return string[] */
	private static function shipping_instances(): array {
		$found = wp_cache_get( 'shipping_options', 'tarkva_ait' );
		if ( ! is_array( $found ) ) {
			global $wpdb;
			$found = array();
			foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT method_id, instance_id FROM %i', $wpdb->prefix . 'woocommerce_shipping_zone_methods' ) ) as $row ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- WooCommerce's own table, read once and cached
				$found[] = 'woocommerce_' . sanitize_key( (string) $row->method_id ) . '_' . (int) $row->instance_id . '_settings';
			}
			wp_cache_set( 'shipping_options', $found, 'tarkva_ait', HOUR_IN_SECONDS );
		}
		return $found;
	}

	public function init(): void {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}
		add_filter( 'tarkva_ait_translatable_post_types', array( $this, 'variation_type' ) );
		add_filter( 'tarkva_ait_post_fields', array( $this, 'variation_fields' ), 20, 2 );
		( new VariationTexts( $this->plugin ) )->register();
		add_filter( 'woocommerce_product_variation_title', array( $this, 'source_variation_title' ), 10, 4 );
		add_action( 'woocommerce_before_product_object_save', array( $this, 'before_product_save' ), 1, 0 );
		add_action( 'woocommerce_after_product_object_save', array( $this, 'after_product_save' ), 99, 0 );
		add_action( 'woocommerce_checkout_create_order_line_item', array( $this, 'source_item_name' ), 10, 1 );
		add_filter( 'woocommerce_product_variation_get_name', array( $this, 'variation_name' ), 20, 2 );
		add_filter( 'woocommerce_cart_shipping_packages', array( $this, 'shipping_packages' ), 10, 1 );
		add_filter( 'tarkva_ait_translatable_taxonomies', array( $this, 'attribute_taxonomies' ) );
		add_filter( 'register_taxonomy_args', array( $this, 'brand_base' ), 10, 2 );
		add_filter( 'tarkva_ait_registered_options', array( $this, 'text_options' ) );

		add_action( 'woocommerce_checkout_order_processed', array( $this, 'source_payment_title' ), 1, 3 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'source_payment_title' ), 1, 1 );
		add_filter( 'woocommerce_order_get_payment_method_title', array( $this, 'payment_title' ), 10, 2 );
		add_action( 'woocommerce_checkout_create_order', array( $this, 'remember_order_language' ), 10, 1 );
		add_action( 'woocommerce_store_api_checkout_update_order_meta', array( $this, 'remember_order_language' ), 10, 1 );
		add_action( 'woocommerce_created_customer', array( $this, 'remember_customer_language' ), 10, 1 );

		add_filter( 'woocommerce_email_setup_locale', '__return_false' );
		add_filter( 'woocommerce_email_restore_locale', '__return_false' );
		add_filter( 'woocommerce_email_classes', array( $this, 'hook_emails' ), 999 );
		add_action( 'woocommerce_email_sent', array( $this, 'after_email' ), 10, 3 );
		add_action( 'shutdown', array( $this, 'restore_unsent' ), 0 );

		add_filter( 'woocommerce_ajax_get_endpoint', array( $this, 'ajax_endpoint' ), 10, 1 );

		add_filter( 'woocommerce_cart_fragment_name', array( $this, 'scope_key' ) );
		add_filter( 'woocommerce_cart_hash_key', array( $this, 'scope_key' ) );
		add_filter( 'woocommerce_cached_widget_id', array( $this, 'scope_key' ) );

		add_filter( 'woocommerce_attribute_label', array( $this, 'attribute_label' ), 10, 3 );
		add_filter( 'woocommerce_order_item_name', array( $this, 'order_item_name' ), 10, 2 );
		add_filter( 'woocommerce_get_product_terms', array( $this, 'product_terms' ), 1, 4 );

		add_action( 'woocommerce_attribute_added', array( $this, 'sync_attribute' ), 10, 1 );
		add_action( 'woocommerce_attribute_updated', array( $this, 'sync_attribute' ), 10, 1 );
		add_action( 'tarkva_ait_sync_finished', array( $this, 'sync_all_attributes' ) );

		add_filter( 'woocommerce_rate_label', array( $this, 'rate_label' ), 10, 2 );
		add_filter( 'woocommerce_order_get_tax_totals', array( $this, 'order_tax_totals' ), 10, 1 );
		add_action( 'woocommerce_tax_rate_added', array( $this, 'sync_tax_rate' ), 10, 1 );
		add_action( 'woocommerce_tax_rate_updated', array( $this, 'sync_tax_rate' ), 10, 1 );
		add_action( 'woocommerce_tax_rate_deleted', array( $this, 'unlink_tax_rate' ), 10, 1 );
		add_action( 'tarkva_ait_sync_finished', array( $this, 'sync_all_tax_rates' ) );
	}

	public function rate_label( mixed $label, mixed $key = 0 ): mixed {
		$id = is_object( $key ) ? (int) ( $key->tax_rate_id ?? 0 ) : (int) $key;
		return is_string( $label ) ? $this->tax_label( $id, $label ) : $label;
	}

	public function order_tax_totals( mixed $totals ): mixed {
		if ( ! is_array( $totals ) ) {
			return $totals;
		}
		foreach ( $totals as $code => $total ) {
			if ( is_object( $total ) && isset( $total->rate_id, $total->label ) && is_string( $total->label ) ) {
				$copy        = clone $total;
				$copy->label = $this->tax_label( (int) $total->rate_id, $total->label );
				$totals[ $code ] = $copy;
			}
		}
		return $totals;
	}

	private function tax_label( int $id, string $label ): string {
		$lang = $this->plugin->context()->current();
		if ( ! $id || ! $lang || $lang->is_source() ) {
			return $label;
		}
		$names = self::tax_rate_names();
		if ( ! isset( $names[ $id ] ) || trim( $names[ $id ] ) !== trim( $label ) ) {
			return $label;
		}
		$this->tax_labels[ $lang->id ] ??= $this->load_tax_labels( $lang );
		$text = $this->tax_labels[ $lang->id ][ $id ] ?? null;
		return null !== $text && '' !== $text ? \TarkvaAit\Store\Kses::text( $text, $label ) : $label;
	}

	/** @return array<int, string> */
	private function load_tax_labels( Language $lang ): array {
		$field = $this->plugin->get( 'fields' )->find( self::OBJ_TAX_RATE, 'name' );
		if ( ! $field ) {
			return array();
		}
		$out = array();
		foreach ( $this->plugin->get( 'text_store' )->load_all( self::OBJ_TAX_RATE, $lang->id ) as $id => $by_field ) {
			if ( isset( $by_field[ (int) $field->id ] ) ) {
				$out[ (int) $id ] = (string) $by_field[ (int) $field->id ];
			}
		}
		return $out;
	}

	/** @return array<int, string> */
	private static function tax_rate_names(): array {
		$found = wp_cache_get( 'tax_rate_names', 'tarkva_ait' );
		if ( ! is_array( $found ) ) {
			global $wpdb;
			$found = array();
			foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT tax_rate_id, tax_rate_name FROM %i', $wpdb->prefix . 'woocommerce_tax_rates' ) ) as $row ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- WooCommerce's own table, read once and cached
				$found[ (int) $row->tax_rate_id ] = (string) $row->tax_rate_name;
			}
			wp_cache_set( 'tax_rate_names', $found, 'tarkva_ait', HOUR_IN_SECONDS );
		}
		return $found;
	}

	public function sync_tax_rate( mixed $id ): void {
		wp_cache_delete( 'tax_rate_names', 'tarkva_ait' );
		$name = self::tax_rate_names()[ (int) $id ] ?? '';
		$src  = $this->plugin->registry()->source();
		$fid  = $this->plugin->get( 'fields' )->id( self::OBJ_TAX_RATE, 'name', Text::FORMAT_PLAIN, 'compat:woocommerce' );
		$store = $this->plugin->get( 'text_store' );
		if ( ! $src || '' === trim( $name ) || ! Text::is_translatable( $name ) ) {
			$store->unlink( self::OBJ_TAX_RATE, (int) $id, $fid );
			return;
		}
		$sid = $store->source_id( $name, Text::FORMAT_PLAIN, $src->id );
		$store->link( self::OBJ_TAX_RATE, (int) $id, $fid, $sid );
		foreach ( $this->plugin->registry()->targets() as $lang ) {
			if ( ! $store->translation( $sid, $lang->id ) ) {
				$this->plugin->get( 'queue' )->enqueue( $sid, $lang->id, QueueStore::KIND_TEXT, QueueStore::PRIO_TITLE, array( 'type' => 'ui', 'field' => 'tax_rate_name', 'note' => 'Tax rate name shown next to the tax amount in cart totals, emails and invoices' ) );
			}
		}
		$this->tax_labels = array();
	}

	public function unlink_tax_rate( mixed $id ): void {
		wp_cache_delete( 'tax_rate_names', 'tarkva_ait' );
		$field = $this->plugin->get( 'fields' )->find( self::OBJ_TAX_RATE, 'name' );
		if ( $field ) {
			$this->plugin->get( 'text_store' )->unlink( self::OBJ_TAX_RATE, (int) $id, (int) $field->id );
		}
		$this->tax_labels = array();
	}

	public function sync_all_tax_rates(): void {
		wp_cache_delete( 'tax_rate_names', 'tarkva_ait' );
		foreach ( array_keys( self::tax_rate_names() ) as $id ) {
			$this->sync_tax_rate( $id );
		}
	}

	/** @param mixed $types */
	public function variation_type( mixed $types ): mixed {
		return is_array( $types ) ? array_values( array_unique( array_merge( $types, array( 'product_variation' ) ) ) ) : $types;
	}

	/**
	 * @param mixed $fields
	 * @param mixed $post_type
	 */
	public function variation_fields( mixed $fields, mixed $post_type = '' ): mixed {
		return 'product_variation' === $post_type ? array( 'meta:_variation_description' => Text::FORMAT_HTML ) : $fields;
	}

	/**
	 * @param mixed $title
	 * @param mixed $product
	 * @param mixed $base
	 * @param mixed $suffix
	 */
	public function source_variation_title( mixed $title, mixed $product = null, mixed $base = '', mixed $suffix = '' ): mixed {
		$context = $this->plugin->context();
		$source  = $this->plugin->registry()->source();
		if ( ! is_string( $title ) || '' === (string) $suffix || ! $source || ! $context->is_translating() || ! $product instanceof \WC_Product_Variation ) {
			return $title;
		}
		$original = (string) $context->with_data_language( $source, static fn() => wc_get_formatted_variation( $product, true, false ) );
		return \TarkvaAit\Store\Kses::text( substr( $title, 0, -strlen( (string) $suffix ) ) . $original, $title );
	}

	public function before_product_save(): void {
		$source = $this->plugin->registry()->source();
		if ( $source && ( $this->saving || $this->plugin->context()->is_translating() ) ) {
			++$this->saving;
			$this->plugin->context()->switch_to( $source );
		}
	}

	public function after_product_save(): void {
		if ( $this->saving ) {
			--$this->saving;
			$this->plugin->context()->restore();
		}
	}

	public function source_item_name( mixed $item ): void {
		if ( $item instanceof \WC_Order_Item_Product && $this->plugin->context()->is_translating() ) {
			$product = $item->get_product();
			if ( $product instanceof \WC_Product ) {
				$item->set_name( $product->get_name( 'edit' ) );
			}
		}
	}

	public function variation_name( mixed $name, mixed $product = null ): mixed {
		$lang = $this->plugin->context()->current();
		if ( $this->naming || ! is_string( $name ) || ! $lang || $lang->is_source() || ! $product instanceof \WC_Product_Variation ) {
			return $name;
		}
		$parent = $product->get_parent_id();
		$base   = (string) get_post_field( 'post_title', $parent );
		$title  = $this->plugin->get( 'preloader' )->get( TextStore::OBJ_POST, $parent, 'post_title', $lang->id );
		if ( null === $title || '' === $base || ! str_starts_with( $name, $base ) ) {
			return $name;
		}
		$title = \TarkvaAit\Store\Kses::text( (string) $title, $base );
		if ( strlen( $name ) === strlen( $base ) ) {
			return $title;
		}
		$separator    = (string) apply_filters( 'woocommerce_product_variation_title_attributes_separator', ' - ', $product ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's own filter
		$this->naming = true;
		$attributes   = wc_get_formatted_variation( $product, true, false );
		$this->naming = false;
		return $title . esc_html( $separator ) . esc_html( $attributes );
	}

	/** @param mixed $packages */
	public function shipping_packages( mixed $packages ): mixed {
		$lang = $this->plugin->context()->current();
		if ( is_array( $packages ) && $lang ) {
			foreach ( $packages as $i => $package ) {
				if ( is_array( $package ) ) {
					$packages[ $i ]['tarkva_ait_lang'] = $lang->id;
				}
			}
		}
		return $packages;
	}

	/** @param mixed $args */
	public function brand_base( mixed $args, mixed $taxonomy = '' ): mixed {
		$lang = $this->plugin->context()->current();
		if ( 'product_brand' !== $taxonomy || ! is_array( $args ) || ! is_array( $args['rewrite'] ?? null ) || ! $lang || $lang->is_source() ) {
			return $args;
		}
		foreach ( (array) get_option( 'rewrite_rules', array() ) as $rule => $query ) {
			if ( str_contains( (string) $query, 'product_brand=$matches[1]' ) && preg_match( '#^([^/(?]+)/#', (string) $rule, $m ) ) {
				$args['rewrite']['slug'] = rawurldecode( $m[1] );
				break;
			}
		}
		return $args;
	}

	public function attribute_taxonomies( mixed $taxonomies ): mixed {
		return is_array( $taxonomies ) && function_exists( 'wc_get_attribute_taxonomy_names' ) ? array_values( array_unique( array_merge( $taxonomies, wc_get_attribute_taxonomy_names() ) ) ) : $taxonomies;
	}

	public function remember_order_language( mixed $order ): void {
		$lang = $this->plugin->context()->current();
		if ( $order instanceof \WC_Order && $lang ) {
			$order->update_meta_data( self::ORDER_META, $lang->locale );
		}
	}

	/** @param mixed ...$rest */
	public function source_payment_title( mixed $order, mixed ...$rest ): void {
		$order = $rest[1] ?? $order;
		$order = $order instanceof \WC_Order ? $order : wc_get_order( (int) $order );
		if ( ! $order instanceof \WC_Order || ! $this->plugin->context()->is_translating() ) {
			return;
		}
		$title = $this->gateway_source_title( (string) $order->get_payment_method() );
		if ( null !== $title && $title !== $order->get_payment_method_title( 'edit' ) ) {
			$order->set_payment_method_title( $title );
			$order->save();
		}
	}

	public function payment_title( mixed $title, mixed $order = null ): mixed {
		$lang = $this->plugin->context()->current();
		if ( ! is_string( $title ) || ! $lang || $lang->is_source() || ! $order instanceof \WC_Order ) {
			return $title;
		}
		$id      = (string) $order->get_payment_method();
		$gateway = WC()->payment_gateways()->payment_gateways()[ $id ] ?? null;
		if ( ! $gateway instanceof \WC_Payment_Gateway || $title !== $this->gateway_source_title( $id ) ) {
			return $title;
		}
		return \TarkvaAit\Store\Kses::text( (string) $gateway->get_option( 'title', $title ), $title );
	}

	private function gateway_source_title( string $id ): ?string {
		$source = $this->plugin->registry()->source();
		if ( '' === $id || ! $source ) {
			return null;
		}
		$this->plugin->context()->switch_to( $source );
		try {
			$settings = get_option( 'woocommerce_' . sanitize_key( $id ) . '_settings' );
		} finally {
			$this->plugin->context()->restore();
		}
		$title = is_array( $settings ) ? trim( (string) ( $settings['title'] ?? '' ) ) : '';
		return '' === $title ? null : $title;
	}

	public function remember_customer_language( mixed $user_id ): void {
		$lang = $this->plugin->context()->current();
		if ( $lang ) {
			update_user_meta( (int) $user_id, self::USER_META, $lang->locale );
		}
	}

	/** @param mixed $emails */
	public function hook_emails( mixed $emails ): mixed {
		if ( is_array( $emails ) ) {
			foreach ( $emails as $email ) {
				if ( $email instanceof \WC_Email ) {
					add_filter( 'woocommerce_email_recipient_' . $email->id, array( $this, 'before_email' ), 1, 3 );
				}
				if ( $email instanceof \WC_Email && 'customer_refunded_order' === $email->id ) {
					add_filter( 'woocommerce_email_recipient_customer_partially_refunded_order', array( $this, 'before_email' ), 1, 3 );
				}
			}
		}
		return $emails;
	}

	/** @param mixed ...$rest */
	public function before_email( mixed $recipient, mixed $object = null, mixed $email = null, mixed ...$rest ): mixed {
		if ( ! $email instanceof \WC_Email || isset( $this->switched[ spl_object_id( $email ) ] ) ) {
			return $recipient;
		}
		$this->restore_unsent();
		$lang = $email->is_customer_email() && '0' !== (string) get_option( self::OPTION_EMAILS, '1' ) ? ( $this->language_for( $object ) ?? $this->plugin->registry()->source() ) : $this->plugin->registry()->source();
		if ( $lang ) {
			$this->plugin->context()->switch_to( $lang );
			$this->switched[ spl_object_id( $email ) ] = true;
			$id        = $email->id;
			$email->id = 'customer_partially_refunded_order' === $id ? 'customer_refunded_order' : $id;
			$email->form_fields = array();
			$email->init_form_fields();
			$email->init_settings();
			$email->id = $id;
			$email->placeholders['{site_title}'] = $email->get_blogname();
			$this->reload_gateways();
		}
		return $recipient;
	}

	/** @param mixed ...$rest */
	public function after_email( mixed $sent = null, mixed $id = '', mixed $email = null, mixed ...$rest ): void {
		if ( $email instanceof \WC_Email && isset( $this->switched[ spl_object_id( $email ) ] ) ) {
			unset( $this->switched[ spl_object_id( $email ) ] );
			$this->plugin->context()->restore();
			$this->reload_gateways();
		}
	}

	public function restore_unsent(): void {
		foreach ( array_keys( $this->switched ) as $id ) {
			unset( $this->switched[ $id ] );
			$this->plugin->context()->restore();
			$this->reload_gateways();
		}
	}

	private function reload_gateways(): void {
		foreach ( WC()->payment_gateways()->payment_gateways() as $gateway ) {
			if ( property_exists( $gateway, 'instructions' ) ) {
				$gateway->init_settings();
				$gateway->instructions = $gateway->get_option( 'instructions' );
			}
		}
	}

	private function language_for( mixed $object ): ?Language {
		$reg    = $this->plugin->registry();
		$locale = '';
		if ( $object instanceof \WC_Order ) {
			$locale = (string) $object->get_meta( self::ORDER_META );
			if ( '' === $locale && $object->get_customer_id() ) {
				$locale = (string) get_user_meta( $object->get_customer_id(), self::USER_META, true );
			}
		} elseif ( $object instanceof \WP_User ) {
			$locale = (string) get_user_meta( $object->ID, self::USER_META, true );
		}
		return '' !== $locale ? $reg->by_locale( $locale ) : $this->plugin->context()->current();
	}

	public function ajax_endpoint( mixed $url ): mixed {
		$lang = $this->plugin->context()->current();
		if ( ! is_string( $url ) || ! $lang || $lang->is_source() || null === $lang->url_slug ) {
			return $url;
		}
		return esc_url_raw( $url . ( str_contains( $url, '?' ) ? '&' : '?' ) . \TarkvaAit\Routing\RequestLanguage::PARAM . '=' . rawurlencode( $lang->url_slug ) );
	}

	public function scope_key( mixed $key ): mixed {
		$lang = $this->plugin->context()->current();
		return is_string( $key ) && $lang && ! $lang->is_source() ? $key . '_' . $lang->url_slug : $key;
	}

	/** @param mixed ...$rest */
	public function attribute_label( mixed $label, mixed $name = '', mixed ...$rest ): mixed {
		$lang = $this->plugin->context()->current();
		if ( ! is_string( $label ) || ! $lang || $lang->is_source() || ! is_string( $name ) ) {
			return $label;
		}
		$id = function_exists( 'wc_attribute_taxonomy_id_by_name' ) ? (int) wc_attribute_taxonomy_id_by_name( $name ) : 0;
		if ( ! $id ) {
			return $label;
		}
		if ( null === $this->labels ) {
			$ids          = array_map( static fn( $a ) => (int) $a->attribute_id, wc_get_attribute_taxonomies() );
			$fields       = $this->plugin->get( 'fields' );
			$fields->id( self::OBJ_ATTRIBUTE, 'label' );
			$rows         = $this->plugin->get( 'text_store' )->load_objects( self::OBJ_ATTRIBUTE, $ids, $lang->id );
			$fid          = (int) $fields->find( self::OBJ_ATTRIBUTE, 'label' )->id;
			$this->labels = array();
			foreach ( $rows as $aid => $by_field ) {
				if ( isset( $by_field[ $fid ] ) ) {
					$this->labels[ (int) $aid ] = $by_field[ $fid ];
				}
			}
		}
		return isset( $this->labels[ $id ] ) ? \TarkvaAit\Store\Kses::text( (string) $this->labels[ $id ], $label ) : $label;
	}

	/** @param mixed $args */
	public function product_terms( mixed $terms, mixed $product_id = 0, mixed $taxonomy = '', mixed $args = array() ): mixed {
		if ( ! is_array( $terms ) || ! $terms || ! is_string( $taxonomy ) || ! \TarkvaAit\Store\Cache::enabled() && $this->plugin->context()->current()?->is_source() ) {
			return $terms;
		}
		$args   = is_array( $args ) ? $args : array();
		$fields = (string) ( $args['fields'] ?? 'all' );
		if ( ! in_array( $fields, array( 'all', 'names' ), true ) ) {
			return $terms;
		}
		$ids = wp_get_post_terms( (int) $product_id, $taxonomy, array_merge( $args, array( 'fields' => 'ids' ) ) );
		if ( ! is_array( $ids ) || count( $ids ) !== count( $terms ) ) {
			return $terms;
		}
		$lang = $this->plugin->context()->current();
		$pre  = $this->plugin->get( 'preloader' );
		$out  = array();
		foreach ( array_values( $ids ) as $i => $id ) {
			$raw = \WP_Term::get_instance( (int) $id, $taxonomy );
			if ( ! $raw instanceof \WP_Term ) {
				return $terms;
			}
			$name = ( $lang && ! $lang->is_source() ) ? \TarkvaAit\Store\Kses::text( $pre->get( TextStore::OBJ_TERM, (int) $id, 'name', $lang->id ) ?? $raw->name, (string) $raw->name ) : \TarkvaAit\Store\Kses::text( (string) $raw->name );
			if ( 'names' === $fields ) {
				$out[] = $name;
			} else {
				$copy       = clone $raw;
				$copy->name = $name;
				$out[]      = $copy;
			}
			unset( $i );
		}
		return $out;
	}

	public function order_item_name( mixed $name, mixed $item = null ): mixed {
		$lang = $this->plugin->context()->current();
		if ( ! is_string( $name ) || ! $lang || $lang->is_source() || ! $item instanceof \WC_Order_Item_Product ) {
			return $name;
		}
		$product_id = $item->get_variation_id() ?: $item->get_product_id();
		$product    = $product_id ? wc_get_product( $product_id ) : null;
		if ( ! $product instanceof \WC_Product || wp_strip_all_tags( $name ) !== $product->get_name( 'edit' ) ) {
			return $name;
		}
		return \TarkvaAit\Store\Kses::html( str_replace( $product->get_name( 'edit' ), $product->get_name(), $name ), $name );
	}

	public function sync_attribute( mixed $id ): void {
		$attr = function_exists( 'wc_get_attribute' ) ? wc_get_attribute( (int) $id ) : null;
		$src  = $this->plugin->registry()->source();
		if ( ! $attr || ! $src || ! Text::is_translatable( (string) $attr->name ) ) {
			return;
		}
		$store = $this->plugin->get( 'text_store' );
		$fid   = $this->plugin->get( 'fields' )->id( self::OBJ_ATTRIBUTE, 'label', Text::FORMAT_PLAIN, 'compat:woocommerce' );
		$sid   = $store->source_id( (string) $attr->name, Text::FORMAT_PLAIN, $src->id );
		$store->link( self::OBJ_ATTRIBUTE, (int) $id, $fid, $sid );
		foreach ( $this->plugin->registry()->targets() as $lang ) {
			if ( ! $store->translation( $sid, $lang->id ) ) {
				$this->plugin->get( 'queue' )->enqueue( $sid, $lang->id, QueueStore::KIND_TEXT, QueueStore::PRIO_TITLE, array( 'type' => 'term', 'field' => 'name', 'taxonomy' => 'product_attribute' ) );
			}
		}
	}

	public function sync_all_attributes(): void {
		foreach ( wc_get_attribute_taxonomies() as $a ) {
			$this->sync_attribute( (int) $a->attribute_id );
		}
	}
}
