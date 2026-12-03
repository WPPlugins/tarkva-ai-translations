<?php

namespace TarkvaAit\Slug;

defined( 'ABSPATH' ) || exit;

final class Slug {
	public const MAX_CHARS = 100;

	private function __construct( public readonly string $value ) {}

	public static function from_input( string $input ): self {
		$s = rawurldecode( trim( $input ) );
		if ( ! mb_check_encoding( $s, 'UTF-8' ) ) {
			$s = mb_convert_encoding( $s, 'UTF-8', 'UTF-8' );
		}
		if ( class_exists( \Normalizer::class ) ) {
			$s = (string) \Normalizer::normalize( $s, \Normalizer::FORM_C );
		}
		$s = mb_strtolower( $s, 'UTF-8' );
		$s = (string) preg_replace( '/[\s_]+/u', '-', $s );
		$s = (string) preg_replace( '/-{2,}/', '-', $s );
		return new self( trim( $s, '-' ) );
	}

	public static function from_canonical( string $value ): self {
		return new self( $value );
	}

	public function to_url_segment(): string {
		$encoded = rawurlencode( $this->value );
		return (string) preg_replace_callback( '/%[0-9A-F]{2}/', static fn( $m ) => strtolower( $m[0] ), $encoded );
	}

	public function to_wp_storage(): string {
		return $this->to_url_segment();
	}

	public function equals( self $other ): bool {
		return $this->value === $other->value;
	}

	public function is_empty(): bool {
		return '' === $this->value;
	}

	public function length(): int {
		return mb_strlen( $this->value, 'UTF-8' );
	}

	public function truncate( int $max = self::MAX_CHARS ): self {
		if ( $this->length() <= $max ) {
			return $this;
		}
		$cut = mb_substr( $this->value, 0, $max, 'UTF-8' );
		$pos = mb_strrpos( $cut, '-', 0, 'UTF-8' );
		if ( false !== $pos && $pos > $max / 2 ) {
			$cut = mb_substr( $cut, 0, $pos, 'UTF-8' );
		}
		return new self( trim( $cut, '-' ) );
	}

	public function __toString(): string {
		return $this->value;
	}

	public function has_leftover_codes( ?self $source = null ): bool {
		return $this->without_leftover_codes( $source )->value !== $this->value;
	}

	public function without_leftover_codes( ?self $source = null ): self {
		$keep  = $source ? array_flip( explode( '-', $source->value ) ) : array();
		$parts = explode( '-', $this->value );
		$out   = array();
		foreach ( $parts as $i => $part ) {
			if ( ! isset( $keep[ $part ] ) && preg_match( '/^1?tp\d{1,4}t?[a-z]{0,3}$/', $part ) ) {
				if ( $out && '1' === end( $out ) && ! isset( $keep['1'] ) ) {
					array_pop( $out );
				}
				continue;
			}
			if ( ! isset( $keep[ $part ] ) && preg_match( '/1tp\d{1,4}t?/', $part ) ) {
				$part = (string) preg_replace( '/1tp\d{1,4}t?/', '', $part );
				if ( strlen( $part ) < 3 ) {
					continue;
				}
			}
			$out[] = $part;
		}
		return new self( trim( (string) preg_replace( '/-{2,}/', '-', implode( '-', $out ) ), '-' ) );
	}

	/** @return self[] */
	public static function path_segments( string $path ): array {
		$out = array();
		foreach ( explode( '/', $path ) as $part ) {
			if ( '' !== $part ) {
				$out[] = self::from_input( $part );
			}
		}
		return $out;
	}
}
