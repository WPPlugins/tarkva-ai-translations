<?php

namespace TarkvaAit\Pipeline\Engine;

defined( 'ABSPATH' ) || exit;

interface ModelCatalog {

	/** @return string[] */
	public function list_models(): array;
}
