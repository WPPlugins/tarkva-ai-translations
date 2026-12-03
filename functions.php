<?php

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'tarkva_ait_is_pro' ) ) {
	function tarkva_ait_is_pro(): bool {
		return (bool) apply_filters( 'tarkva_ait_is_pro', false );
	}
}
