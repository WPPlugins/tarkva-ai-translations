<?php

namespace TarkvaAit\Pipeline;

defined( 'ABSPATH' ) || exit;

final class TranslationRequest {

	/**
	 * @param Segment[] $segments
	 * @param array<int, array{term:string, target:?string, dnt:bool, note:string}> $glossary
	 * @param string $brief
	 * @param array<string, string> $site
	 * @param string $instructions
	 */
	public function __construct(
		public readonly string $source_locale,
		public readonly string $target_locale,
		public readonly string $source_name,
		public readonly string $target_name,
		public readonly array $segments,
		public readonly array $glossary = array(),
		public readonly string $brief = '',
		public readonly array $site = array(),
		public readonly string $instructions = '',
	) {}

	public function chars(): int {
		$n = 0;
		foreach ( $this->segments as $s ) {
			$n += mb_strlen( $s->text );
		}
		return $n;
	}
}
