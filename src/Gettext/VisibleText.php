<?php

namespace TarkvaAit\Gettext;

defined( 'ABSPATH' ) || exit;

final class VisibleText {
	private const TEMPLATE_TYPE = '#^text/(?:template|html|x-[\w.-]*template)$#i';

	private const NO_SPACES = '/[\p{Han}\p{Hiragana}\p{Katakana}\p{Thai}\p{Lao}\p{Khmer}\p{Myanmar}\p{Tibetan}]/u';

	private const PLACEHOLDER = '/%(?:\d+\$)?[sdfu]/';

	public static function corpus( string $html ): string {
		return self::fold( self::extract( self::without_admin_bar( $html ), 0 ) );
	}

	public static function scripts( string $html ): string {
		preg_match_all( '#<script\b(?![^>]*\bsrc=)[^>]*>(.*?)</script>#is', $html, $found );
		return implode( "\n", $found[1] );
	}

	public static function in_scripts( string $scripts, string $text ): bool {
		$text = trim( $text );
		if ( '' === $text ) {
			return false;
		}
		// phpcs:disable WordPress.WP.AlternativeFunctions.json_encode_json_encode -- this class makes no WordPress calls
		$forms = array( $text, trim( (string) json_encode( $text ), '"' ), trim( (string) json_encode( $text, JSON_UNESCAPED_UNICODE ), '"' ) );
		// phpcs:enable
		foreach ( $forms as $form ) {
			if ( str_contains( $scripts, $form ) ) {
				return true;
			}
		}
		return false;
	}

	public static function without_admin_bar( string $html ): string {
		if ( ! preg_match( '/<div\b[^>]*\bid\s*=\s*["\']wpadminbar["\'][^>]*>/i', $html, $m, PREG_OFFSET_CAPTURE ) ) {
			return $html;
		}
		$start = (int) $m[0][1];
		$pos   = $start + strlen( $m[0][0] );
		$depth = 1;
		while ( $depth > 0 && preg_match( '#<(/?)div\b[^>]*>#i', $html, $t, PREG_OFFSET_CAPTURE, $pos ) ) {
			$depth += '/' === $t[1][0] ? -1 : 1;
			$pos    = (int) $t[0][1] + strlen( $t[0][0] );
		}
		return substr( $html, 0, $start ) . substr( $html, $depth > 0 ? strlen( $html ) : $pos );
	}

	/** @return array<string, int> */
	public static function words( string $corpus ): array {
		return array_flip( preg_split( '/[^\p{L}\p{N}]+/u', $corpus, -1, PREG_SPLIT_NO_EMPTY ) ?: array() );
	}

	/** @param array<string, int> $words */
	public static function contains( string $corpus, array $words, string $text ): bool {
		$readable = (string) preg_replace( '/<[^>]*>/', ' ', $text );
		$parts    = preg_split( self::PLACEHOLDER, $readable ) ?: array( $readable );
		$best        = -1;
		$probe       = '';
		$glued_left  = false;
		$glued_right = false;
		foreach ( $parts as $i => $part ) {
			$folded = self::fold( $part );
			$len    = mb_strlen( trim( $folded ) );
			if ( $len > $best ) {
				$best  = $len;
				$probe = $folded;
				$glued_left  = $i > 0 && '' !== $folded && ! ctype_space( $folded[0] );
				$glued_right = $i < count( $parts ) - 1 && '' !== $folded && ! ctype_space( substr( $folded, -1 ) );
			}
		}
		$probe = trim( (string) preg_replace( '/[ \t\n\r\f\v]++/', ' ', $probe ) );
		if ( mb_strlen( $probe ) < ( preg_match( self::NO_SPACES, $probe ) ? 2 : 3 ) ) {
			return false;
		}
		$probe_words = preg_split( '/[^\p{L}\p{N}]+/u', $probe, -1, PREG_SPLIT_NO_EMPTY ) ?: array();
		if ( $glued_left ) {
			array_shift( $probe_words );
		}
		if ( $glued_right ) {
			array_pop( $probe_words );
		}
		foreach ( $probe_words as $w ) {
			if ( ! isset( $words[ $w ] ) && ! preg_match( self::NO_SPACES, $w ) ) {
				return false;
			}
		}
		if ( ! str_contains( $corpus, $probe ) ) {
			return false;
		}
		$first = mb_substr( $probe, 0, 1 );
		$last  = mb_substr( $probe, -1 );
		$left  = ! $glued_left && self::is_word_char( $first ) ? '(?<![\p{L}\p{N}])' : '';
		$right = ! $glued_right && self::is_word_char( $last ) ? '(?![\p{L}\p{N}])' : '';
		if ( '' === $left && '' === $right ) {
			return true;
		}
		$hit = preg_match( '/' . $left . preg_quote( $probe, '/' ) . $right . '/u', $corpus );
		return false === $hit ? true : 1 === $hit;
	}

