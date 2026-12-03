<?php

namespace TarkvaAit\Routing;

defined( 'ABSPATH' ) || exit;

final class UrlRules {

	/**
	 * @param string $url
	 * @param string $home
	 */
	public static function is_internal( string $url, string $home ): bool {
		$url = trim( $url );
		if ( '' === $url || '#' === $url[0] || '?' === $url[0] || false !== stripos( $url, 'elementor-action' ) ) {
			return false;
		}
		$home_parts = wp_parse_url( $home );
		if ( ! is_array( $home_parts ) || empty( $home_parts['host'] ) ) {
			return false;
		}
		$home_path = rtrim( (string) ( $home_parts['path'] ?? '' ), '/' );

		if ( str_starts_with( $url, '//' ) ) {
			$url = 'http:' . $url;
		} elseif ( '/' === $url[0] ) {
			$path = (string) wp_parse_url( $url, PHP_URL_PATH );
			return '' === $home_path || $path === $home_path || str_starts_with( $path, $home_path . '/' );
		}

		if ( ! preg_match( '#^https?://#i', $url ) ) {
			return false;
		}
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return false;
		}
		if ( strtolower( $parts['host'] ) !== strtolower( $home_parts['host'] ) ) {
			return false;
		}
		if ( isset( $home_parts['port'] ) && (int) ( $parts['port'] ?? 0 ) !== (int) $home_parts['port'] ) {
			return false;
		}
		$path = (string) ( $parts['path'] ?? '' );
		return '' === $home_path || $path === $home_path || str_starts_with( $path, $home_path . '/' );
	}

	/** @param callable(string):?string $map */
	public static function rewrite_hrefs( string $html, callable $map ): string {
		if ( false === stripos( $html, 'href' ) ) {
			return $html;
		}
		$out = preg_replace_callback(
			'/<a\s(?:[^>]*\s)?hreflang\s*=[^>]*>(*SKIP)(*FAIL)|((?<![\w-])href\s*=\s*)(["\'])(.*?)\2/is',
			static function ( array $m ) use ( $map ): string {
				$url = html_entity_decode( $m[3], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
				$new = $map( $url );
				if ( null === $new || $new === $url ) {
					return $m[0];
				}
				return $m[1] . $m[2] . esc_url( $new ) . $m[2];
			},
			$html
		);
		return null === $out ? $html : $out;
	}

	/** @return array{0: string, 1: string, 2: string} */
	public static function split( string $url ): array {
		$fragment = '';
		$query    = '';
		$hash     = strpos( $url, '#' );
		if ( false !== $hash ) {
			$fragment = substr( $url, $hash );
			$url      = substr( $url, 0, $hash );
		}
		$q = strpos( $url, '?' );
		if ( false !== $q ) {
			$query = substr( $url, $q );
			$url   = substr( $url, 0, $q );
		}
		return array( $url, $query, $fragment );
	}
}
