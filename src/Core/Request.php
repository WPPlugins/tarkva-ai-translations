<?php

namespace TarkvaAit\Core;

defined( 'ABSPATH' ) || exit;

final class Request {

	public static function uri(): string {
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		return '' === $uri ? '/' : $uri;
	}

	public static function method( string $fallback = '' ): string {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';
		return '' === $method ? $fallback : $method;
	}

	/**
	 * @param string[] $names
	 * @return array<string, string>
	 */
	public static function query( array $names ): array {
		$out = array();
		foreach ( $names as $name ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			if ( isset( $_GET[ $name ] ) && is_string( $_GET[ $name ] ) ) {
				// phpcs:ignore WordPress.Security.NonceVerification.Recommended
				$out[ $name ] = sanitize_text_field( wp_unslash( $_GET[ $name ] ) );
			}
		}
		return $out;
	}

	/** @return string[] */
	public static function query_names(): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		return array_map( 'sanitize_text_field', array_map( 'strval', array_keys( $_GET ) ) );
	}

	public static function user_agent(): string {
		return isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
	}
}
