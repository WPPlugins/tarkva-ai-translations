<?php

namespace TarkvaAit\Compat\RankMath;

use TarkvaAit\Core\Module;
use TarkvaAit\Plugin;
use TarkvaAit\Store\Text;

defined( 'ABSPATH' ) || exit;

final class RankMathModule implements Module {

	public function register( Plugin $plugin ): void {
		if ( $plugin->registry()->is_configured() ) {
			add_action( 'plugins_loaded', array( $this, 'init' ), 20 );
		}
	}

	public function init(): void {
		if ( ! defined( 'RANK_MATH_VERSION' ) ) {
			return;
		}
		add_filter( 'tarkva_ait_post_fields', array( $this, 'post_fields' ), 10, 1 );
		add_filter( 'rank_math/sitemap/enable_caching', '__return_false' );
	}

	/** @param mixed $fields */
	public function post_fields( mixed $fields ): mixed {
		if ( is_array( $fields ) ) {
			$fields['meta:rank_math_breadcrumb_title'] ??= Text::FORMAT_PLAIN;
		}
		return $fields;
	}
}
