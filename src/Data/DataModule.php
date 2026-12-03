<?php

namespace TarkvaAit\Data;

use TarkvaAit\Core\Module;
use TarkvaAit\Plugin;

defined( 'ABSPATH' ) || exit;

final class DataModule implements Module {

	public function register( Plugin $plugin ): void {
		if ( ! $plugin->registry()->is_configured() ) {
			return;
		}
		$plugin->get( 'change_detector' )->register();
		$plugin->get( 'read_filters' )->register();
	}
}
