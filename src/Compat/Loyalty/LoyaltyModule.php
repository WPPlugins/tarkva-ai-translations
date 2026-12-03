<?php

namespace TarkvaAit\Compat\Loyalty;

use TarkvaAit\Routing\LinkTranslator;
use TarkvaAit\Core\Module;
use TarkvaAit\Import\JunkFilter;
use TarkvaAit\Plugin;
use TarkvaAit\Store\Text;
use TarkvaAit\Data\LocalizedScripts;
use TarkvaAit\Gettext\DynamicStrings;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- read-only selects from WP Loyalty's own tables (names from $wpdb->prefix, %i placeholders); the plugin offers no API that returns raw site-language texts.

final class LoyaltyModule implements Module {
	public const OBJECT_TYPE = \TarkvaAit\Store\TextStore::OBJ_LOYALTY;

	public const DOMAIN = 'wp-loyalty-rules';

	private const CAMPAIGN = 1000000;
	private const REWARD   = 2000000;
	private const LEVEL    = 3000000;

	private const SETTINGS_KEYS = array( 'wlr_point_label', 'wlr_point_singular_label', 'reward_plural_label', 'reward_singular_label', 'wlr_cart_earn_points_message', 'wlr_cart_redeem_points_message', 'wlr_checkout_earn_points_message', 'wlr_checkout_redeem_points_message', 'wlr_thank_you_message', 'wlr_earn_point_order_summary_text', 'redeem_button_text', 'apply_coupon_button_text' );

	private const TEMPLATE_KEYS = array( 'wlr_cart_earn_points_message', 'wlr_cart_redeem_points_message', 'wlr_checkout_earn_points_message', 'wlr_checkout_redeem_points_message', 'wlr_thank_you_message', 'wlr_earn_point_order_summary_text' );

	private const RULE_KEYS = array(
		'point_for_purchase' => array( 'variable_product_message', 'single_product_message' ),
		'product_review'     => array( 'review_message' ),
		'signup'             => array( 'signup_message' ),
		'facebook_share'     => array( 'share_message' ),
		'twitter_share'      => array( 'share_message' ),
		'whatsapp_share'     => array( 'share_message' ),
		'email_share'        => array( 'share_body', 'share_subject' ),
	);

	private const SAVE_ACTIONS = array( 'wlr_save_onboarding', 'wlr_save_campaign', 'wlr_delete_campaign', 'wlr_bulk_action_campaigns', 'wlr_duplicate_campaign', 'wlr_save_reward', 'wlr_delete_reward', 'wlr_bulk_action_rewards', 'wlr_duplicate_reward', 'wlr_save_level', 'wlr_delete_level', 'wlr_bulk_action_levels' );

	private const EMAIL_TEMPLATES = array( 'wlr_earn_point_email_template', 'wlr_earn_reward_email_template', 'wlr_expire_email_template', 'wlr_expire_point_email_template', 'wlr_new_level_email_template', 'wlr_birthday_email_template' );

	private const EMAILS = array( 'wlr_earn_point_email', 'wlr_earn_reward_email', 'wlr_expire_email', 'wlr_point_expire_email', 'wlr_new_level_email', 'wlr_birthday_email' );

	private const EMAIL_FIELDS = array( 'subject', 'heading', 'additional_content' );

	public const LAUNCHER_DOMAIN = 'wll-loyalty-launcher';

	private const LAUNCHER_TEXTS = array(
		'wll_launcher_content_settings' => array( 'content.guest.welcome.texts.title', 'content.guest.welcome.texts.description', 'content.guest.welcome.texts.have_account', 'content.guest.welcome.texts.sign_in', 'content.guest.welcome.button.text', 'content.guest.points.earn.title', 'content.guest.points.redeem.title', 'content.guest.referrals.title', 'content.guest.referrals.description', 'content.member.banner.texts.welcome', 'content.member.banner.texts.points', 'content.member.banner.texts.points_label', 'content.member.banner.texts.points_content', 'content.member.banner.texts.points_text', 'content.member.points.earn.title', 'content.member.points.redeem.title', 'content.member.referrals.title', 'content.member.referrals.description' ),
		'wll_launcher_icon_settings'    => array( 'launcher.appearance.text' ),
	);

	private const EMAIL_ACTIONS = array( 'wlr_notify_after_add_earn_point' => 4, 'wlr_notify_after_add_earn_reward' => 4, 'wlr_after_user_level_changed' => 2, 'wlr_notify_send_expire_email' => 1 );

