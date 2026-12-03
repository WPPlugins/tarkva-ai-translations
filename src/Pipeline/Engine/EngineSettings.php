<?php

namespace TarkvaAit\Pipeline\Engine;

defined( 'ABSPATH' ) || exit;

final class EngineSettings {

	public const OPTION = 'tarkva_ait_engines';

	/** @var array<string, array<string, mixed>>|null */
	private static ?array $cache = null;

	public static function get( string $engine, string $key, mixed $default = '' ): mixed {
		$const = 'TARKVA_AIT_' . strtoupper( $engine ) . '_' . strtoupper( $key );
		if ( defined( $const ) ) {
			return constant( $const );
		}
		$all = self::all();
		return $all[ $engine ][ $key ] ?? $default;
	}

	public static function from_constant( string $engine, string $key ): bool {
		return defined( 'TARKVA_AIT_' . strtoupper( $engine ) . '_' . strtoupper( $key ) );
	}

	/** @param array<string, mixed> $values */
	public static function update( string $engine, array $values ): void {
		$all            = self::all();
		$all[ $engine ] = array_merge( $all[ $engine ] ?? array(), $values );
		update_option( self::OPTION, $all, false );
		self::$cache = $all;
	}

	/** @return array<string, array<string, mixed>> */
	public static function all(): array {
		if ( null === self::$cache ) {
			$v           = get_option( self::OPTION, array() );
			self::$cache = is_array( $v ) ? $v : array();
		}
		return self::$cache;
	}
}
