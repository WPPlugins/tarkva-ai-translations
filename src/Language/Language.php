<?php

namespace TarkvaAit\Language;

defined( 'ABSPATH' ) || exit;

final class Language {

	public const ROLE_SOURCE = 1;
	public const ROLE_TARGET = 2;

	public const STATUS_ACTIVE   = 1;
	public const STATUS_HIDDEN   = 2;
	public const STATUS_DISABLED = 3;

	/**
	 * @param string[] $hreflang_aliases
	 * @param array<string, mixed> $settings
	 */
	public function __construct(
		public readonly int $id,
		public readonly string $locale,
		public readonly ?string $url_slug,
		public readonly string $hreflang,
		public readonly array $hreflang_aliases,
		public readonly string $name,
		public readonly string $native_name,
		public readonly bool $rtl,
		public readonly int $role,
		public readonly int $status,
		public readonly int $sort_order,
		public readonly array $settings,
		private readonly string $name_with_region = '',
	) {}

	public function full_name(): string {
		return '' !== $this->name_with_region ? $this->name_with_region : $this->name;
	}

	public function is_source(): bool {
		return self::ROLE_SOURCE === $this->role;
	}

	public function is_active(): bool {
		return self::STATUS_ACTIVE === $this->status;
	}

	public function is_public(): bool {
		return $this->is_source() || $this->is_active();
	}

	public function hreflang_codes(): array {
		return array_values( array_unique( array_merge( array( $this->hreflang ), $this->hreflang_aliases ) ) );
	}

	public function plural_rule(): array {
		$cat = Catalog::get( $this->locale );
		return array(
			'nplurals' => (int) ( $this->settings['nplurals'] ?? $cat['nplurals'] ),
			'plural'   => (string) ( $this->settings['plural'] ?? $cat['plural'] ),
		);
	}

	public function plural_form( int $n ): int {
		/** @var array<string, \Plural_Forms> $compiled */
		static $compiled = array();
		$rule = $this->plural_rule();
		try {
			$compiled[ $rule['plural'] ] ??= new \Plural_Forms( $rule['plural'] );
			return min( (int) $compiled[ $rule['plural'] ]->get( $n ), max( 0, $rule['nplurals'] - 1 ) );
		} catch ( \Throwable ) {
			return 1 === $n ? 0 : 1;
		}
	}

	/**
	 * @param string[] $old
	 * @param string[] $new
	 */
	public function same_word_forms( array $old, array $new ): bool {
		foreach ( $old as $i => $number ) {
			if ( $number === ( $new[ $i ] ?? null ) ) {
				continue;
			}
			$decimal = static fn( string $n ): bool => (bool) preg_match( '/[.,]\d{1,2}$/', $n );
			if ( $decimal( $number ) || $decimal( (string) ( $new[ $i ] ?? '' ) ) ) {
				if ( $decimal( $number ) !== $decimal( (string) ( $new[ $i ] ?? '' ) ) ) {
					return false;
				}
				continue;
			}
			$whole = static fn( string $n ): int => (int) substr( (string) preg_replace( '/\D/', '', $n ), -6 );
			if ( $this->plural_form( $whole( $number ) ) !== $this->plural_form( $whole( (string) ( $new[ $i ] ?? '' ) ) ) ) {
				return false;
			}
		}
		return true;
	}

	public function setting( string $key, mixed $default = null ): mixed {
		return $this->settings[ $key ] ?? $default;
	}

	/**
	 * @param object $row
	 * @param bool $with_region
	 */
	public static function from_row( object $row, bool $with_region = true ): self {
		$short    = static fn( string $name ): string => $with_region ? $name : (string) preg_replace( '/\s*\([^()]*\)$/u', '', $name );
		$aliases = array_values( array_filter( array_map( 'trim', explode( ',', (string) $row->hreflang_aliases ) ) ) );
		$settings = $row->settings ? json_decode( (string) $row->settings, true ) : array();
		return new self(
			(int) $row->id,
			(string) $row->locale,
			null === $row->url_slug ? null : (string) $row->url_slug,
			(string) $row->hreflang,
			$aliases,
			$short( (string) $row->name ),
			$short( (string) $row->native_name ),
			1 === (int) $row->direction,
			(int) $row->role,
			(int) $row->status,
			(int) $row->sort_order,
			is_array( $settings ) ? $settings : array(),
			(string) $row->name,
		);
	}
}