	private const SCRIPT_PATHS = array(
		'wp-loyalty-rules-lite-main' => array(
			'wlr_localize_data' => array(
				'point_popup_message'   => LocalizedScripts::TEXT,
				'revoke_coupon_message' => LocalizedScripts::TEXT,
				'popup_ok'              => LocalizedScripts::TEXT,
				'popup_cancel'          => LocalizedScripts::TEXT,
			),
		),
	);

	private Plugin $plugin;

	private DynamicStrings $strings;

	private bool $resync = false;

	private ?LinkTranslator $links = null;

	/** @var array<int, array{0: bool, 1: string}> */
	private array $mail_stack = array();

	/** @var array<string, string>|null */
	private ?array $rules = null;

	public function register( Plugin $plugin ): void {
		$this->plugin = $plugin;
		if ( $plugin->registry()->is_configured() ) {
			add_action( 'plugins_loaded', array( $this, 'init' ), 20 );
		}
	}

	public function init(): void {
		if ( ! defined( 'WLR_PLUGIN_VERSION' ) ) {
			return;
		}
		$this->strings = new DynamicStrings( $this->plugin, self::DOMAIN, self::OBJECT_TYPE, 'compat:loyalty', array( self::LAUNCHER_DOMAIN ) );
		$this->strings->register();

		add_action( 'tarkva_ait_sync_finished', array( $this, 'sync' ) );
		foreach ( array_merge( array( 'wlr_settings' ), array_keys( self::LAUNCHER_TEXTS ) ) as $name ) {
			add_action( 'update_option_' . $name, array( $this, 'schedule_sync' ) );
			add_action( 'add_option_' . $name, array( $this, 'schedule_sync' ) );
		}
		foreach ( self::SAVE_ACTIONS as $action ) {
			add_action( 'wp_ajax_' . $action, array( $this, 'settings_saved' ), 1 );
		}

		$scripts = new LocalizedScripts( \Closure::fromCallable( array( $this, 'script_texts' ) ), \Closure::fromCallable( array( $this, 'script_url' ) ) );
		foreach ( self::SCRIPT_PATHS as $handle => $objects ) {
			foreach ( $objects as $object => $paths ) {
				$scripts->add( $handle, $object, $paths );
			}
		}
		if ( ! is_admin() || wp_doing_ajax() ) {
			$scripts->register();
		}

		add_filter( 'tarkva_ait_junk_rules', array( $this, 'junk_rules' ) );
		add_filter( 'tarkva_ait_html_record', array( $this, 'veto_html' ), 10, 2 );

		foreach ( self::EMAIL_TEMPLATES as $name ) {
			add_filter( 'option_' . $name, array( $this, 'email_template' ), 30, 1 );
			add_action( 'update_option_' . $name, array( $this, 'schedule_sync' ) );
			add_action( 'add_option_' . $name, array( $this, 'schedule_sync' ) );
		}
		foreach ( self::EMAILS as $id ) {
			add_filter( 'option_woocommerce_' . $id . '_settings', array( $this, 'email_settings' ), 30, 1 );
			add_action( 'update_option_woocommerce_' . $id . '_settings', array( $this, 'schedule_sync' ) );
			add_action( 'add_option_woocommerce_' . $id . '_settings', array( $this, 'schedule_sync' ) );
		}
		foreach ( self::EMAIL_ACTIONS as $action => $args ) {
			add_action( $action, array( $this, 'mail_start' ), 1, $args );
			add_action( $action, array( $this, 'mail_end' ), PHP_INT_MAX, 0 );
		}
	}

	public function email_template( mixed $value ): mixed {
		if ( ! is_string( $value ) || '' === trim( $value ) ) {
			return $value;
		}
		return $this->strings->translate( stripslashes( $value ) ) ?? $value;
	}

	public function email_settings( mixed $value ): mixed {
		if ( ! is_array( $value ) ) {
			return $value;
		}
		foreach ( self::EMAIL_FIELDS as $field ) {
			if ( isset( $value[ $field ] ) && is_string( $value[ $field ] ) && '' !== trim( $value[ $field ] ) ) {
				$value[ $field ] = $this->strings->translate( $value[ $field ] ) ?? $value[ $field ];
			}
		}
		return $value;
	}

