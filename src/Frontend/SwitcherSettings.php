<?php

namespace TarkvaAit\Frontend;

defined( 'ABSPATH' ) || exit;

final class SwitcherSettings {

	public const OPTION = 'tarkva_ait_switcher';

	public const DISPLAYS = array( 'flag_name', 'name', 'flag_code', 'code', 'flag' );

	public const POSITIONS = array( 'bottom-right', 'bottom-left', 'top-right', 'top-left' );

	/** @return array<string, mixed> */
	public static function defaults(): array {
		return array(
			'display'         => 'flag_name',
			'names'           => 'native',
			'style'           => 'dropdown',
			'open_on'         => 'hover',
			'hide_current'    => false,
			'flag_shape'      => 'rect',
			'size'            => 'normal',
			'radius'          => 6,
			'bg_transparent'  => false,
			'bg'              => '#ffffff',
			'text'            => '#1e1e1e',
			'border'          => '#dcdcde',
			'hover_bg'        => '#f0f0f1',
			'floating'        => true,
			'floating_pos'    => 'bottom-right',
			'floating_mobile' => true,
			'floating_pos_mobile' => 'bottom-right',
			'menu_style'      => 'dropdown',
			'menu_display'    => 'flag_name',
		);
	}

	/** @return array<string, mixed> */
	public static function get(): array {
		$saved = get_option( self::OPTION, array() );
		return array_merge( self::defaults(), array_intersect_key( is_array( $saved ) ? $saved : array(), self::defaults() ) );
	}

	/**
	 * @param array<string, mixed> $in
	 * @param array<string, mixed> $base
	 * @return array<string, mixed>
	 */
	public static function sanitize( array $in, ?array $base = null ): array {
		$base  = $base ?? self::get();
		$pick  = static fn( string $k, array $allowed ) => in_array( (string) ( $in[ $k ] ?? '' ), $allowed, true ) ? (string) $in[ $k ] : $base[ $k ];
		$color = static fn( string $k ) => (string) ( sanitize_hex_color( (string) ( $in[ $k ] ?? '' ) ) ?: $base[ $k ] );
		$bool  = static fn( string $k ) => array_key_exists( $k, $in ) ? in_array( $in[ $k ], array( true, 1, '1', 'yes', 'true', 'on' ), true ) : (bool) $base[ $k ];
		return array(
			'display'         => $pick( 'display', self::DISPLAYS ),
			'names'           => $pick( 'names', array( 'native', 'english', 'site' ) ),
			'style'           => $pick( 'style', array( 'dropdown', 'list' ) ),
			'open_on'         => $pick( 'open_on', array( 'click', 'hover' ) ),
			'hide_current'    => $bool( 'hide_current' ),
			'flag_shape'      => $pick( 'flag_shape', array( 'rect', 'square', 'circle' ) ),
			'size'            => $pick( 'size', array( 'small', 'normal', 'large' ) ),
			'radius'          => isset( $in['radius'] ) && is_numeric( $in['radius'] ) ? max( 0, min( 30, (int) $in['radius'] ) ) : (int) $base['radius'],
			'bg_transparent'  => $bool( 'bg_transparent' ),
			'bg'              => $color( 'bg' ),
			'text'            => $color( 'text' ),
			'border'          => $color( 'border' ),
			'hover_bg'        => $color( 'hover_bg' ),
			'floating'        => $bool( 'floating' ),
			'floating_pos'    => $pick( 'floating_pos', self::POSITIONS ),
			'floating_mobile' => $bool( 'floating_mobile' ),
			'floating_pos_mobile' => $pick( 'floating_pos_mobile', self::POSITIONS ),
			'menu_style'      => $pick( 'menu_style', array( 'dropdown', 'list' ) ),
			'menu_display'    => $pick( 'menu_display', self::DISPLAYS ),
		);
	}
}
