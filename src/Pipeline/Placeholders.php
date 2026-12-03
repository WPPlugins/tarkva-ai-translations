<?php

namespace TarkvaAit\Pipeline;

use TarkvaAit\Store\Text;

defined( 'ABSPATH' ) || exit;

final class Placeholders {
	public const TOKEN_PATTERN = '~<\s*(/?)\s*([gx])(\d+)\s*(/?)\s*>~i';

	private const STRUCTURAL_ENTITY = '&(?:lt|gt|amp|quot|apos|nbsp|shy|#0*(?:34|38|39|60|62|160|173)|#[xX]0*(?:22|26|27|3[cC]|3[eE]|[aA]0|[aA][dD]));';

	private const VOID = array( 'area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'param', 'source', 'track', 'wbr' );

	private const TAG = '<(/?)([a-zA-Z][a-zA-Z0-9:._-]*)((?:\s+[^\s=>/"\']+(?:\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>"\']+))?|\s*/(?!>))*)\s*(/?)>';

	/**
	 * @param string $text
	 * @param int $format
	 * @param string[] $dnt_terms
	 * @return array{text: string, map: array<string, string>}
	 */
	public static function protect( string $text, int $format, array $dnt_terms = array() ): array {
		$state = array(
			'n'   => 0,
			'map' => array(),
		);
		$masks = self::mask_alternation( $dnt_terms );

		if ( Text::FORMAT_HTML === $format ) {
			$out = self::protect_html( $text, '~' . $masks . '~u', $state );
		} else {
			$out = self::mask_text( $text, '~<!--.*?-->|' . self::TAG . '|' . $masks . '~su', $state );
		}

		return array(
			'text' => $out,
			'map'  => $state['map'],
		);
	}

	/** @param array<string, string> $map */
	public static function restore( string $text, array $map ): string {
		return (string) preg_replace_callback(
			self::TOKEN_PATTERN,
			static function ( array $m ) use ( $map ): string {
				$token = self::canonical( $m );
				return $map[ $token ] ?? '';
			},
			self::normalize( $text )
		);
	}

	/** @param array<string, string> $map */
	public static function slots( array $map ): string {
		$out = array();
		foreach ( $map as $token => $original ) {
			if ( ! str_starts_with( (string) $token, '<x' ) ) {
				continue;
			}
			if ( preg_match( '/^%(?:\d+\$)?[-+0#]?\d*(?:\.\d+)?[dfFuxX]$/', $original ) ) {
				$out[] = $token . ' = a number inserted later';
			} elseif ( preg_match( '/^%(?:\d+\$)?[-+0#]?\d*s$|^\{\{[^{}]*\}\}$|^\{[A-Za-z0-9_.:-]+\}$/', $original ) ) {
				$out[] = $token . ' = a value inserted later (often a number, name or amount)';
			}
		}
		return implode( '; ', $out );
	}

	public static function escape_text( string $text ): string {
		$parts = preg_split( '~(<\s*/?\s*[gx]\d+\s*/?\s*>)~i', self::normalize( $text ), -1, PREG_SPLIT_DELIM_CAPTURE ) ?: array( $text );
		$out   = '';
		foreach ( $parts as $i => $part ) {
			$out .= 1 === $i % 2 ? $part : str_replace( array( '<', '>' ), array( '&lt;', '&gt;' ), $part );
		}
		return $out;
	}

	public static function normalize( string $text ): string {
		$text = (string) preg_replace( '~<\s*x(\d+)\s*>\s*<\s*/\s*x\1\s*>~i', '<x$1/>', $text );
		return (string) preg_replace_callback( self::TOKEN_PATTERN, static fn( array $m ): string => self::canonical( $m ), $text );
	}

	/** @return string[] */
	public static function tokens( string $text ): array {
		preg_match_all( self::TOKEN_PATTERN, self::normalize( $text ), $all, PREG_SET_ORDER );
		return array_map( static fn( array $m ): string => self::canonical( $m ), $all );
	}

	public static function strip( string $text ): string {
		return (string) preg_replace( self::TOKEN_PATTERN, ' ', self::normalize( $text ) );
	}

	public static function to_markup( string $protected, bool $explicit_void = false ): string {
		$parts = preg_split( '~(</?g\d+>|<x\d+/>)~', self::normalize( $protected ), -1, PREG_SPLIT_DELIM_CAPTURE );
		$out   = '';
		foreach ( (array) $parts as $i => $part ) {
			if ( 1 === $i % 2 ) {
				$out .= $explicit_void && preg_match( '~^<x(\d+)/>$~', $part, $m ) ? '<x' . $m[1] . '></x' . $m[1] . '>' : $part;
			} else {
				$out .= htmlspecialchars( $part, ENT_NOQUOTES | ENT_XML1, 'UTF-8' );
			}
		}
		return $out;
	}

	public static function from_markup( string $markup ): string {
		$parts = preg_split( '~(</?g\d+>|<x\d+/>)~', self::normalize( $markup ), -1, PREG_SPLIT_DELIM_CAPTURE );
		$out   = '';
		foreach ( (array) $parts as $i => $part ) {
			$out .= 1 === $i % 2 ? $part : html_entity_decode( $part, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		}
		return $out;
	}

	/** @param array<int|string, string> $m */
	private static function canonical( array $m ): string {
		$kind = strtolower( $m[2] );
		if ( 'x' === $kind ) {
			return '<x' . $m[3] . '/>';
		}
		return '<' . ( '' !== $m[1] ? '/' : '' ) . 'g' . $m[3] . '>';
	}

	/** @var string[] */
	private static array $kept_classes = array();

	/** @var string[] */
	private static array $kept_ids = array();

	/**
	 * @param string[] $classes
	 * @param string[] $ids
	 */
	public static function keep( array $classes, array $ids ): void {
		self::$kept_classes = $classes;
		self::$kept_ids     = $ids;
	}

	/** @return string[] */
	public static function kept_classes(): array {
		return self::$kept_classes;
	}

	/** @param array{n: int, map: array<string, string>} $state */
	private static function protect_html( string $html, string $mask, array &$state ): string {
		$classes = implode( '|', array_map( static fn( string $c ): string => preg_quote( $c, '~' ), array_merge( array( 'notranslate' ), self::$kept_classes ) ) );
		$ids     = self::$kept_ids ? '|id\s*=\s*["\']?(?:' . implode( '|', array_map( static fn( string $i ): string => preg_quote( $i, '~' ), self::$kept_ids ) ) . ')["\'\s>]' : '';
		$re = '~<(script|style|pre|code|kbd|samp|var)\b[^>]*>.*?</\1\s*>|<([a-z][a-z0-9]*)\b(?=[^>]*\s(?:class\s*=\s*["\'][^"\']*\b(?:' . $classes . ')\b|translate\s*=\s*["\']no\b' . $ids . '))[^>]*>.*?</\2\s*>|<!--.*?-->|' . self::TAG . '~is';
		if ( ! preg_match_all( $re, $html, $found, PREG_OFFSET_CAPTURE | PREG_SET_ORDER ) ) {
			return self::mask_text( $html, $mask, $state );
		}
		$tokens = array();
		$pos    = 0;
		foreach ( $found as $f ) {
			$tag    = $f[0][0];
			$offset = $f[0][1];
			if ( $offset > $pos ) {
				$tokens[] = array( 'text', substr( $html, $pos, $offset - $pos ) );
			}
			$tokens[] = array( 'tag', $tag );
			$pos      = $offset + strlen( $tag );
		}
		if ( $pos < strlen( $html ) ) {
			$tokens[] = array( 'text', substr( $html, $pos ) );
		}

		$pair  = array();
		$stack = array();
		foreach ( $tokens as $i => $t ) {
			if ( 'tag' !== $t[0] || ! preg_match( '~^' . self::TAG . '$~s', $t[1], $m ) ) {
				continue;
			}
			$name = strtolower( $m[2] );
			if ( '' !== $m[4] || in_array( $name, self::VOID, true ) ) {
				continue;
			}
			if ( '' === $m[1] ) {
				$stack[] = array( $name, $i );
				continue;
			}
			for ( $k = count( $stack ) - 1; $k >= 0; $k-- ) {
				if ( $stack[ $k ][0] === $name ) {
					$pair[ $stack[ $k ][1] ] = $i;
					$pair[ $i ]              = $stack[ $k ][1];
					array_splice( $stack, $k );
					break;
				}
			}
		}

		$out = '';
		$ids = array();
		foreach ( $tokens as $i => $t ) {
			if ( 'text' === $t[0] ) {
				$out .= self::mask_text( $t[1], $mask, $state );
				continue;
			}
			if ( isset( $pair[ $i ] ) && $pair[ $i ] > $i ) {
				$id                             = ++$state['n'];
				$ids[ $i ]                      = $id;
				$state['map'][ '<g' . $id . '>' ] = $t[1];
				$out                           .= '<g' . $id . '>';
			} elseif ( isset( $pair[ $i ] ) ) {
				$id                              = $ids[ $pair[ $i ] ];
				$state['map'][ '</g' . $id . '>' ] = $t[1];
				$out                            .= '</g' . $id . '>';
			} else {
				$out .= self::void( $t[1], $state );
			}
		}
		return $out;
	}

	/** @param array{n: int, map: array<string, string>} $state */
	private static function mask_text( string $text, string $pattern, array &$state ): string {
		$text = (string) preg_replace_callback(
			'~&(?:[a-zA-Z][a-zA-Z0-9]{1,31}|#[0-9]{1,7}|#[xX][0-9a-fA-F]{1,6});~',
			static fn( array $m ): string => preg_match( '~^' . self::STRUCTURAL_ENTITY . '$~', $m[0] ) ? $m[0] : html_entity_decode( $m[0], ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
			$text
		);
		$out = preg_replace_callback(
			$pattern,
			static function ( array $m ) use ( &$state ): string {
				return self::void( $m[0], $state );
			},
			$text
		);
		return null === $out ? $text : $out;
	}

	/** @param array{n: int, map: array<string, string>} $state */
	private static function void( string $original, array &$state ): string {
		$token                   = '<x' . ( ++$state['n'] ) . '/>';
		$state['map'][ $token ] = $original;
		return $token;
	}

	/** @param string[] $dnt_terms */
	private static function mask_alternation( array $dnt_terms ): string {
		$alts = array(
			'\[/?[a-z_][a-z0-9_-]*(?:\s+[^\[\]]*?[="\'][^\[\]]*)?\s*/?\]',
			'(?i:https?://|www\.)[^\s<>"\'\]\[]*[^\s<>"\'\]\[.,;:!?)]',
			'[A-Za-z0-9._%+-]+@[A-Za-z0-9-]+(?:\.[A-Za-z0-9-]+)*\.[A-Za-z]{2,}',
			'#(?:[a-z]+_[a-z0-9_]+|tagline|permalink)(?![\p{L}\p{N}_])',
			self::STRUCTURAL_ENTITY,
			'%%[A-Za-z0-9_]+(?:\([^()%]*\))?%%',
			'%[a-z][a-z0-9_]*(?:\([^()%]*\))?%(?![\p{L}\p{N}])',
			'%(?:%|(?:\d+\$)?[-+0#]?\d*(?:\.\d+)?[sdfFuxXc](?![\p{L}]))',
			'\{\{[^{}]*\}\}',
			'\{[A-Za-z0-9_.:-]+\}',
		);

		$terms = array_values( array_unique( array_filter( array_map( 'trim', $dnt_terms ), static fn( string $t ): bool => '' !== $t ) ) );
		usort( $terms, static fn( string $a, string $b ): int => mb_strlen( $b ) <=> mb_strlen( $a ) );
		if ( $terms ) {
			$quoted = array_map( static fn( string $t ): string => preg_quote( $t, '~' ), $terms );
			$alts[] = '(?<![\p{L}\p{N}_])(?i:' . implode( '|', $quoted ) . ')(?![\p{L}\p{N}_])';
		}

		return '(?:' . implode( '|', $alts ) . ')';
	}
}
