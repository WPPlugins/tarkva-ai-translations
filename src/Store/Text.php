<?php

namespace TarkvaAit\Store;

defined( 'ABSPATH' ) || exit;

final class Text {

	public const FORMAT_PLAIN  = 1;
	public const FORMAT_HTML   = 2;
	public const FORMAT_PRINTF = 3;
	public const FORMAT_JSON   = 4;

	private const NUMBER = '/(?<![\p{L}\p{N}#%$])\d{1,3}(?:[ ,.\x{00A0}\x{202F}]\d{3})+(?!\d)(?:[.,]\d+)?|(?<![\p{L}\p{N}#%$])\d+(?:[.,]\d+)?/u';

	private const MAX_NUMBERS = 6;

	/** @return array{0: string, 1: string[]}|null */
	public static function number_shape( string $text ): ?array {
		if ( ! preg_match( '/\d/', $text ) || ! preg_match_all( self::NUMBER, $text, $found ) || count( $found[0] ) > self::MAX_NUMBERS ) {
			return null;
		}
		$words = (string) preg_replace( self::NUMBER, '#', $text );
		return preg_match( '/\p{L}{3}/u', $words ) ? array( $words, $found[0] ) : null;
	}

	public static function shape_hash( string $words, int $format, int $lang_id ): string {
		return hash( 'xxh128', $format . "\0" . $lang_id . "\0" . $words, true );
	}

	/**
	 * @param string[] $old
	 * @param string[] $new
	 */
	public static function swap_numbers( string $translation, array $old, array $new ): ?string {
		if ( ! preg_match_all( self::NUMBER, $translation, $found, PREG_OFFSET_CAPTURE ) || count( $found[0] ) !== count( $old ) || count( $old ) !== count( $new ) ) {
			return null;
		}
		$digits = static fn( string $n ): string => (string) preg_replace( '/\D/', '', $n );
		$free   = $found[0];
		$edits  = array();
		foreach ( $old as $i => $number ) {
			$match = null;
			foreach ( $free as $k => $token ) {
				if ( $digits( $token[0] ) === $digits( $number ) ) {
					$match = $k;
					break;
				}
			}
			if ( null === $match ) {
				return null;
			}
			[ $token, $offset ] = $free[ $match ];
			unset( $free[ $match ] );
			if ( $number !== $new[ $i ] ) {
				$edits[ (int) $offset ] = array( strlen( $token ), self::number_like( $token, $new[ $i ] ) );
			}
		}
		krsort( $edits );
		foreach ( $edits as $offset => [ $length, $text ] ) {
			$translation = substr_replace( $translation, $text, $offset, $length );
		}
		return $translation;
	}

	private static function number_like( string $token, string $number ): string {
		if ( preg_match( '/^(.*\d)([.,])(\d{1,2})$/', $number, $new ) ) {
			$old = preg_match( '/^(.*\d)([.,])\d{1,2}$/', $token, $t ) ? $t : array( '', $token, $new[2] );
			return self::number_like( $old[1], $new[1] ) . $old[2] . $new[3];
		}
		if ( ! ctype_digit( str_replace( array( ',', '.', ' ' ), '', $number ) ) || str_contains( rtrim( $number, '0123456789' ), '.' ) && 3 !== strlen( (string) strrchr( $number, '.' ) ) - 1 ) {
			return $number;
		}
		$plain = (string) preg_replace( '/\D/', '', $number );
		if ( ! preg_match( '/\d(\D+)\d{3}$/u', $token, $sep ) ) {
			return strlen( $plain ) > 3 && strlen( preg_replace( '/\D/', '', $token ) ) <= 3 ? $number : $plain;
		}
		return (string) preg_replace( '/\B(?=(\d{3})+$)/', str_replace( array( '\\', '$' ), array( '\\\\', '\\$' ), $sep[1] ), $plain );
	}

	public static function printf_safe( string $original, string $translation ): bool {
		$code = '/%(?:\d+\$)?[-+0]*\d*(?:\.\d+)?[bcdeEfFgGosuxX]/';
		$from = str_replace( '%%', '', $original );
		if ( ! str_contains( $translation, '%' ) || ! preg_match( $code, $from ) ) {
			return true;
		}
		$to = str_replace( '%%', '', $translation );
		return preg_match_all( $code, $to ) <= preg_match_all( $code, $from ) && ! str_contains( (string) preg_replace( $code, '', $to ), '%' );
	}

	public const COPY_THROUGH = '/^[\d\s.,x×*\/+\-%()]*$/iu';

	public static function normalize( string $text, int $format ): string {
		$t = str_replace( array( "\r\n", "\r" ), "\n", $text );
		$t = trim( $t );
		if ( self::FORMAT_PLAIN === $format || self::FORMAT_PRINTF === $format ) {
			$t = (string) preg_replace( '/[ \t]+/u', ' ', $t );
		}
		return $t;
	}

	private const MAX_SPELLINGS = 120;

	private const CODES = array(
		'&#8216;' => "\u{2018}",
		'&#8217;' => "\u{2019}",
		'&#8218;' => "\u{201A}",
		'&#8220;' => "\u{201C}",
		'&#8221;' => "\u{201D}",
		'&#8222;' => "\u{201E}",
		'&#171;'  => "\u{00AB}",
		'&#187;'  => "\u{00BB}",
		'&#8211;' => "\u{2013}",
		'&#8212;' => "\u{2014}",
		'&#8230;' => "\u{2026}",
	);

