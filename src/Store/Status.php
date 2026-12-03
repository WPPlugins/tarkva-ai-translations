<?php

namespace TarkvaAit\Store;

defined( 'ABSPATH' ) || exit;

final class Status {

	public const MACHINE  = 1;
	public const HUMAN    = 2;
	public const LOCKED   = 3;
	public const IMPORTED = 4;
	public const REVIEW   = 5;

	public const MT_OVERWRITABLE = array( self::MACHINE, self::REVIEW );

	public static function label( int $status ): string {
		return match ( $status ) {
			self::MACHINE  => __( 'Machine', 'tarkva-ai-translations' ),
			self::HUMAN    => __( 'Human', 'tarkva-ai-translations' ),
			self::LOCKED   => __( 'Locked', 'tarkva-ai-translations' ),
			self::IMPORTED => __( 'Imported', 'tarkva-ai-translations' ),
			self::REVIEW   => __( 'Needs review', 'tarkva-ai-translations' ),
			default        => (string) $status,
		};
	}

	public static function is_publishable( int $status ): bool {
		return in_array( $status, array( self::MACHINE, self::HUMAN, self::LOCKED, self::IMPORTED, self::REVIEW ), true );
	}
}
