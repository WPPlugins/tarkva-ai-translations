<?php

namespace TarkvaAit\Compat\ProductFeeds;

use TarkvaAit\Plugin;

defined( 'ABSPATH' ) || exit;

final class FeedTexts {

	private const HOOKS = array( 'woocommerce_product_get_description', 'woocommerce_product_get_short_description', 'woocommerce_product_variation_get_description' );

	private static int $open = 0;

	public static function building(): bool {
		return self::$open > 0;
	}

	public static function start(): void {
		if ( 0 === self::$open++ ) {
			foreach ( self::HOOKS as $hook ) {
				add_filter( $hook, array( self::class, 'fill' ), PHP_INT_MAX - 1 );
			}
		}
	}

	public static function stop(): void {
		if ( self::$open > 0 && 0 === --self::$open ) {
			foreach ( self::HOOKS as $hook ) {
				remove_filter( $hook, array( self::class, 'fill' ), PHP_INT_MAX - 1 );
			}
		}
	}

	public static function fill( mixed $text ): mixed {
		if ( ! is_string( $text ) || '' === trim( $text ) ) {
			return $text;
		}
		return Plugin::instance()->get( 'html_fallback' )->translate_raw( $text, 'feed' );
	}
}
