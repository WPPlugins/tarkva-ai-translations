<?php

namespace TarkvaAit\Core;

defined( 'ABSPATH' ) || exit;

final class Locations {

	public static function plugins_dir(): string {
		return trailingslashit( WP_PLUGIN_DIR );
	}

	public static function mu_plugins_dir(): string {
		return trailingslashit( WPMU_PLUGIN_DIR );
	}

	public static function mu_plugins_url(): string {
		return plugins_url( '', self::mu_plugins_dir() . 'index.php' );
	}

	/** @return list<array{0: string, 1: string}> */
	public static function code_roots(): array {
		$uploads = wp_upload_dir( null, false );
		$roots   = array( array( plugins_url(), self::plugins_dir() ), array( self::mu_plugins_url(), self::mu_plugins_dir() ) );
		$roots[] = array( get_theme_root_uri(), get_theme_root() );
		$roots[] = array( (string) $uploads['baseurl'], (string) $uploads['basedir'] );
		return array_values( array_filter( $roots, static fn( array $r ): bool => '' !== $r[0] && '' !== $r[1] ) );
	}

	public static function is_file_url( string $url ): bool {
		$url = (string) preg_replace( '#^https?:#i', '', $url );
		foreach ( array_merge( array_column( self::code_roots(), 0 ), array( includes_url(), content_url( '/' ) ) ) as $base ) {
			$base = trailingslashit( (string) preg_replace( '#^https?:#i', '', (string) $base ) );
			if ( '/' !== $base && str_starts_with( $url, $base ) ) {
				return true;
			}
		}
		return false;
	}
}
