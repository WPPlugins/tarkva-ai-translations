<?php

namespace TarkvaAit\Tools;

defined( 'ABSPATH' ) || exit;

final class PageSignals {

	/** @return array<string, string> */
	public static function alternates( string $html, string $base = '' ): array {
		$out = array();
		foreach ( self::link_tags( self::head( $html ) ) as $a ) {
			if ( isset( $a['hreflang'], $a['href'] ) && in_array( 'alternate', preg_split( '/\s+/', strtolower( $a['rel'] ?? '' ) ) ?: array(), true ) ) {
				$out[ strtolower( $a['hreflang'] ) ] = self::absolute( $a['href'], $base );
			}
		}
		return $out;
	}

	public static function canonical( string $html, string $base = '' ): ?string {
		foreach ( self::link_tags( self::head( $html ) ) as $a ) {
			if ( isset( $a['href'] ) && in_array( 'canonical', preg_split( '/\s+/', strtolower( $a['rel'] ?? '' ) ) ?: array(), true ) ) {
				return self::absolute( $a['href'], $base );
			}
		}
		return null;
	}

	public static function html_lang( string $html ): ?string {
		if ( preg_match( '~<html\b[^>]*?\blang\s*=\s*(["\']?)([A-Za-z0-9_-]+)\1~i', $html, $m ) ) {
			return $m[2];
		}
		return null;
	}

	/** @return array{type: string, locs: string[], alternates: string[]} */
	public static function sitemap( string $xml ): array {
		$type = preg_match( '~<(?:[a-z0-9]+:)?sitemapindex\b~i', $xml ) ? 'index' : ( preg_match( '~<(?:[a-z0-9]+:)?urlset\b~i', $xml ) ? 'urlset' : 'unknown' );
		$locs = array();
		if ( preg_match_all( '~<(?:[a-z0-9]+:)?loc\b[^>]*>\s*(.*?)\s*</(?:[a-z0-9]+:)?loc>~is', $xml, $m ) ) {
			foreach ( $m[1] as $raw ) {
				$url = self::xml_text( $raw );
				if ( '' !== $url ) {
					$locs[] = $url;
				}
			}
		}
		$alts = array();
		if ( preg_match_all( '~<(?:xhtml:)?link\b([^>]*)/?>~i', $xml, $m ) ) {
			foreach ( $m[1] as $attrs ) {
				$a = self::attributes( $attrs );
				if ( isset( $a['href'] ) && 'alternate' === strtolower( $a['rel'] ?? '' ) ) {
					$alts[] = self::xml_text( $a['href'] );
				}
			}
		}
		return array(
			'type'       => $type,
			'locs'       => array_values( array_unique( $locs ) ),
			'alternates' => array_values( array_unique( $alts ) ),
		);
	}

	public static function absolute( string $url, string $base ): string {
		$url = trim( html_entity_decode( $url, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		if ( '' === $base || preg_match( '~^[a-z][a-z0-9+.-]*://~i', $url ) ) {
			return $url;
		}
		$b      = (array) wp_parse_url( $base );
		$scheme = (string) ( $b['scheme'] ?? 'http' );
		$auth   = $scheme . '://' . (string) ( $b['host'] ?? '' ) . ( isset( $b['port'] ) ? ':' . $b['port'] : '' );
		if ( str_starts_with( $url, '//' ) ) {
			return $scheme . ':' . $url;
		}
		if ( str_starts_with( $url, '/' ) ) {
			return $auth . $url;
		}
		$dir = (string) preg_replace( '~/[^/]*$~', '/', (string) ( $b['path'] ?? '/' ) );
		return $auth . ( '' === $dir ? '/' : $dir ) . $url;
	}

	private static function head( string $html ): string {
		$end = stripos( $html, '</head>' );
		return false === $end ? $html : substr( $html, 0, $end );
	}

	/** @return array<int, array<string, string>> */
	private static function link_tags( string $html ): array {
		$out = array();
		if ( preg_match_all( '~<link\b([^>]*)>~i', $html, $m ) ) {
			foreach ( $m[1] as $attrs ) {
				$out[] = self::attributes( $attrs );
			}
		}
		return $out;
	}

	/** @return array<string, string> */
	private static function attributes( string $attrs ): array {
		$out = array();
		if ( preg_match_all( '~([a-zA-Z:_-]+)\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+))~', $attrs, $m, PREG_SET_ORDER ) ) {
			foreach ( $m as $a ) {
				$name         = strtolower( $a[1] );
				$out[ $name ] = $a[2] ?? '';
				if ( '' === $out[ $name ] ) {
					$out[ $name ] = ( $a[3] ?? '' ) !== '' ? $a[3] : ( $a[4] ?? '' );
				}
			}
		}
		return $out;
	}

	private static function xml_text( string $raw ): string {
		$raw = trim( $raw );
		if ( preg_match( '~^<!\[CDATA\[(.*)\]\]>$~s', $raw, $m ) ) {
			return trim( $m[1] );
		}
		return trim( html_entity_decode( $raw, ENT_QUOTES | ENT_XML1, 'UTF-8' ) );
	}
}
