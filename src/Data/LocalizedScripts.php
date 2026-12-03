<?php

namespace TarkvaAit\Data;

defined( 'ABSPATH' ) || exit;

final class LocalizedScripts {

	public const TEXT = 'text';
	public const URL  = 'url';

	/** @var array<string, array<string, array<string, string>>> */
	private array $rules = array();

	/** @var array<string, true> */
	private array $done = array();

	/**
	 * @param \Closure(string[]):array<string, string> $texts
	 * @param \Closure(string):?string $urls
	 */
	public function __construct(
		private readonly \Closure $texts,
		private readonly \Closure $urls,
	) {}

	/** @param array<string, string> $paths */
	public function add( string $handle, string $object, array $paths ): void {
		$this->rules[ $handle ][ $object ] = array_merge( $this->rules[ $handle ][ $object ] ?? array(), $paths );
	}

	public function register(): void {
		add_action( 'wp_print_scripts', array( $this, 'apply' ), 1 );
		add_action( 'wp_print_footer_scripts', array( $this, 'apply' ), 1 );
	}

	public function apply(): void {
		global $wp_scripts;
		if ( ! $wp_scripts instanceof \WP_Scripts ) {
			return;
		}
		$rules = (array) apply_filters( 'tarkva_ait_localized_script_paths', $this->rules );
		$todo  = array();
		foreach ( $rules as $handle => $objects ) {
			if ( isset( $this->done[ $handle ] ) || ! is_array( $objects ) || in_array( $handle, $wp_scripts->done, true ) ) {
				continue;
			}
			$data = $wp_scripts->get_data( $handle, 'data' );
			if ( is_string( $data ) && '' !== $data ) {
				$todo[ $handle ] = array( $data, $objects );
			}
		}
		if ( ! $todo ) {
			return;
		}
		$wanted = array();
		foreach ( $todo as [ $data, $objects ] ) {
			foreach ( self::collect( $data, $objects ) as [ $kind, $value ] ) {
				if ( self::TEXT === $kind ) {
					$wanted[ $value ] = true;
				}
			}
		}
		$found = $wanted ? ( $this->texts )( array_keys( $wanted ) ) : array();
		$urls  = $this->urls;
		$map   = static function ( string $kind, string $value ) use ( $found, $urls ): ?string {
			return self::URL === $kind ? $urls( $value ) : ( $found[ $value ] ?? null );
		};
		foreach ( $todo as $handle => [ $data, $objects ] ) {
			$this->done[ $handle ] = true;
			try {
				$new = self::rewrite( $data, $objects, $map );
				if ( $new !== $data ) {
					$wp_scripts->add_data( $handle, 'data', $new );
				}
			} catch ( \Throwable ) {
				continue;
			}
		}
	}

	/**
	 * @param array<string, array<string, string>> $objects
	 * @return array<int, array{0: string, 1: string}>
	 */
	public static function collect( string $data, array $objects ): array {
		$out = array();
		self::each_statement(
			$data,
			$objects,
			static function ( mixed $json, array $paths ) use ( &$out ): mixed {
				foreach ( $paths as $path => $kind ) {
					self::walk(
						$json,
						explode( '.', (string) $path ),
						static function ( string $value ) use ( &$out, $kind ): ?string {
							$out[] = array( (string) $kind, $value );
							return null;
						}
					);
				}
				return $json;
			}
		);
		return $out;
	}

	/**
	 * @param array<string, array<string, string>> $objects
	 * @param callable(string, string):?string $map
	 */
	public static function rewrite( string $data, array $objects, callable $map ): string {
		return self::each_statement(
			$data,
			$objects,
			static function ( mixed $json, array $paths ) use ( $map ): mixed {
				foreach ( $paths as $path => $kind ) {
					$json = self::walk( $json, explode( '.', (string) $path ), static fn( string $v ): ?string => $map( (string) $kind, $v ) );
				}
				return $json;
			}
		);
	}

	/**
	 * @param array<string, array<string, string>> $objects
	 * @param callable(mixed, array<string, string>):mixed $fn
	 */
	private static function each_statement( string $data, array $objects, callable $fn ): string {
		$lines = explode( "\n", $data );
		foreach ( $lines as $i => $line ) {
			if ( ! preg_match( '/^(\s*var\s+([A-Za-z_$][\w$]*)\s*=\s*)(.+?)(;?\s*)$/s', $line, $m ) || ! isset( $objects[ $m[2] ] ) ) {
				continue;
			}
			$json = json_decode( $m[3] );
			if ( null === $json || ( ! is_object( $json ) && ! is_array( $json ) ) ) {
				continue;
			}
			$before = serialize( $json ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- change detection of a decoded value only.
			$after  = $fn( $json, (array) $objects[ $m[2] ] );
			if ( serialize( $after ) === $before ) { // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- same.
				continue;
			}
			$encoded = wp_json_encode( $after, JSON_HEX_TAG | JSON_UNESCAPED_SLASHES );
			if ( is_string( $encoded ) ) {
				$lines[ $i ] = $m[1] . $encoded . $m[4];
			}
		}
		return implode( "\n", $lines );
	}

	/**
	 * @param string[] $keys
	 * @param callable(string):?string $fn
	 */
	private static function walk( mixed $node, array $keys, callable $fn ): mixed {
		if ( ! $keys ) {
			if ( is_string( $node ) && '' !== trim( $node ) ) {
				$new = $fn( $node );
				return null === $new ? $node : $new;
			}
			return $node;
		}
		$key  = array_shift( $keys );
		$list = is_object( $node ) ? get_object_vars( $node ) : ( is_array( $node ) ? $node : null );
		if ( null === $list ) {
			return $node;
		}
		foreach ( $list as $k => $child ) {
			if ( '*' !== $key && (string) $k !== $key ) {
				continue;
			}
			$new = self::walk( $child, $keys, $fn );
			if ( is_object( $node ) ) {
				$node->{$k} = $new;
			} else {
				$node[ $k ] = $new;
			}
		}
		return $node;
	}
}
