<?php

namespace TarkvaAit\Store;

defined( 'ABSPATH' ) || exit;

final class Kses {
	private const TOKEN = '%<!--.*?(?:-->|$)|<(?>[^>"\']++|"[^"]*+"|\'[^\']*+\')*+>|<[^>]*+(?:>|$)%s';

	private const STRICT = '%^(?:<!--(?:[^<>-]++|-(?!->))*+-->|</[a-zA-Z][a-zA-Z0-9:-]*+\s*+>|<([a-zA-Z][a-zA-Z0-9:-]*+)((?:(?:\s++|(?<=["\']))[^\s"\'<>=/]++(?:\s*+=\s*+(?:"[^"]*+"|\'[^\']*+\'|[^\s"\'<>=`]++))?+)*+)\s*+/?+>)$%D';

	private const CODE = '#<(script|style)\b[^>]*>.*?</\1\s*>#is';

	private const CODE_TAG = '%^</?(?:script|style)\b%i';

	private const SAFE = array( 'class', 'id', 'style', 'title', 'alt', 'role', 'lang', 'dir', 'width', 'height', 'placeholder', 'value', 'label', 'hidden', 'tabindex', 'datetime' );

	private const MEMO = 40;

	/** @var array<string, array{0: array<string, true>, 1: array<string, array<string, mixed>>|null}> */
	private static array $memo = array();

	public static function filter( string $text, string $trusted = '' ): string {
		if ( ! str_contains( $text, '<' ) ) {
			return $text;
		}
		$text = str_replace( "\x1A", '', $text );
		$key  = md5( $trusted );
		if ( ! isset( self::$memo[ $key ] ) ) {
			if ( count( self::$memo ) >= self::MEMO ) {
				self::$memo = array();
			}
			self::$memo[ $key ] = array( self::tokens( $trusted ), null );
		}
		$known  = self::$memo[ $key ][0];
		$blocks = array();
		$out    = preg_replace_callback(
			self::CODE,
			static function ( array $m ) use ( &$blocks, $trusted ): string {
				if ( ! str_contains( $trusted, $m[0] ) ) {
					return '';
				}
				$blocks[] = $m[0];
				return "\x1A" . ( count( $blocks ) - 1 ) . "\x1A";
			},
			$text
		);
		if ( null !== $out ) {
			$out = preg_replace_callback(
				self::TOKEN,
				static function ( array $m ) use ( $known, $key, $trusted ): string {
					if ( isset( $known[ $m[0] ] ) ) {
						return $m[0];
					}
					self::$memo[ $key ][1] ??= self::allowed( $trusted );
					return wp_kses( $m[0], self::$memo[ $key ][1] );
				},
				$out
			);
		}
		if ( null === $out ) {
			return wp_kses( $text, self::allowed( $trusted ) );
		}
		foreach ( $blocks as $i => $block ) {
			$out = str_replace( "\x1A" . $i . "\x1A", $block, $out );
		}
		return $out;
	}

	public static function text( string $text, string $trusted = '' ): string {
		if ( ! str_contains( $text, '<' ) ) {
			return esc_html( convert_chars( $text ) );
		}
		return self::html( $text, $trusted );
	}

	public static function script( string $text, string $trusted = '' ): string {
		$out = self::html( $text, $trusted );
		return str_contains( $text, '&amp;' ) ? $out : str_replace( '&amp;', '&', $out );
	}

	/** @var array<string, string> */
	private static array $done = array();

	public static function html( string $text, string $trusted = '' ): string {
		$memo = md5( $trusted . "\0" . $text );
		if ( isset( self::$done[ $memo ] ) ) {
			return self::$done[ $memo ];
		}
		if ( count( self::$done ) >= 2000 ) {
			self::$done = array();
		}
		return self::$done[ $memo ] = self::kses( $text, $trusted );
	}

	private static function kses( string $text, string $trusted ): string {
		$text   = str_replace( "\x1A", '', $text );
		$blocks = array();
		$masked = preg_replace_callback(
			self::CODE,
			static function ( array $m ) use ( &$blocks, $trusted ): string {
				if ( ! str_contains( $trusted, $m[0] ) ) {
					return '';
				}
				$blocks[] = $m[0];
				return "\x1A" . ( count( $blocks ) - 1 ) . "\x1A";
			},
			$text
		);
		$key = md5( $trusted );
		if ( ! isset( self::$memo[ $key ] ) ) {
			if ( count( self::$memo ) >= self::MEMO ) {
				self::$memo = array();
			}
			self::$memo[ $key ] = array( self::tokens( $trusted ), null );
		}
		self::$memo[ $key ][1] ??= self::allowed( $trusted );
		$out = wp_kses( null === $masked ? (string) preg_replace( self::CODE, '', $text ) : $masked, self::$memo[ $key ][1] );
		foreach ( $blocks as $i => $block ) {
			$out = str_replace( "\x1A" . $i . "\x1A", $block, $out );
		}
		return $out;
	}

	/** @return array<string, array<string, mixed>> */
	public static function allowed( string $trusted ): array {
		$base    = wp_kses_allowed_html( 'post' );
		$allowed = $base;
		foreach ( array_keys( self::tokens( $trusted ) ) as $token ) {
			if ( ! preg_match( self::STRICT, (string) $token, $m ) || '' === ( $m[1] ?? '' ) ) {
				continue;
			}
			$name = strtolower( $m[1] );
			$allowed[ $name ] ??= array();
			foreach ( wp_kses_hair( wp_kses_normalize_entities( wp_kses_no_null( $m[2] ?? '' ) ), wp_allowed_protocols() ) as $attr ) {
				$attr_name = strtolower( (string) ( $attr['name'] ?? '' ) );
				if ( '' === $attr_name || str_starts_with( $attr_name, 'on' ) || isset( $base[ $name ][ $attr_name ] ) ) {
					continue;
				}
				if ( in_array( $attr_name, self::SAFE, true ) || str_starts_with( $attr_name, 'data-' ) || str_starts_with( $attr_name, 'aria-' ) ) {
					$allowed[ $name ][ $attr_name ] = true;
					continue;
				}
				$allowed[ $name ][ $attr_name ]           ??= array( 'values' => array() );
				$allowed[ $name ][ $attr_name ]['values'][] = strtolower( (string) ( $attr['value'] ?? '' ) );
			}
		}
		return $allowed;
	}

	/** @return array<string, true> */
	private static function tokens( string $trusted ): array {
		if ( ! str_contains( $trusted, '<' ) ) {
			return array();
		}
		$markup = (string) preg_replace( self::CODE, '', $trusted );
		if ( ! preg_match_all( self::TOKEN, $markup, $found ) ) {
			return array();
		}
		$known = array();
		foreach ( array_unique( $found[0] ) as $token ) {
			if ( preg_match( self::STRICT, $token ) && ! preg_match( self::CODE_TAG, $token ) ) {
				$known[ $token ] = true;
			}
		}
		return $known;
	}
}
