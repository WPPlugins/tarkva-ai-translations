<?php

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'tarkva_ait_switcher' ) ) {
	/** @param array<string, mixed> $args */
	function tarkva_ait_switcher( array $args = array() ): void {
		echo wp_kses( \TarkvaAit\Plugin::instance()->get( 'switcher' )->render( $args ), \TarkvaAit\Frontend\Switcher::allowed_html() );
	}
}
