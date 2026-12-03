<?php

namespace TarkvaAit\Import\TranslatePress;

defined( 'ABSPATH' ) || exit;

final class HtmlSegments {
	private const BLOCKS = array( 'p', 'div', 'li', 'ol', 'ul', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'body', 'footer', 'article', 'main', 'section', 'figure', 'figcaption', 'blockquote', 'cite', 'tr', 'td', 'th', 'table', 'tbody', 'thead', 'tfoot', 'form', 'label' );

	private const SKIP = array( 'script', 'style', 'textarea', 'title', 'noscript', 'template' );

	private const VOID = array( 'area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'source', 'track', 'wbr' );

	private const FILLER = " \t\n\r\0\x0B\xA0.,/`~!@#\$€£%^&*():;-_=+[]{}\\|?<>1234567890'\"";

	public static function key( string $text ): string {
		$t = self::strip_markers( $text );
		$t = html_entity_decode( html_entity_decode( $t, ENT_QUOTES | ENT_HTML5, 'UTF-8' ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$t = strtr(
			$t,
			array(
				"\u{00A0}" => ' ',
				"\u{2009}" => ' ',
				"\u{202F}" => ' ',
				"\u{2018}" => "'",
				"\u{2019}" => "'",
				"\u{201A}" => "'",
				"\u{2032}" => "'",
				"\u{201C}" => '"',
				"\u{201D}" => '"',
				"\u{201E}" => '"',
				"\u{2033}" => '"',
				"\u{00AB}" => '"',
				"\u{00BB}" => '"',
				"\u{2013}" => '-',
				"\u{2014}" => '-',
				"\u{2026}" => '...',
				"\u{00D7}" => 'x',
			)
		);
		if ( class_exists( \Normalizer::class ) ) {
			$t = (string) \Normalizer::normalize( $t, \Normalizer::FORM_C );
		}
		$t = (string) preg_replace( '/\s*(<[^>]+>)\s*/u', '$1', $t );
		return trim( (string) preg_replace( '/\s+/u', ' ', $t ) );
	}

	public static function strip_markers( string $text ): string {
		if ( ! str_contains( $text, 'trp' ) && ! str_contains( $text, 'translate-press' ) ) {
			return $text;
		}
		$t = (string) preg_replace( '/#!trpst#.*?#!trpen#/s', '', $text );
		$t = (string) preg_replace( '/<\/?(?:trp-[a-z-]+|translate-press)\b[^>]*>/i', '', $t );
		$t = (string) preg_replace( '/\s+data-(?:trp[a-z0-9-]*|no-translation[a-z0-9-]*)(?:="[^"]*")?/i', '', $t );
		return str_replace( '#TRPLINKPROCESSED', '', $t );
	}

	/** @return array{segments: array<int, array{0:int,1:int,2:string,3:string}>, blocks: array<int, array{0:int,1:int,2:string,3:string}>} */
	public static function parse( string $html ): array {
		$segments   = array();
		$blocks     = array();
		$stack      = array();
		$skip       = 0;
		$split_rows = ! str_contains( $html, '<!-- wp:' );
		$parts      = preg_split( '/(<!--.*?-->|<![^>]*>|<\/?[a-zA-Z][^>]*>)/s', $html, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_OFFSET_CAPTURE | PREG_SPLIT_NO_EMPTY );

		foreach ( (array) $parts as [ $str, $off ] ) {
			if ( '<' === $str[0] && preg_match( '/^<(\/?)([a-zA-Z][a-zA-Z0-9:-]*)/', $str, $m ) ) {
				$name = strtolower( $m[2] );
				if ( '/' === $m[1] ) {
					for ( $i = count( $stack ) - 1; $i >= 0; $i-- ) {
						if ( $stack[ $i ][0] === $name ) {
							while ( count( $stack ) > $i ) {
								$el = array_pop( $stack );
								if ( $el[3] ) {
									--$skip;
								}
								if ( $el[2] && $el[0] === $name ) {
									$block = self::block( $html, (int) $el[1], (int) $off - (int) $el[1] );
									if ( null !== $block ) {
										$blocks[] = $block;
									}
								}
							}
							break;
						}
					}
					continue;
				}
				if ( in_array( $name, self::VOID, true ) || str_ends_with( $str, '/>' ) ) {
					continue;
				}
				$skips = in_array( $name, self::SKIP, true ) || (bool) preg_match( '/\sdata-no-translation\b|\stranslate="no"/i', $str );
				if ( $skips ) {
					++$skip;
				}
				$stack[] = array( $name, $off + strlen( $str ), in_array( $name, self::BLOCKS, true ), $skips );
				continue;
			}
			if ( '<' === $str[0] && ( str_starts_with( $str, '<!' ) ) ) {
				continue;
			}
			if ( $skip > 0 ) {
				continue;
			}
			$pieces = $split_rows ? preg_split( '/\R/', $str, -1, PREG_SPLIT_OFFSET_CAPTURE ) : array( array( $str, 0 ) );
			foreach ( (array) $pieces as [ $piece, $poff ] ) {
				$seg = self::trim_span( $piece );
				if ( null === $seg ) {
					continue;
				}
				$raw        = substr( $piece, $seg[0], $seg[1] );
				$segments[] = array( $off + $poff + $seg[0], $seg[1], $raw, self::key( $raw ) );
			}
		}
		return array(
			'segments' => $segments,
			'blocks'   => $blocks,
		);
	}

	/**
	 * @param array{segments: array<int, array{0:int,1:int,2:string,3:string}>, blocks: array<int, array{0:int,1:int,2:string,3:string}>} $parsed
	 * @param callable(string, string):?string $lookup
	 * @param callable(string):?string $block_lookup
	 * @return array{html:?string, found:string[], missing:string[]}
	 */
	public static function assemble( string $html, array $parsed, callable $lookup, callable $block_lookup ): array {
		$replace = array();
		$found   = array();
		$missing = array();

		$blocks = $parsed['blocks'];
		usort( $blocks, static fn( $a, $b ) => $a[0] <=> $b[0] ?: $b[1] <=> $a[1] );
		$covered = array();
		foreach ( $blocks as $b ) {
			foreach ( $covered as $c ) {
				if ( $b[0] >= $c[0] && $b[0] + $b[1] <= $c[0] + $c[1] ) {
					continue 2;
				}
			}
			$t = $block_lookup( $b[3] );
			if ( null !== $t ) {
				$covered[] = $b;
				$replace[] = array( $b[0], $b[1], $t );
				$found[]   = $b[3];
			}
		}

		foreach ( $parsed['segments'] as $s ) {
			foreach ( $covered as $c ) {
				if ( $s[0] >= $c[0] && $s[0] + $s[1] <= $c[0] + $c[1] ) {
					continue 2;
				}
			}
			$t = $lookup( $s[3], $s[2] );
			if ( null === $t ) {
				$missing[] = $s[3];
				continue;
			}
			$replace[] = array( $s[0], $s[1], $t );
			$found[]   = $s[3];
		}

		if ( $missing || ! $replace ) {
			return array(
				'html'    => null,
				'found'   => $found,
				'missing' => $missing,
			);
		}
		usort( $replace, static fn( $a, $b ) => $b[0] <=> $a[0] );
		$out = $html;
		foreach ( $replace as [ $start, $len, $text ] ) {
			$out = substr_replace( $out, $text, $start, $len );
		}
		return array(
			'html'    => $out,
			'found'   => $found,
			'missing' => array(),
		);
	}

	/** @return array{0:int,1:int}|null */
	private static function trim_span( string $piece ): ?array {
		$start = 0;
		$end   = strlen( $piece );
		do {
			$changed = false;
			while ( $start < $end && str_contains( " \t\n\r\0\x0B", $piece[ $start ] ) ) {
				++$start;
				$changed = true;
			}
			while ( $end > $start && str_contains( " \t\n\r\0\x0B", $piece[ $end - 1 ] ) ) {
				--$end;
				$changed = true;
			}
			foreach ( array( "\xc2\xa0", '&nbsp;' ) as $p ) {
				$l = strlen( $p );
				if ( $end - $start >= $l && substr( $piece, $start, $l ) === $p ) {
					$start  += $l;
					$changed = true;
				}
				if ( $end - $start >= $l && substr( $piece, $end - $l, $l ) === $p ) {
					$end    -= $l;
					$changed = true;
				}
			}
		} while ( $changed && $start < $end );
		if ( $start >= $end ) {
			return null;
		}
		$text = substr( $piece, $start, $end - $start );
		if ( '' === trim( html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' ), self::FILLER ) ) {
			return null;
		}
		return array( $start, $end - $start );
	}

	/** @return array{0:int,1:int,2:string,3:string}|null */
	private static function block( string $html, int $start, int $len ): ?array {
		if ( $len <= 0 ) {
			return null;
		}
		$inner = substr( $html, $start, $len );
		if ( ! str_contains( $inner, '<' ) ) {
			return null;
		}
		$seg = self::trim_span( $inner );
		if ( null === $seg ) {
			return null;
		}
		$raw = substr( $inner, $seg[0], $seg[1] );
		return array( $start + $seg[0], $seg[1], $raw, self::key( $raw ) );
	}
}
