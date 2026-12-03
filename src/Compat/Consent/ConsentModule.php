<?php

namespace TarkvaAit\Compat\Consent;

use TarkvaAit\Core\Module;
use TarkvaAit\Language\Language;
use TarkvaAit\Plugin;

defined( 'ABSPATH' ) || exit;

final class ConsentModule implements Module {

	private const HANDLE = 'cookie-consent-client-script';

	private Plugin $plugin;

	public function register( Plugin $plugin ): void {
		$this->plugin = $plugin;
		if ( $plugin->registry()->is_configured() ) {
			add_action( 'wp_enqueue_scripts', array( $this, 'page_language' ), 100, 0 );
		}
	}

	public function page_language(): void {
		if ( ! wp_script_is( self::HANDLE, 'enqueued' ) ) {
			return;
		}
		$settings = get_option( 'pressidium_cookie_consent_settings' );
		if ( ! is_array( $settings ) || 'document' !== ( $settings['auto_language'] ?? '' ) ) {
			return;
		}
		$lang = $this->plugin->context()->current() ?? $this->plugin->registry()->source();
		$key  = $lang ? self::language_key( array_map( 'strval', array_keys( (array) ( $settings['languages'] ?? array() ) ) ), $lang ) : null;
		if ( null !== $key ) {
			wp_add_inline_script( self::HANDLE, 'if ( window.pressidiumCCClientDetails && ! ( document.documentElement.lang in pressidiumCCClientDetails.settings.languages ) ) { pressidiumCCClientDetails.settings.auto_language = ""; pressidiumCCClientDetails.settings.current_lang = ' . wp_json_encode( $key ) . '; }', 'before' );
		}
	}

	/** @param string[] $keys */
	public static function language_key( array $keys, Language $lang ): ?string {
		$wanted = array_map( 'strtolower', array_merge( $lang->hreflang_codes(), array( str_replace( '_', '-', $lang->locale ) ) ) );
		foreach ( $keys as $key ) {
			if ( in_array( strtolower( $key ), $wanted, true ) ) {
				return $key;
			}
		}
		$bases = array_map( static fn( string $code ): string => (string) strtok( $code, '-' ), $wanted );
		foreach ( $keys as $key ) {
			if ( in_array( strtolower( (string) strtok( $key, '-' ) ), $bases, true ) ) {
				return $key;
			}
		}
		return null;
	}
}
