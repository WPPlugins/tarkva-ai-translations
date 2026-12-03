<?php

namespace TarkvaAit\Core;

defined( 'ABSPATH' ) || exit;

final class AddonGuard {

	public const PRO_API = 3;

	public static function register(): void {
		add_action( 'plugins_loaded', array( self::class, 'check' ), 1 );
	}

	public static function outdated(): bool {
		return defined( 'TARKVA_AIT_PRO_VERSION' ) && defined( 'TARKVA_AIT_PRO_DIR' ) && ( ! defined( 'TARKVA_AIT_PRO_API' ) || (int) TARKVA_AIT_PRO_API < self::PRO_API );
	}

	public static function check(): void {
		global $wp_filter;
		if ( ! self::outdated() || ! isset( $wp_filter['plugins_loaded'] ) || ! $wp_filter['plugins_loaded'] instanceof \WP_Hook ) {
			return;
		}
		$dir = wp_normalize_path( (string) TARKVA_AIT_PRO_DIR );
		foreach ( $wp_filter['plugins_loaded']->callbacks as $priority => $callbacks ) {
			if ( $priority <= 1 ) {
				continue;
			}
			foreach ( $callbacks as $callback ) {
				$function = $callback['function'] ?? null;
				if ( $function instanceof \Closure && str_starts_with( wp_normalize_path( (string) ( new \ReflectionFunction( $function ) )->getFileName() ), $dir ) ) {
					remove_action( 'plugins_loaded', $function, (int) $priority );
				}
			}
		}
		add_action( 'admin_notices', array( self::class, 'notice' ) );
	}

	public static function notice(): void {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		printf(
			'<div class="notice notice-error"><p>%s</p></div>',
			esc_html(
				sprintf(
					/* translators: %s: installed add-on version */
					__( 'Tarkva - AI Translations PRO %s is too old for this version of the translation plugin and is paused. Download the newest PRO from your tarkva.com account and upload it under Plugins → Add New Plugin → Upload Plugin.', 'tarkva-ai-translations' ),
					(string) TARKVA_AIT_PRO_VERSION
				)
			)
		);
	}
}