	public static function fold( string $text ): string {
		$text = strtr(
			html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
			array(
				"\u{2018}" => "'",
				"\u{2019}" => "'",
				"\u{201C}" => '"',
				"\u{201D}" => '"',
				"\u{2032}" => "'",
				"\u{2033}" => '"',
				"\u{2013}" => '-',
				"\u{2014}" => '-',
				"\u{2026}" => '...',
				"\u{00A0}" => ' ',
				"\u{00D7}" => 'x',
			)
		);
		return (string) preg_replace( '/[ \t\r\f\v]+/', ' ', $text );
	}

	private static function is_word_char( string $char ): bool {
		return (bool) preg_match( '/^[\p{L}\p{N}]$/u', $char ) && ! preg_match( self::NO_SPACES, $char );
	}

	private static function extract( string $html, int $depth ): string {
		$html = preg_replace_callback(
			'#<!--(?:[^-]++|-(?!->))*+(?:-->)?|<style\b[^>]*+>(?:[^<]++|<(?!/style\b))*+(?:</style\s*+>)?|<script\b([^>]*+)>((?:[^<]++|<(?!/script\b))*+)(?:</script\s*+>)?#i',
			static function ( array $m ) use ( $depth ): string {
				if ( null === $m[2] ) {
					return "\n";
				}
				$type = strtolower( trim( self::attributes( (string) $m[1] )['type'] ?? '' ) );
				if ( 'application/ld+json' === $type ) {
					return "\n" . implode( "\n", self::json_strings( json_decode( $m[2], true ) ) ) . "\n";
				}
				if ( $depth < 2 && preg_match( self::TEMPLATE_TYPE, $type ) ) {
					return "\n" . self::extract( $m[2], $depth + 1 ) . "\n";
				}
				return "\n";
			},
			$html,
			-1,
			$count,
			PREG_UNMATCHED_AS_NULL
		);
		if ( null === $html ) {
			return '';
		}
		$read = array();
		if ( preg_match_all( '/\s(?:alt|title|placeholder|label|aria-(?:label|description|placeholder|roledescription|valuetext))\s*+=\s*+(?:"([^"]*+)"|\'([^\']*+)\')/i', $html, $all, PREG_SET_ORDER ) ) {
			foreach ( $all as $a ) {
				$read[] = ( $a[1] ?? '' ) . ( $a[2] ?? '' );
			}
		}
		if ( preg_match_all( '/<(input|meta)\b((?:[^>"\']++|"[^"]*+"|\'[^\']*+\')*+)>/i', $html, $all, PREG_SET_ORDER ) ) {
			foreach ( $all as $a ) {
				$attrs = self::attributes( $a[2] );
				if ( 'input' === strtolower( $a[1] ) ) {
					if ( isset( $attrs['value'] ) && in_array( strtolower( $attrs['type'] ?? '' ), array( 'submit', 'button', 'reset' ), true ) ) {
						$read[] = $attrs['value'];
					}
				} elseif ( isset( $attrs['content'] ) && preg_match( '/(?:^|:)(?:description|title|site_name|alt)$/i', $attrs['name'] ?? $attrs['property'] ?? '' ) ) {
					$read[] = $attrs['content'];
				}
			}
		}
		$text = (string) preg_replace( '/<\/?[a-zA-Z][a-zA-Z0-9:-]*+(?:[^>"\']++|"[^"]*+"|\'[^\']*+\')*+>|<[!?][^>]*+>/', ' ', $html );
		$text = (string) preg_replace( '/[ \t\n\r\f\v]++/', ' ', $text );
		return $text . "\n" . implode( "\n", $read );
	}

	/** @return array<string, string> */
	private static function attributes( string $raw ): array {
		if ( '' === trim( $raw ) || ! preg_match_all( '/([^\s=\/>"\']+)(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+)))?/', $raw, $all, PREG_SET_ORDER ) ) {
			return array();
		}
		$attrs = array();
		foreach ( $all as $a ) {
			$attrs[ strtolower( $a[1] ) ] ??= ( $a[2] ?? '' ) . ( $a[3] ?? '' ) . ( $a[4] ?? '' );
		}
		return $attrs;
	}

	/** @return string[] */
	private static function json_strings( mixed $data ): array {
		if ( is_string( $data ) ) {
			return preg_match( '#^(?:https?:)?//#i', $data ) ? array() : array( $data );
		}
		if ( ! is_array( $data ) ) {
			return array();
		}
		$out = array();
		foreach ( $data as $k => $v ) {
			if ( ! is_string( $k ) || '@' !== ( $k[0] ?? '' ) ) {
				array_push( $out, ...self::json_strings( $v ) );
			}
		}
		return $out;
	}
}
