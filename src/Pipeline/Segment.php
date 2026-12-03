<?php

namespace TarkvaAit\Pipeline;

defined( 'ABSPATH' ) || exit;

final class Segment {

	/**
	 * @param string $id
	 * @param string $text
	 * @param string $type
	 * @param array<string, mixed> $context
	 */
	public function __construct(
		public readonly string $id,
		public readonly string $text,
		public readonly string $type = 'text',
		public readonly array $context = array(),
	) {}
}
