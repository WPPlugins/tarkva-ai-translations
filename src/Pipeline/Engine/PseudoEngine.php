<?php

namespace TarkvaAit\Pipeline\Engine;

use TarkvaAit\Pipeline\TranslationRequest;
use TarkvaAit\Pipeline\TranslationResult;

defined( 'ABSPATH' ) || exit;

class PseudoEngine implements EngineAdapter {

	public function id(): string {
		return 'pseudo';
	}

	public function label(): string {
		return __( 'Test engine', 'tarkva-ai-translations' );
	}

	public function is_configured(): bool {
		return ( defined( 'WP_DEBUG' ) && WP_DEBUG ) || defined( 'TARKVA_AIT_PSEUDO_ENGINE' );
	}

	public function supports( string $source_locale, string $target_locale ): bool {
		return true;
	}

	public function max_batch_chars(): int {
		return 20000;
	}

	public function estimate_cost_micros( int $chars ): int {
		return 0;
	}

	public function translate( TranslationRequest $request ): TranslationResult {
		$result = new TranslationResult( model: 'pseudo' );
		$result->texts = $this->texts( $request );
		return $result;
	}

	/** @return array<string, string> */
	protected function texts( TranslationRequest $request ): array {
		$tag = strtolower( (string) strtok( $request->target_locale, '_' ) );
		$out = array();
		foreach ( $request->segments as $s ) {
			$out[ $s->id ] = "[$tag] " . $s->text;
		}
		return $out;
	}

	public function settings_schema(): array {
		return array();
	}
}
