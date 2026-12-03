<?php

namespace TarkvaAit\Import;

defined( 'ABSPATH' ) || exit;

final class JunkFilter {
	public const VERSION = 7;

	public const REASON_URL             = 'url';
	public const REASON_IMAGE           = 'image_filename';
	public const REASON_PAGINATION      = 'pagination';
	public const REASON_PERCENT_ENCODED = 'percent_encoded';
	public const REASON_EMAIL           = 'email';
	public const REASON_SQL_PROBE       = 'sql_probe';
	public const REASON_MOJIBAKE        = 'mojibake';
	public const REASON_RAW_TAG         = 'raw_tag';
	public const REASON_NO_LETTERS      = 'no_letters';
	public const REASON_TOKEN           = 'token';
	public const REASON_IDENTIFIER      = 'identifier';
	public const REASON_TEMPLATE        = 'template_tags';
	public const REASON_QUANTITY        = 'quantity';
	public const REASON_WRONG_LANGUAGE  = 'wrong_language';
	public const REASON_SAME            = 'same_as_original';
	public const REASON_CODE            = 'code';
	public const REASON_CSS             = 'css';
	public const REASON_CURRENCY        = 'currency_code';
	public const REASON_FAILED_MT       = 'failed_mt';
	public const REASON_SCRIPT_MISMATCH = 'script_mismatch';
	public const REASON_EXTRA           = 'extra_rule';

	private const ALPHABET_SCRIPTS = array(
		'latin'              => array( 'Latin' ),
		'cyrillic'           => array( 'Cyrillic' ),
		'greek'              => array( 'Greek' ),
		'arabic'             => array( 'Arabic' ),
		'persian'            => array( 'Arabic' ),
		'balochi'            => array( 'Arabic' ),
		'sorani'             => array( 'Arabic' ),
		'saraiki'            => array( 'Arabic' ),
		'shahmukhi'          => array( 'Arabic' ),
		'pashto'             => array( 'Arabic' ),
		'uyghur'             => array( 'Arabic' ),
		'hebrew'             => array( 'Hebrew' ),
		'armenian'           => array( 'Armenian' ),
		'georgian'           => array( 'Georgian' ),
		'geez'               => array( 'Ethiopic' ),
		'assamese'           => array( 'Bengali' ),
		'bengali'            => array( 'Bengali' ),
		'devanagari'         => array( 'Devanagari' ),
		'brahmic'            => array( 'Devanagari' ),
		'tibetan'            => array( 'Tibetan' ),
		'thaana'             => array( 'Thaana' ),
		'gujarati'           => array( 'Gujarati' ),
		'gurmukhi'           => array( 'Gurmukhi' ),
		'kannada'            => array( 'Kannada' ),
		'malayalam'          => array( 'Malayalam' ),
		'odia'               => array( 'Oriya' ),
		'tamil'              => array( 'Tamil' ),
		'telugu'             => array( 'Telugu' ),
		'sinhala'            => array( 'Sinhala' ),
		'thai'               => array( 'Thai' ),
		'lao'                => array( 'Lao' ),
		'khmer'              => array( 'Khmer' ),
		'burmese'            => array( 'Myanmar' ),
		'syriac'             => array( 'Syriac' ),
		'nko'                => array( 'Nko' ),
		'tifinagh'           => array( 'Tifinagh' ),
		'kanji'              => array( 'Han', 'Hiragana', 'Katakana' ),
		'hangul'             => array( 'Hangul', 'Han' ),
		'simplified-chinese' => array( 'Han' ),
		'hanyu'              => array( 'Han' ),
	);

