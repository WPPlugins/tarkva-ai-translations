<?php

namespace TarkvaAit\Core;

defined( 'ABSPATH' ) || exit;

final class Speed {

	public const OPTION = 'tarkva_ait_background_speed';

	public const DEFAULT = 2;

	public const LEVELS = array( 1 => 1, 2 => 2, 3 => 3, 4 => 4 );

	public static function level(): int {
		$level = (int) get_option( self::OPTION, self::DEFAULT );
		return isset( self::LEVELS[ $level ] ) ? $level : self::DEFAULT;
	}

	public static function page_checks(): int {
		return self::LEVELS[ self::level() ];
	}

	/** @return array<int, string> */
	public static function labels(): array {
		return array(
			1 => __( 'Gentle', 'tarkva-ai-translations' ),
			2 => __( 'Balanced', 'tarkva-ai-translations' ),
			3 => __( 'Fast', 'tarkva-ai-translations' ),
			4 => __( 'Maximum', 'tarkva-ai-translations' ),
		);
	}
}
