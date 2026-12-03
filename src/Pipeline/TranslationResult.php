<?php

namespace TarkvaAit\Pipeline;

defined( 'ABSPATH' ) || exit;

final class TranslationResult {

	/**
	 * @param array<string, string> $texts
	 * @param array<string, string> $errors
	 */
	public function __construct(
		public array $texts = array(),
		public array $errors = array(),
		public int $tokens_in = 0,
		public int $tokens_out = 0,
		public int $tokens_cached = 0,
		public int $cost_micros = 0,
		public string $model = '',
		public string $raw = '',
		public bool $unavailable = false,
		public int $retry_after = 0,
	) {}

	public static function failure( string $message, string $raw = '', int $retry_after = 0 ): self {
		return new self( array(), array( '*' => $message ), 0, 0, 0, 0, '', $raw, true, $retry_after );
	}

	public static function rejected( string $message, string $raw = '' ): self {
		return new self( array(), array( '*' => $message ), 0, 0, 0, 0, '', $raw );
	}

	public static function timed_out( string $message ): bool {
		return (bool) preg_match( '/timed?[ -]?out/i', $message );
	}

	public static function is_unavailable_status( int $code ): bool {
		return 0 === $code || in_array( $code, array( 401, 403, 408, 429, 456, 529 ), true ) || $code >= 500;
	}
}