	private const COMMON_WORDS = array(
		'en' => array( 'the', 'and', 'with', 'for', 'your', 'you', 'this', 'that', 'are', 'from', 'have', 'our', 'will', 'can', 'not' ),
		'et' => array( 'ja', 'on', 'ei', 'see', 'kui', 'oma', 'mis', 'või', 'ning', 'ka', 'kas', 'sinu', 'teie', 'meie', 'selle', 'saab', 'et' ),
		'fi' => array( 'ja', 'on', 'ei', 'tämä', 'sinun', 'että', 'kanssa', 'olet', 'myös', 'tai', 'voit', 'kun', 'jos', 'sekä' ),
		'de' => array( 'der', 'die', 'und', 'das', 'ist', 'nicht', 'mit', 'für', 'sie', 'auf', 'ein', 'eine', 'wir', 'ihre', 'den' ),
		'fr' => array( 'le', 'la', 'les', 'des', 'est', 'pour', 'avec', 'vous', 'nous', 'une', 'dans', 'sur', 'votre', 'et', 'du' ),
		'es' => array( 'el', 'los', 'las', 'para', 'con', 'una', 'del', 'que', 'por', 'sus', 'nuestro', 'es', 'y', 'en', 'su' ),
		'it' => array( 'il', 'gli', 'per', 'con', 'una', 'che', 'della', 'sono', 'del', 'nel', 'tuo', 'vostro', 'di', 'e', 'la' ),
		'pt' => array( 'o', 'os', 'as', 'para', 'com', 'uma', 'que', 'por', 'seu', 'sua', 'nosso', 'não', 'em', 'do', 'da' ),
		'nl' => array( 'de', 'het', 'een', 'en', 'van', 'voor', 'met', 'niet', 'zijn', 'wij', 'uw', 'op', 'je', 'dat' ),
		'sv' => array( 'och', 'att', 'det', 'som', 'för', 'med', 'inte', 'är', 'din', 'vi', 'på', 'en', 'av' ),
		'pl' => array( 'i', 'w', 'na', 'się', 'nie', 'jest', 'dla', 'oraz', 'z', 'do', 'to', 'twój', 'nasz' ),
		'lt' => array( 'ir', 'yra', 'su', 'kad', 'jūsų', 'mūsų', 'į', 'iš', 'bet', 'nes', 'šis' ),
		'lv' => array( 'un', 'ir', 'ar', 'kas', 'jūsu', 'mūsu', 'lai', 'bet', 'uz', 'no', 'šis', 'ja', 'ka', 'kā', 'vai', 'arī', 'par' ),
	);

	private const COUNTED_SCRIPTS = array( 'Latin', 'Cyrillic', 'Greek', 'Arabic', 'Hebrew', 'Armenian', 'Georgian', 'Ethiopic', 'Bengali', 'Devanagari', 'Tibetan', 'Thaana', 'Gujarati', 'Gurmukhi', 'Kannada', 'Malayalam', 'Oriya', 'Tamil', 'Telugu', 'Sinhala', 'Thai', 'Lao', 'Khmer', 'Myanmar', 'Syriac', 'Nko', 'Tifinagh', 'Han', 'Hiragana', 'Katakana', 'Hangul' );

	private const QUANTITY = \TarkvaAit\Store\Text::COPY_THROUGH;

	private const CURRENCIES = 'AED AFN AMD ANG AOA ARS AUD AWG AZN BBD BDT BGN BHD BIF BMD BND BOB BRL BSD BTN BWP BYN BZD CAD CDF CHF CLP CNY COP CRC CVE CZK DJF DKK DOP DZD EGP ERN ETB EUR FJD FKP GBP GEL GHS GIP GMD GNF GTQ GYD HKD HNL HTG HUF IDR ILS INR IQD IRR ISK JMD JOD JPY KES KGS KHR KMF KPW KRW KWD KYD KZT LAK LBP LKR LRD LSL LYD MDL MGA MKD MMK MNT MOP MRU MUR MVR MWK MXN MYR MZN NAD NGN NIO NOK NPR NZD OMR PAB PGK PHP PKR PLN PYG QAR RON RSD RUB RWF SAR SBD SCR SDG SEK SGD SHP SLE SRD SSP STN SVC SYP SZL THB TJS TMT TND TTD TWD TZS UAH UGX USD UYU UZS VES VND VUV WST XAF XCD XOF XPF YER ZAR ZMW ZWL';

	private const CSS = '/^\s*\/\*|\{\s*(?:\/\*|-{0,2}[a-z][a-z-]*\s*:[^;{}]*;)|^\s*[.#@][\w-][^{}]*\{\s*-{0,2}[a-z][a-z-]*\s*:/i';

