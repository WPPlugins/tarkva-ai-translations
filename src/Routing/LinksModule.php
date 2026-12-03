<?php

namespace TarkvaAit\Routing;

use TarkvaAit\Core\Module;
use TarkvaAit\Plugin;

defined( 'ABSPATH' ) || exit;

final class LinksModule implements Module {

	public function register( Plugin $plugin ): void {
		if ( $plugin->registry()->is_configured() ) {
			$plugin->get( 'links' )->register();
		}
	}
}
