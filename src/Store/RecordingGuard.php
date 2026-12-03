<?php

namespace TarkvaAit\Store;

defined( 'ABSPATH' ) || exit;

final class RecordingGuard {

	public const OPTION = 'tarkva_ait_recording_guard';

	private const DAILY_CAP = 2000;

	public static function volatile( string $html ): bool {
		if ( preg_match( '/<input\b[^>]*\btype\s*=\s*["\']?hidden/i', $html ) ) {
			return true;
		}
		return (bool) preg_match( '/\s(?:value|[\w-]*(?:nonce|token|key|hash|session|time|stamp)[\w-]*)\s*=\s*["\'](?=[^"\'\s]*\d)(?=[^"\'\s]*[A-Za-z])[A-Za-z0-9+\/=_.:-]{8,}["\']/i', $html );
	}

	public static function allow( string $scope, int $n = 1 ): bool {
		$day   = gmdate( 'Y-m-d' );
		$state = get_option( self::OPTION, array() );
		$state = is_array( $state ) && ( $state['day'] ?? '' ) === $day ? $state : array( 'day' => $day, 'counts' => array(), 'paused' => array() );
		if ( isset( $state['paused'][ $scope ] ) ) {
			return false;
		}
		$cap   = (int) apply_filters( 'tarkva_ait_daily_new_texts_cap', self::DAILY_CAP, $scope );
		$count = (int) ( $state['counts'][ $scope ] ?? 0 ) + $n;
		if ( $count > $cap ) {
			$state['paused'][ $scope ] = $count;
			update_option( self::OPTION, $state, false );
			return false;
		}
		$state['counts'][ $scope ] = $count;
		update_option( self::OPTION, $state, false );
		return true;
	}

	/** @return string[] */
	public static function paused(): array {
		$state = get_option( self::OPTION, array() );
		return is_array( $state ) && ( $state['day'] ?? '' ) === gmdate( 'Y-m-d' ) ? array_keys( (array) ( $state['paused'] ?? array() ) ) : array();
	}
}