	private const NAMED = array(
		'&lsquo;'  => "\u{2018}",
		'&rsquo;'  => "\u{2019}",
		'&sbquo;'  => "\u{201A}",
		'&ldquo;'  => "\u{201C}",
		'&rdquo;'  => "\u{201D}",
		'&bdquo;'  => "\u{201E}",
		'&laquo;'  => "\u{00AB}",
		'&raquo;'  => "\u{00BB}",
		'&ndash;'  => "\u{2013}",
		'&mdash;'  => "\u{2014}",
		'&hellip;' => "\u{2026}",
		'&quot;'   => '"',
		'&#039;'   => "'",
		'&#39;'    => "'",
	);

	private const STRAIGHT = array(
		"\u{2018}"   => "'",
		"\u{2019}"   => "'",
		"\u{201A}"   => "'",
		"\u{201C}"   => '"',
		"\u{201D}"   => '"',
		"\u{201E}"   => '"',
		"\u{00AB}"   => '"',
		"\u{00BB}"   => '"',
		"\u{2026}"   => '...',
		" \u{2013} " => ' - ',
		" \u{2014} " => ' - ',
	);

	/** @return string[] */
	public static function spellings( string $text ): array {
		$plain = strtr( strtr( $text, self::CODES + self::NAMED ), self::STRAIGHT );
		$kinds = array(
			'/"([^"<>]*)"/u'              => array( '"$1"', '&quot;$1&quot;', "\u{201C}\$1\u{201D}", '&#8220;$1&#8221;', "\u{201E}\$1\u{201C}", '&#8222;$1&#8220;', "\u{00AB}\$1\u{00BB}", '&#171;$1&#187;' ),
			"/(?<=\\p{L})'(?=\\p{L})/u"   => array( "'", '&#039;', "\u{2019}", '&#8217;' ),
			'/(?<=\s)-(?=\s)/u'           => array( '-', "\u{2013}", '&#8211;', "\u{2014}", '&#8212;' ),
			'/\.\.\./u'                   => array( '...', "\u{2026}", '&#8230;' ),
		);
		$forms = array( $plain );
		foreach ( $kinds as $pattern => $choices ) {
			if ( ! preg_match( $pattern, $plain ) ) {
				continue;
			}
			$next = array();
			foreach ( $forms as $form ) {
				foreach ( $choices as $choice ) {
					$next[] = (string) preg_replace( $pattern, $choice, $form );
				}
			}
			$forms = array_slice( array_values( array_unique( $next ) ), 0, self::MAX_SPELLINGS );
		}
		return array_values( array_diff( array_unique( $forms ), array( $text, '' ) ) );
	}

	public static function format_of( string $text ): int {
		return preg_match( '#</?[a-z][a-z0-9-]*(?:\s[^>]*)?/?>#i', $text ) ? self::FORMAT_HTML : self::FORMAT_PLAIN;
	}

	public static function chr( int $code ): string {
		if ( $code < 0 || $code > 0x10FFFF || ( $code >= 0xD800 && $code <= 0xDFFF ) ) {
			return '';
		}
		if ( $code < 0x80 ) {
			return chr( $code );
		}
		if ( $code < 0x800 ) {
			return chr( 0xC0 | ( $code >> 6 ) ) . chr( 0x80 | ( $code & 0x3F ) );
		}
		if ( $code < 0x10000 ) {
			return chr( 0xE0 | ( $code >> 12 ) ) . chr( 0x80 | ( ( $code >> 6 ) & 0x3F ) ) . chr( 0x80 | ( $code & 0x3F ) );
		}
		return chr( 0xF0 | ( $code >> 18 ) ) . chr( 0x80 | ( ( $code >> 12 ) & 0x3F ) ) . chr( 0x80 | ( ( $code >> 6 ) & 0x3F ) ) . chr( 0x80 | ( $code & 0x3F ) );
	}

	public static function hash( string $normalized, int $format, int $lang_id ): string {
		return hash( 'xxh128', $lang_id . '|' . $format . '|' . $normalized, true );
	}

	public static function is_translatable( string $normalized ): bool {
		$plain = trim( html_entity_decode( wp_strip_all_tags( $normalized ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		if ( '' !== $plain && str_contains( $plain, '[' ) ) {
			$plain = function_exists( 'strip_shortcodes' ) ? trim( strip_shortcodes( $plain ) ) : $plain;
			$plain = trim( (string) preg_replace( '/\[\/?[a-z][a-z0-9_]*(?:-[a-z0-9_]+)+(?:\s[^\]]*)?\]|\[[a-z][a-z0-9_-]*\s+[^\]]*=[^\]]*\]|\[\/?[a-z][a-z0-9]*_[a-z0-9_]*\]/', '', $plain ) );
		}
		if ( '' === $plain || ! preg_match( '/\p{L}/u', $plain ) ) {
			return false;
		}
		if ( null !== \TarkvaAit\Import\JunkFilter::shared()->check_source( $normalized ) ) {
			return false;
		}
		$pattern = (string) apply_filters( 'tarkva_ait_copy_through_pattern', self::COPY_THROUGH );
		return ! preg_match( $pattern, $plain );
	}
}
