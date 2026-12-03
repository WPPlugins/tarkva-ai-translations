<?php

namespace TarkvaAit\Core;

use TarkvaAit\Plugin;

defined( 'ABSPATH' ) || exit;

interface Module {

	public function register( Plugin $plugin ): void;
}
