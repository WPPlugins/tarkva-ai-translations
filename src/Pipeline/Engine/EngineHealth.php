<?php

namespace TarkvaAit\Pipeline\Engine;

defined( 'ABSPATH' ) || exit;

final class EngineHealth {
	public const OPTION = 'tarkva_ait_engine_health';

	private const FIRST_WAIT = 300;

	private const LONGEST_WAIT = 3600;

	public static function down_until( string $id ): int {
		$entry = self::all()[ $id ] ?? null;
		$until = is_array( $entry ) ? (int) ( $entry['until'] ?? 0 ) : 0;
		return $until > time() ? $until : 0;
	}

	public static function mark_down( string $id, int $retry_after ): int {
		$all   = self::all();
		$fails = (int) ( $all[ $id ]['fails'] ?? 0 ) + 1;
		$wait  = max( $retry_after, min( self::LONGEST_WAIT, self::FIRST_WAIT * ( 2 ** min( 10, $fails - 1 ) ) ) );
		$all[ $id ] = array(
			'until' => time() + $wait,
			'fails' => $fails,
		);
		update_option( self::OPTION, $all, false );
		return $wait;
	}

	public static function mark_up( string $id ): void {
		$all = self::all();
		if ( isset( $all[ $id ] ) ) {
			unset( $all[ $id ] );
			update_option( self::OPTION, $all, false );
		}
	}

	/** @return array<string, array{until?: int, fails?: int}> */
	private static function all(): array {
		$all = get_option( self::OPTION, array() );
		return is_array( $all ) ? $all : array();
	}
}