	/** @param mixed ...$args */
	public function mail_start( mixed ...$args ): void {
		$lang     = $this->mail_language( $args );
		$current  = $this->plugin->context()->current();
		$switched = null !== $lang && ( ! $current || $current->id !== $lang->id );
		$this->mail_stack[] = array( $switched, get_locale() );
		if ( $switched ) {
			$this->plugin->context()->switch_to( $lang );
		}
	}

	public function mail_end(): void {
		$top = array_pop( $this->mail_stack );
		if ( ! $top || ! $top[0] ) {
			return;
		}
		$this->plugin->context()->restore();
		for ( $i = 0; $i < 3 && is_locale_switched() && get_locale() !== $top[1]; $i++ ) {
			restore_previous_locale();
		}
	}

	/** @param array<int, mixed> $args */
	private function mail_language( array $args ): ?\TarkvaAit\Language\Language {
		if ( '0' === (string) get_option( \TarkvaAit\Compat\WooCommerce\WooCommerceModule::OPTION_EMAILS, '1' ) ) {
			return null;
		}
		$email = '';
		$order = 0;
		if ( isset( $args[0] ) && is_string( $args[0] ) && is_email( $args[0] ) ) {
			$email = $args[0];
			$order = is_array( $args[3] ?? null ) ? absint( $args[3]['order_id'] ?? 0 ) : 0;
		} elseif ( isset( $args[1] ) && is_array( $args[1] ) ) {
			$email = (string) ( $args[1]['user_email'] ?? '' );
		} elseif ( isset( $args[0] ) && is_object( $args[0] ) ) {
			$email = (string) ( $args[0]->email ?? '' );
		}
		$locale = '';
		if ( $order && function_exists( 'wc_get_order' ) ) {
			$wc_order = wc_get_order( $order );
			if ( $wc_order instanceof \WC_Order ) {
				$locale = (string) $wc_order->get_meta( \TarkvaAit\Compat\WooCommerce\WooCommerceModule::ORDER_META );
			}
		}
		if ( '' === $locale && '' !== $email ) {
			$user   = get_user_by( 'email', $email );
			$locale = $user ? (string) get_user_meta( $user->ID, \TarkvaAit\Compat\WooCommerce\WooCommerceModule::USER_META, true ) : '';
		}
		return '' !== $locale ? $this->plugin->registry()->by_locale( $locale ) : null;
	}

	public function settings_saved(): void {
		if ( current_user_can( 'manage_woocommerce' ) ) {
			$this->schedule_sync();
		}
	}

	public function schedule_sync(): void {
		if ( ! $this->resync ) {
			$this->resync = true;
			add_action( 'shutdown', array( $this, 'sync' ) );
		}
	}

	public function sync(): void {
		try {
			$this->strings->sync( $this->collect(), 'wlr:' );
			$this->rules = null;
		} catch ( \Throwable ) {
		}
	}

