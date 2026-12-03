<?php

namespace TarkvaAit\Store;

use TarkvaAit\Html\Selector;

defined( 'ABSPATH' ) || exit;

final class Exclusions {

	public const POST_TYPES = 'tarkva_ait_kept_post_types';
	public const TAXONOMIES = 'tarkva_ait_kept_taxonomies';
	public const TEXTS      = 'tarkva_ait_kept_texts';
	public const ELEMENTS   = 'tarkva_ait_kept_elements';
	public const PATHS      = 'tarkva_ait_kept_paths';

	public const ELEMENTS_AUTO = 'tarkva_ait_kept_elements_auto';

	public const ONLY_PATHS = 'tarkva_ait_only_paths';

	private const ONE_NAME = '/^([.#])([\w-]+)$/u';

	/** @var array{0: string[], 1: string[]}|null */
	private static ?array $addresses = null;

	/** @return string[] */
	public static function list( string $option ): array {
		return array_values( array_filter( array_map( static fn( $v ) => trim( (string) $v ), (array) get_option( $option, array() ) ), static fn( string $v ): bool => '' !== $v ) );
	}

	/**
	 * @param string[] $values
	 * @return string[]
	 */
	public static function add( string $option, array $values, bool $dry_run ): array {
		$current = self::list( $option );
		$new     = array_values( array_diff( array_unique( array_filter( array_map( 'trim', $values ), static fn( string $v ): bool => '' !== $v ) ), $current ) );
		if ( $new && ! $dry_run ) {
			update_option( $option, array_merge( $current, $new ) );
			self::$addresses = null;
		}
		return $new;
	}

	/**
	 * @param string[] $selectors
	 * @return array{usable: string[], other: string[]}
	 */
	public static function sort_selectors( array $selectors ): array {
		$out = array( 'usable' => array(), 'other' => array() );
		foreach ( $selectors as $selector ) {
			foreach ( Selector::split( (string) $selector ) as $part ) {
				$out[ null === Selector::parse( $part ) ? 'other' : 'usable' ][] = $part;
			}
		}
		return $out;
	}

	/**
	 * @param string[] $elements
	 * @return array{classes: string[], ids: string[]}
	 */
	public static function names( array $elements ): array {
		$out = array( 'classes' => array(), 'ids' => array() );
		foreach ( self::sort_selectors( $elements )['usable'] as $selector ) {
			if ( preg_match( self::ONE_NAME, $selector, $m ) ) {
				$out[ '.' === $m[1] ? 'classes' : 'ids' ][] = $m[2];
			}
		}
		return $out;
	}

	/**
	 * @param string[] $elements
	 * @return list<list<array<string, mixed>>>
	 */
	public static function rules( array $elements ): array {
		$out = array();
		foreach ( self::sort_selectors( $elements )['usable'] as $selector ) {
			if ( ! preg_match( self::ONE_NAME, $selector ) ) {
				$out[] = (array) Selector::parse( $selector );
			}
		}
		return $out;
	}

	/**
	 * @param string[] $lines
	 * @return array<string, true>
	 */
	public static function text_keys( array $lines ): array {
		$out = array();
		foreach ( $lines as $line ) {
			$out[ preg_match( '/^\[([\w.-]+)\]\s+(.+)$/su', $line, $m ) ? $m[1] . "\0" . $m[2] : $line ] = true;
		}
		return $out;
	}

	/** @param string[] $paths */
	public static function path_matches( string $path, array $paths ): bool {
		$path = trim( rawurldecode( $path ), '/' );
		foreach ( $paths as $kept ) {
			if ( '' === trim( $kept ) ) {
				continue;
			}
			$kept = trim( trim( rawurldecode( $kept ) ), '/' );
			if ( str_ends_with( $kept, '*' ) ) {
				$start = rtrim( $kept, '*/' );
				if ( '' === $start || str_starts_with( $path, $start . '/' ) ) {
					return true;
				}
			} elseif ( $path === $kept ) {
				return true;
			}
		}
		return false;
	}

	public static function address_kept( string $path ): bool {
		self::$addresses ??= array( self::list( self::PATHS ), self::list( self::ONLY_PATHS ) );
		[ $kept, $only ]   = self::$addresses;
		return ( $kept && self::path_matches( $path, $kept ) ) || ( $only && ! self::path_matches( $path, $only ) );
	}

	/** @param mixed $context */
	public static function queue( mixed $queue, mixed $lang_id = 0, mixed $context = array() ): mixed {
		$context = (array) $context;
		if ( ! $queue || 'post' !== ( $context['type'] ?? '' ) ) {
			return $queue;
		}
		$link = get_permalink( (int) ( $context['id'] ?? 0 ) );
		$home = (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH );
		$path = is_string( $link ) ? (string) wp_parse_url( $link, PHP_URL_PATH ) : '';
		return ! self::address_kept( str_starts_with( $path, $home ) ? substr( $path, strlen( $home ) ) : $path );
	}
}
