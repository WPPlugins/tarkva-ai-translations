<?php

namespace TarkvaAit\Language;

defined( 'ABSPATH' ) || exit;

final class Catalog {

	/** @var array<string, array<string, mixed>>|null */
	private static ?array $data = null;

	private const VARIANTS = array(
		'formal'   => 'formal',
		'informal' => 'informal',
	);

	/** @return array<string, array<string, mixed>> */
	public static function all(): array {
		if ( null === self::$data ) {
			$json       = file_get_contents( TARKVA_AIT_DIR . 'data/locales.json' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reads the locale catalog bundled with this plugin
			self::$data = json_decode( (string) $json, true ) ?: array();
		}
		return self::$data;
	}

	/** @return array{locale:string,name:string,native:string,iso:string,hreflang:string,dir:string,nplurals:int,plural:string,alphabet:string,nospace:bool} */
	public static function get( string $locale ): array {
		$all  = self::all();
		$data = $all[ $locale ] ?? null;

		if ( null === $data && preg_match( '/^(.+)_(' . implode( '|', self::VARIANTS ) . ')$/', $locale, $m ) && isset( $all[ $m[1] ] ) ) {
			$data          = $all[ $m[1] ];
			$data['name']  .= ' (' . $m[2] . ')';
			$data['native'] .= ' (' . $m[2] . ')';
		}

		if ( null === $data ) {
			$base = strtolower( (string) strtok( $locale, '_-' ) );
			$data = array(
				'name'     => $locale,
				'native'   => $locale,
				'iso'      => $base,
				'hreflang' => self::default_hreflang( $locale ),
			);
		}

		return array(
			'locale'   => $locale,
			'name'     => (string) $data['name'],
			'native'   => (string) $data['native'],
			'iso'      => (string) ( $data['iso'] ?? $locale ),
			'hreflang' => (string) ( $data['hreflang'] ?? self::default_hreflang( $locale ) ),
			'dir'      => ( $data['dir'] ?? 'ltr' ) === 'rtl' ? 'rtl' : 'ltr',
			'nplurals' => (int) ( $data['nplurals'] ?? 2 ),
			'plural'   => (string) ( $data['plural'] ?? 'n != 1' ),
			'alphabet' => (string) ( $data['alphabet'] ?? 'latin' ),
			'nospace'  => ! empty( $data['nospace'] ),
		);
	}

	public static function exists( string $locale ): bool {
		return isset( self::all()[ $locale ] );
	}

	public static function default_hreflang( string $locale ): string {
		$tag = preg_replace( '/_(' . implode( '|', self::VARIANTS ) . '|ao90|valencia)$/i', '', $locale );
		$parts = explode( '_', (string) $tag );
		$out   = strtolower( $parts[0] );
		if ( isset( $parts[1] ) ) {
			$out .= '-' . ( strlen( $parts[1] ) === 2 ? strtoupper( $parts[1] ) : ucfirst( strtolower( $parts[1] ) ) );
		}
		return $out;
	}

	public static function suggest_url_slug( string $locale ): string {
		return strtolower( self::get( $locale )['iso'] );
	}
}