	/** @return array<int, array<string, string>> */
	private function collect(): array {
		global $wpdb;
		$out      = array();
		$settings = get_option( 'wlr_settings', array() );
		if ( is_array( $settings ) ) {
			foreach ( self::SETTINGS_KEYS as $key ) {
				if ( isset( $settings[ $key ] ) && is_string( $settings[ $key ] ) && '' !== trim( $settings[ $key ] ) ) {
					$out[0][ 'settings/' . $key ] = $settings[ $key ];
				}
			}
		}
		foreach ( self::LAUNCHER_TEXTS as $option => $paths ) {
			$saved = get_option( $option, array() );
			foreach ( $paths as $path ) {
				$value = $saved;
				foreach ( explode( '.', $path ) as $part ) {
					$value = is_array( $value ) ? ( $value[ $part ] ?? null ) : ( is_object( $value ) ? ( $value->$part ?? null ) : null );
				}
				if ( is_string( $value ) && '' !== trim( $value ) ) {
					$out[0][ 'launcher/' . $path ] = $value;
				}
			}
		}
		foreach ( self::EMAIL_TEMPLATES as $name ) {
			$template = get_option( $name, '' );
			if ( is_string( $template ) && '' !== trim( $template ) ) {
				$out[0][ 'email/' . $name ] = stripslashes( $template );
			}
		}
		foreach ( self::EMAILS as $id ) {
			$settings = get_option( 'woocommerce_' . $id . '_settings', array() );
			foreach ( self::EMAIL_FIELDS as $field ) {
				if ( is_array( $settings ) && isset( $settings[ $field ] ) && is_string( $settings[ $field ] ) && '' !== trim( $settings[ $field ] ) ) {
					$out[0][ 'email/' . $id . '/' . $field ] = $settings[ $field ];
				}
			}
		}
		$tables = array(
			array( self::CAMPAIGN, 'wlr_earn_campaign', 'campaign', array( 'name', 'description' ) ),
			array( self::REWARD, 'wlr_rewards', 'reward', array( 'name', 'description', 'display_name' ) ),
			array( self::LEVEL, 'wlr_levels', 'level', array( 'name', 'description' ) ),
		);
		foreach ( $tables as [ $offset, $table, $group, $columns ] ) {
			$name = $wpdb->prefix . $table;
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $name ) ) ) !== $name ) {
				continue;
			}
			foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i', $name ), ARRAY_A ) as $row ) {
				$id = $offset + (int) ( $row['id'] ?? 0 );
				foreach ( $columns as $col ) {
					if ( isset( $row[ $col ] ) && is_string( $row[ $col ] ) && '' !== trim( $row[ $col ] ) ) {
						$out[ $id ][ $group . '/' . $col ] = $row[ $col ];
					}
				}
				$keys = self::RULE_KEYS[ (string) ( $row['action_type'] ?? '' ) ] ?? array();
				$rule = $keys && is_string( $row['point_rule'] ?? null ) ? json_decode( (string) $row['point_rule'], true ) : null;
				foreach ( $keys as $key ) {
					if ( is_array( $rule ) && isset( $rule[ $key ] ) && is_string( $rule[ $key ] ) && '' !== trim( $rule[ $key ] ) ) {
						$out[ $id ][ $group . '/' . $key ] = $rule[ $key ];
					}
				}
			}
		}
		return $out;
	}

	/**
	 * @param string[] $texts
	 * @return array<string, string>
	 */
	public function script_texts( array $texts ): array {
		$lang   = $this->plugin->context()->current();
		$source = $this->plugin->registry()->source();
		if ( ! $lang || $lang->is_source() || ! $source ) {
			return array();
		}
		$out  = array();
		$rest = array();
		foreach ( $texts as $t ) {
			$tr = $this->strings->translate( $t );
			if ( null !== $tr ) {
				$out[ $t ] = $tr;
			} else {
				$rest[] = $t;
			}
		}
		if ( $rest ) {
			$found = $this->plugin->get( 'text_store' )->translations_by_text( $rest, Text::FORMAT_PLAIN, $source->id, $lang->id );
			foreach ( $rest as $t ) {
				$norm = Text::normalize( $t, Text::FORMAT_PLAIN );
				if ( isset( $found[ $norm ] ) ) {
					$out[ $t ] = \TarkvaAit\Store\Kses::script( (string) $found[ $norm ], $t );
				}
			}
		}
		return $out;
	}

	public function script_url( string $url ): ?string {
		$lang = $this->plugin->context()->current();
		if ( ! $lang || $lang->is_source() ) {
			return null;
		}
		$this->links ??= new LinkTranslator( $this->plugin->registry(), $this->plugin->get( 'links' ) );
		$link = $this->links->translate( $url, $lang );
		return null === $link ? null : esc_url_raw( $link );
	}

	/** @param mixed $rules */
	public function junk_rules( mixed $rules ): mixed {
		return is_array( $rules ) ? array_merge( $rules, $this->rules() ) : $rules;
	}

	/** @param mixed ...$rest */
	public function veto_html( mixed $record, mixed $text = '', mixed ...$rest ): mixed {
		if ( ! $record || ! is_string( $text ) ) {
			return $record;
		}
		$reason = ( new JunkFilter( $this->rules() ) )->check_source( $text );
		return null !== $reason && str_starts_with( $reason, JunkFilter::REASON_EXTRA ) ? false : $record;
	}

	/** @return array<string, string> */
	private function rules(): array {
		if ( null !== $this->rules ) {
			return $this->rules;
		}
		$templates = array();
		foreach ( $this->collect() as $id => $values ) {
			foreach ( $values as $key => $text ) {
				$field = substr( (string) $key, (int) strrpos( (string) $key, '/' ) + 1 );
				if ( in_array( $field, self::TEMPLATE_KEYS, true ) || str_ends_with( $field, '_message' ) || 'share_body' === $field ) {
					$templates[ $id . '_' . $field ] = $text;
				}
			}
		}
		return $this->rules = array_merge(
			array( 'wlr_key' => '/^wlr[_-][a-z0-9_-]+$/i' ),
			TemplateRules::from_templates( $templates, 'wlr_message_' )
		);
	}
}
