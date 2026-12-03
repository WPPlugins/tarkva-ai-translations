<?php

namespace TarkvaAit\Pipeline\Engine;

use TarkvaAit\Pipeline\TranslationRequest;
use TarkvaAit\Pipeline\TranslationResult;

defined( 'ABSPATH' ) || exit;

interface EngineAdapter {
	public function id(): string;

	public function label(): string;

	public function is_configured(): bool;

	public function supports( string $source_locale, string $target_locale ): bool;

	public function max_batch_chars(): int;

	public function estimate_cost_micros( int $chars ): int;

	public function translate( TranslationRequest $request ): TranslationResult;

	/** @return array<string, array<string, mixed>> */
	public function settings_schema(): array;
}