	/** @param array<string, string> $extra */
	public function __construct( private readonly array $extra = array() ) {}

	private static ?self $shared = null;

	public static function shared(): self {
		return self::$shared ??= new self( (array) apply_filters( 'tarkva_ait_junk_rules', array() ) );
	}

	public function check_source( string $text ): ?string {
		$raw = trim( $text );
		if ( '' === $raw ) {
			return self::REASON_NO_LETTERS;
		}
		if ( preg_match( '/^(\s*<[^>]*>\s*)+$/s', $raw ) ) {
			return self::REASON_RAW_TAG;
		}
		if ( str_contains( $raw, '#!trpst#' ) || str_contains( $raw, '#!trpen#' ) ) {
			return self::REASON_CODE;
		}
		$plain = self::plain( $raw );
		if ( self::is_mojibake( $raw ) ) {
			return self::REASON_MOJIBAKE;
		}
		if ( ! str_contains( $raw, '<' ) && preg_match( self::CSS, $raw ) ) {
			return self::REASON_CSS;
		}
		if ( preg_match( '#^(?:https?:)?//\S+$#i', $plain ) || preg_match( '#^www\.[^\s.]+\.\S+$#i', $plain ) ) {
			return self::REASON_URL;
		}
		if ( preg_match( '/^\S+\.(?:jpe?g|png|gif|webp|svg|avif|bmp|ico|tiff?|heic)(?:\?\S*)?$/i', $plain ) ) {
			return self::REASON_IMAGE;
		}
		if ( preg_match( '#^(?:\S*/)?page/\d+/?$#i', $plain ) || preg_match( '/^\S*[?&](?:paged|page|cpage|product-page)=\d+\S*$/i', $plain ) ) {
			return self::REASON_PAGINATION;
		}
		if ( preg_match_all( '/%[0-9a-f]{2}/i', $plain ) >= 5 || preg_match( '/%[0-9a-f]{2}\s*%[0-9a-f]{2}/i', $plain ) ) {
			return self::REASON_PERCENT_ENCODED;
		}
		if ( preg_match( '/^[^\s@<>]+@[^\s@<>]+\.[a-z]{2,}$/i', $plain ) ) {
			return self::REASON_EMAIL;
		}
		if ( self::is_sql_probe( $plain ) ) {
			return self::REASON_SQL_PROBE;
		}
		if ( ! preg_match( '/\p{L}/u', $plain ) ) {
			return self::REASON_NO_LETTERS;
		}
		if ( self::is_token( $plain ) ) {
			return self::REASON_TOKEN;
		}
		if ( self::is_identifier( $plain ) ) {
			return self::REASON_IDENTIFIER;
		}
		if ( preg_match( '/^(?=.*(?:#[a-z][a-z0-9]*_|%|\{))(?:\s*(?:#[a-z][a-z0-9_]*|%%?[a-z][a-z0-9_]*%%?|\{\{?[a-z][a-z0-9_]*\}\}?|[|\-–—·•:\/>»]))+\s*$/iu', $plain ) ) {
			return self::REASON_TEMPLATE;
		}
		if ( preg_match( self::QUANTITY, $plain ) ) {
			return self::REASON_QUANTITY;
		}
		if ( preg_match( '/^(?=[A-Z0-9._\/-]*\d)[A-Z0-9]+(?:[-_.\/][A-Z0-9]+)+$/', $plain ) ) {
			return self::REASON_CODE;
		}
		if ( preg_match( '/^([A-Z]{3})(?:\s*[(\-–]?\s*[^\p{L}\p{N}\s]{1,3}\s*\)?)?$/u', $plain, $m ) && str_contains( ' ' . self::CURRENCIES . ' ', ' ' . $m[1] . ' ' ) ) {
			return self::REASON_CURRENCY;
		}
		foreach ( $this->extra as $reason => $pattern ) {
			if ( @preg_match( $pattern, $plain ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors -- third-party patterns
				return self::REASON_EXTRA . ':' . $reason;
			}
		}
		return null;
	}

	public function check_translation( string $translation, string $alphabet = 'latin', string $locale = '', ?string $original = null ): ?string {
		if ( preg_match( '/__[A-Z]+_FAILED__/i', $translation ) || ( null !== $original && self::leftover_placeholder( $original, $translation ) ) ) {
			return self::REASON_FAILED_MT;
		}
		if ( self::is_mojibake( $translation ) ) {
			return self::REASON_MOJIBAKE;
		}
		if ( ! self::script_matches( $translation, $alphabet ) ) {
			return self::REASON_SCRIPT_MISMATCH;
		}
		if ( '' !== $locale && self::wrong_language( $translation, $locale, $alphabet ) ) {
			return self::REASON_WRONG_LANGUAGE;
		}
		return null;
	}

	public function check( string $original, string $translation, string $alphabet = 'latin', string $locale = '' ): ?string {
		return $this->check_source( $original ) ?? $this->check_translation( $translation, $alphabet, $locale, $original );
	}

	public static function is_identifier( string $text ): bool {
		return (bool) preg_match( '/^[a-z][a-z0-9]*(?:_[a-z0-9]+)+$/', $text );
	}

	public static function leftover_placeholder( string $original, string $translation ): bool {
		preg_match_all( '/1TP\d{1,4}T?|(?<![\p{L}\p{N}])TP\d{1,4}T|\(ct\)/u', $translation, $m );
		foreach ( $m[0] as $token ) {
			if ( ! str_contains( $original, $token ) ) {
				return true;
			}
		}
		if ( ! preg_match( '/\p{L}ct(?:s|ed|ing)?(?!\p{L})/iu', $original ) ) {
			return false;
		}
		$lower = mb_strtolower( $original );
		preg_match_all( '/\p{L}+ct(?!\p{L})/u', $translation, $m );
		foreach ( $m[0] as $word ) {
			if ( ! preg_match( '/(?<!\p{L})' . preg_quote( mb_strtolower( $word ), '/' ) . '(?!\p{L})/u', $lower ) ) {
				return true;
			}
		}
		return false;
	}

	public static function same_as_original( string $original, string $translation, string $source_locale, string $target_locale ): bool {
		$primary = static fn( string $l ): string => strtolower( (string) strtok( $l, '_-' ) );
		if ( '' === $source_locale || $primary( $source_locale ) === $primary( $target_locale ) ) {
			return false;
		}
		$text = trim( self::plain( $translation ) );
		return $text === trim( self::plain( $original ) ) && 1 < count( preg_split( '/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY ) ?: array() ) && (bool) preg_match( '/\p{Ll}{3}/u', $text );
	}

	public static function wrong_language( string $text, string $locale, string $alphabet = 'latin' ): bool {
		$plain  = self::plain( $text );
		$words  = preg_split( '/[^\p{L}\p{M}\']+/u', mb_strtolower( $plain ), -1, PREG_SPLIT_NO_EMPTY ) ?: array();
		$counts = self::script_counts( $plain );
		if ( count( $words ) < 4 ) {
			return false;
		}
		if ( 'latin' !== $alphabet && isset( self::ALPHABET_SCRIPTS[ $alphabet ] ) && ( $counts['Latin'] ?? 0 ) > 0 ) {
			$own = 0;
			foreach ( self::ALPHABET_SCRIPTS[ $alphabet ] as $script ) {
				$own += 'Latin' === $script ? 0 : (int) ( $counts[ $script ] ?? 0 );
			}
			if ( 0 === $own ) {
				return true;
			}
		}
		if ( count( $words ) < 5 || ! preg_match( '/\p{Latin}/u', $plain ) ) {
			return false;
		}
		$target = strtolower( (string) strtok( $locale, '_-' ) );
		$hits   = array();
		foreach ( self::COMMON_WORDS as $language => $common ) {
			$hits[ $language ] = count( array_intersect( array_unique( $words ), $common ) );
		}
		arsort( $hits );
		$best = (string) array_key_first( $hits );
		$top  = (int) $hits[ $best ];
		if ( $best === $target ) {
			return false;
		}
		if ( ! isset( $hits[ $target ] ) ) {
			return false;
		}
		return $top >= 3 && $top >= 2 * $hits[ $target ] + 1;
	}

	public static function script_matches( string $text, string $alphabet = 'latin' ): bool {
		$alphabet = '' === $alphabet ? 'latin' : $alphabet;
		if ( ! isset( self::ALPHABET_SCRIPTS[ $alphabet ] ) ) {
			return true;
		}
		$allowed = array_unique( array_merge( self::ALPHABET_SCRIPTS[ $alphabet ], array( 'Latin' ) ) );
		$counts  = self::script_counts( self::plain( $text ) );
		$total   = array_sum( $counts );
		if ( $total < 2 ) {
			return true;
		}
		$foreign = 0;
		foreach ( $counts as $script => $n ) {
			if ( ! in_array( $script, $allowed, true ) ) {
				$foreign += $n;
			}
		}
		return ! ( $foreign >= 2 && $foreign * 2 > $total );
	}

	/** @return array<string, int> */
	public static function script_counts( string $text ): array {
		$out = array();
		foreach ( self::COUNTED_SCRIPTS as $script ) {
			$n = preg_match_all( '/\p{' . $script . '}/u', $text );
			if ( $n ) {
				$out[ $script ] = (int) $n;
			}
		}
		arsort( $out );
		return $out;
	}

	public static function dominant_script( string $text ): string {
		$counts = self::script_counts( self::plain( $text ) );
		return (string) array_key_first( $counts );
	}

	public static function is_mojibake( string $text ): bool {
		return (bool) preg_match( '/[ÂÃÄÅÐÑ][\x{80}-\x{BF}]|[ÂÃÐÑâ][\x{152}\x{153}\x{160}\x{161}\x{178}\x{17D}\x{17E}\x{192}\x{2C6}\x{2DC}\x{2013}\x{2014}\x{2018}-\x{201E}\x{2020}-\x{2022}\x{2026}\x{2030}\x{2039}\x{203A}\x{20AC}\x{2122}]/u', $text )
			|| str_contains( $text, "\u{FFFD}" );
	}

	private static function is_sql_probe( string $plain ): bool {
		return (bool) preg_match( '/@@[a-z_]+/i', $plain )
			|| (bool) preg_match( '/\bSELECT\s.+\sFROM\s|\bINSERT\s+INTO\s|\bDELETE\s+FROM\s|\bselect\s+\*\s+from\s/', $plain )
			|| (bool) preg_match( "/['\"]\\s*(?:or|and)\\s+['\"]?\\w+['\"]?\\s*=\\s*['\"]?\\w+/i", $plain )
			|| (bool) preg_match( '/\bunion\s+(?:all\s+)?select\b|\b(?:sleep|benchmark|pg_sleep)\s*\(\s*\d|\bwaitfor\s+delay\b|\bdrop\s+table\b|\binformation_schema\b|\bload_file\s*\(/i', $plain );
	}

	private static function is_token( string $plain ): bool {
		if ( preg_match( '/^[a-z0-9_\-\[\]]+=\S{4,}$/i', $plain ) ) {
			return true;
		}
		if ( preg_match( '/^[0-9a-f]{16,}$/i', $plain ) || preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $plain ) ) {
			return true;
		}
		if ( preg_match( '/^eyJ[\w-]+\.[\w-]+\.[\w-]*$/', $plain ) ) {
			return true;
		}
		return strlen( $plain ) >= 24 && (bool) preg_match( '/^[A-Za-z0-9+\/=_-]+$/', $plain ) && preg_match( '/\d/', $plain ) && preg_match( '/[a-z]/i', $plain );
	}

	public static function plain( string $text ): string {
		$t = (string) preg_replace( '/<(script|style)\b.*?<\/\1>/is', ' ', $text );
		$t = (string) preg_replace( '/<[^>]*>/', ' ', $t );
		$t = html_entity_decode( $t, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$t = str_replace( "\u{00A0}", ' ', $t );
		return trim( (string) preg_replace( '/\s+/u', ' ', $t ) );
	}
}
