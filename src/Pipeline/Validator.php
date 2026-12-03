<?php

namespace TarkvaAit\Pipeline;

use TarkvaAit\Language\Catalog;

defined( 'ABSPATH' ) || exit;

final class Validator {

	public const MIN_RATIO = 0.25;
	public const MAX_RATIO = 4.0;

	public const RATIO_MIN_CHARS = 12;

	public const KEEP_WORDS = 12;

	private const REJECTIONS = array( 'Output ', 'Missing placeholders', 'Unknown or duplicated placeholders', 'Do not add format codes', 'Placeholder', 'Keep the name', 'Glossary:' );

	public static function is_rejection( string $error ): bool {
		foreach ( self::REJECTIONS as $start ) {
			if ( str_starts_with( $error, $start ) ) {
				return true;
			}
		}
		return false;
	}

	public const SCRIPT_MIN_SHARE = 0.5;

	private const SCRIPTS = array(
		'latin'              => '\p{Latin}',
		'cyrillic'           => '\p{Cyrillic}',
		'arabic'             => '\p{Arabic}',
		'persian'            => '\p{Arabic}',
		'pashto'             => '\p{Arabic}',
		'sorani'             => '\p{Arabic}',
		'balochi'            => '\p{Arabic}',
		'saraiki'            => '\p{Arabic}',
		'shahmukhi'          => '\p{Arabic}',
		'uyghur'             => '\p{Arabic}',
		'hebrew'             => '\p{Hebrew}',
		'greek'              => '\p{Greek}',
		'armenian'           => '\p{Armenian}',
		'georgian'           => '\p{Georgian}',
		'bengali'            => '\p{Bengali}',
		'assamese'           => '\p{Bengali}',
		'devanagari'         => '\p{Devanagari}',
		'brahmic'            => '\p{Devanagari}',
		'gujarati'           => '\p{Gujarati}',
		'gurmukhi'           => '\p{Gurmukhi}',
		'kannada'            => '\p{Kannada}',
		'khmer'              => '\p{Khmer}',
		'lao'                => '\p{Lao}',
		'malayalam'          => '\p{Malayalam}',
		'burmese'            => '\p{Myanmar}',
		'nko'                => '\p{Nko}',
		'odia'               => '\p{Oriya}',
		'sinhala'            => '\p{Sinhala}',
		'syriac'             => '\p{Syriac}',
		'tamil'              => '\p{Tamil}',
		'telugu'             => '\p{Telugu}',
		'thaana'             => '\p{Thaana}',
		'thai'               => '\p{Thai}',
		'tibetan'            => '\p{Tibetan}',
		'tifinagh'           => '\p{Tifinagh}',
		'geez'               => '\p{Ethiopic}',
		'kanji'              => '\p{Han}\p{Hiragana}\p{Katakana}\x{30FC}',
		'hanyu'              => '\p{Han}',
		'simplified-chinese' => '\p{Han}',
		'hangul'             => '\p{Hangul}\p{Han}',
	);

	private const DENSE = '\p{Han}\p{Hiragana}\p{Katakana}\p{Hangul}';

	/**
	 * @param string $protected_source
	 * @param string $protected_output
	 * @param string $target_locale
	 * @param array<int, array<string, mixed>> $glossary
	 * @param bool $may_keep
	 * @param bool $insisted
	 * @return string[]
	 */
	public static function check( string $protected_source, string $protected_output, string $target_locale, array $glossary = array(), bool $may_keep = false, bool $insisted = false ): array {
		$source = Placeholders::normalize( $protected_source );
		$output = Placeholders::normalize( $protected_output );

		if ( '' === trim( $output ) ) {
			return array( 'Output is empty.' );
		}

		$errors = array_merge(
			self::check_placeholders( $source, $output ),
			self::check_nesting( $output ),
			self::check_raw_tags( $source, $output )
		);

		$src_text = self::plain( $source );
		$out_text = self::plain( $output );

		if ( '' === $out_text && '' !== $src_text && preg_match( '/\p{L}/u', $src_text ) ) {
			$errors[] = 'Output contains no text, only placeholders.';
		}

		$words = (string) preg_replace( '/#[\p{L}\p{N}_]+/u', ' ', $src_text );
		$count = (int) preg_match_all( '/[\p{L}\p{M}]{2,}/u', $words );
		if ( trim( $output ) === trim( $source ) && $count >= 3 && ! ( $may_keep && ( $insisted || $count <= self::KEEP_WORDS ) ) && preg_match_all( '/(?<![\p{L}\p{M}])\p{Ll}{4,}(?![\p{L}\p{M}])/u', $words ) >= 2 ) {
			$errors[] = 'Output is identical to the source; it was not translated.';
		}

		$script = self::check_script( $src_text, $out_text, $target_locale );
		if ( '' !== $script ) {
			$errors[] = $script;
		}

		$ratio = self::check_length( $src_text, $out_text );
		if ( '' !== $ratio ) {
			$errors[] = $ratio;
		}

		$numbers = self::check_numbers( $src_text, $out_text );
		if ( '' !== $numbers ) {
			$errors[] = $numbers;
		}

		return array_merge( $errors, self::check_glossary( $out_text, $glossary, $src_text ) );
	}

	private static function check_numbers( string $src_text, string $out_text ): string {
		$numbers = static function ( string $s ): array {
			preg_match_all( '/\d[\d\s.,\x{00A0}\x{202F}\']*\d|\d/u', $s, $m );
			$out = array();
			foreach ( $m[0] as $n ) {
				foreach ( preg_split( '/[^\d]+/', $n ) ?: array() as $part ) {
					$out[] = $part;
				}
				$out[] = (string) preg_replace( '/\D/', '', $n );
				$out[] = (string) preg_replace( '/\D/', '', (string) preg_replace( '/[.,]\d{1,2}$/', '', $n ) );
			}
			return array_unique( array_filter( $out, static fn( string $d ): bool => strlen( $d ) >= 2 ) );
		};
		$have  = array_flip( $numbers( $src_text ) );
		$known = static fn( string $d ): bool => strlen( $d ) < 2 || isset( $have[ $d ] ) || isset( $have[ ltrim( $d, '0' ) ] );
		preg_match_all( '/\d[\d\s.,\x{00A0}\x{202F}\']*\d|\d/u', $out_text, $m );
		foreach ( $m[0] as $group ) {
			$joined = (string) preg_replace( '/\D/', '', $group );
			$whole  = (string) preg_replace( '/\D/', '', (string) preg_replace( '/[.,]\d{1,2}$/', '', $group ) );
			$parts  = preg_split( '/\D+/', $group, -1, PREG_SPLIT_NO_EMPTY ) ?: array();
			if ( ! $known( $joined ) && ! $known( $whole ) && in_array( false, array_map( $known, $parts ), true ) ) {
				return 'Output contains a number that is not in the source: ' . $joined . '. Keep numbers exactly.';
			}
		}
		return '';
	}

	public static function contains_term( string $text, string $term ): bool {
		$hay  = mb_strtolower( $text, 'UTF-8' );
		$term = mb_strtolower( trim( $term ), 'UTF-8' );
		if ( '' === $term ) {
			return true;
		}
		if ( preg_match( '/(?<![\p{L}\p{M}\p{N}])' . preg_quote( $term, '/' ) . '/u', $hay ) ) {
			return true;
		}
		$words = preg_split( '/[^\p{L}\p{M}\p{N}]+/u', $term, -1, PREG_SPLIT_NO_EMPTY );
		if ( ! $words ) {
			return false;
		}
		foreach ( $words as $word ) {
			$prefix = mb_strlen( $word, 'UTF-8' ) > 5 ? mb_substr( $word, 0, 5, 'UTF-8' ) : $word;
			if ( ! preg_match( '/(?<![\p{L}\p{M}\p{N}])' . preg_quote( $prefix, '/' ) . '/u', $hay ) ) {
				return false;
			}
		}
		return true;
	}

	/** @return string[] */
	private static function check_placeholders( string $source, string $output ): array {
		$want = array_count_values( Placeholders::tokens( $source ) );
		$got  = array_count_values( Placeholders::tokens( $output ) );
		$errs = array();

		$missing = array();
		foreach ( $want as $token => $n ) {
			for ( $i = $got[ $token ] ?? 0; $i < $n; $i++ ) {
				$missing[] = $token;
			}
		}
		$extra = array();
		foreach ( $got as $token => $n ) {
			for ( $i = $want[ $token ] ?? 0; $i < $n; $i++ ) {
				$extra[] = $token;
			}
		}
		if ( $missing ) {
			$errs[] = 'Missing placeholders: ' . implode( ' ', $missing ) . '. Keep every placeholder exactly once.';
		}
		if ( $extra ) {
			$errs[] = 'Unknown or duplicated placeholders: ' . implode( ' ', $extra ) . '.';
		}
		$code = '/%(?:\d+\$)?[-+0]*\d*(?:\.\d+)?[bcdeEfFgGosuxX]/';
		if ( preg_match_all( $code, $output ) > preg_match_all( $code, $source ) ) {
			$errs[] = 'Do not add format codes such as %s or %d.';
		}
		return $errs;
	}

	/** @return string[] */
	private static function check_nesting( string $output ): array {
		$stack = array();
		foreach ( Placeholders::tokens( $output ) as $token ) {
			if ( ! preg_match( '~^<(/?)g(\d+)>$~', $token, $m ) ) {
				continue;
			}
			if ( '' === $m[1] ) {
				$stack[] = $m[2];
				continue;
			}
			if ( ! $stack || array_pop( $stack ) !== $m[2] ) {
				return array( 'Placeholder pairs are not nested correctly (closing ' . $token . ').' );
			}
		}
		if ( $stack ) {
			return array( 'Placeholder <g' . end( $stack ) . '> is not closed.' );
		}
		return array();
	}

	/** @return string[] */
	private static function check_raw_tags( string $source, string $output ): array {
		$tags = static function ( string $s ): array {
			$s = (string) preg_replace( Placeholders::TOKEN_PATTERN, '', $s );
			preg_match_all( '~<[!/]?[a-zA-Z][^<>]*>?~', $s, $m );
			return array_count_values( array_map( static fn( string $t ): string => strtolower( (string) strtok( $t, " \t\n>" ) ), $m[0] ) );
		};
		$have = $tags( $source );
		$new  = array();
		foreach ( $tags( $output ) as $tag => $n ) {
			if ( $n > ( $have[ $tag ] ?? 0 ) ) {
				$new[] = $tag;
			}
		}
		return $new ? array( 'Output contains new HTML tags: ' . implode( ' ', $new ) . '. Use only the given placeholders.' ) : array();
	}

	private static function check_script( string $src_text, string $out_text, string $target_locale ): string {
		$alphabet = Catalog::get( $target_locale )['alphabet'];
		$class    = self::SCRIPTS[ $alphabet ] ?? null;
		if ( null === $class ) {
			return '';
		}

		$copied = array();
		foreach ( self::words( $src_text ) as $w ) {
			$copied[ $w ] = true;
		}
		$letters = '';
		foreach ( self::words( $out_text ) as $w ) {
			if ( ! isset( $copied[ $w ] ) ) {
				$letters .= (string) preg_replace( '/[^\p{L}]+/u', '', $w );
			}
		}

		$total = mb_strlen( $letters, 'UTF-8' );
		if ( $total < 3 ) {
			return '';
		}
		$in    = (int) preg_match_all( '/[' . $class . ']/u', $letters );
		$share = $in / $total;
		if ( $share < self::SCRIPT_MIN_SHARE ) {
			return sprintf( 'Output is not in the target language\'s script (%s): only %d%% of letters match.', $alphabet, (int) round( $share * 100 ) );
		}
		return '';
	}

	private static function check_length( string $src_text, string $out_text ): string {
		if ( mb_strlen( $src_text, 'UTF-8' ) < self::RATIO_MIN_CHARS ) {
			return '';
		}
		$ratio = self::weighted_length( $out_text ) / max( 1, self::weighted_length( $src_text ) );
		if ( $ratio < self::MIN_RATIO || $ratio > self::MAX_RATIO ) {
			return sprintf( 'Output length is implausible (%.2f× the source); translate the whole text and nothing more.', $ratio );
		}
		return '';
	}

	/** @param array<int, array<string, mixed>> $glossary */
	public static function glossary_misses( string $protected_output, array $glossary ): bool {
		$terms = array_filter( $glossary, static fn( array $g ): bool => empty( $g['dnt'] ) );
		return $terms && self::check_glossary( self::plain( Placeholders::normalize( $protected_output ) ), $terms );
	}

	/**
	 * @param array<int, array<string, mixed>> $glossary
	 * @return string[]
	 */
	private static function check_glossary( string $out_text, array $glossary, string $src_text = '' ): array {
		$errs = array();
		foreach ( $glossary as $entry ) {
			if ( ! empty( $entry['dnt'] ) ) {
				$term = isset( $entry['term'] ) && is_string( $entry['term'] ) ? trim( $entry['term'] ) : '';
				if ( '' !== $term && false !== mb_stripos( $src_text, $term ) && false === mb_stripos( $out_text, $term ) ) {
					$errs[] = sprintf( 'Keep the name "%s" exactly as written.', $term );
				}
				continue;
			}
			$target = isset( $entry['target'] ) && is_string( $entry['target'] ) ? trim( $entry['target'] ) : '';
			if ( '' === $target || self::contains_term( $out_text, $target ) ) {
				continue;
			}
			$term   = isset( $entry['term'] ) && is_string( $entry['term'] ) ? $entry['term'] : '';
			$errs[] = sprintf( 'Glossary: "%s" must be translated as "%s" (inflected as needed).', $term, $target );
		}
		return $errs;
	}

	private static function plain( string $protected ): string {
		return trim( (string) preg_replace( '/\s+/u', ' ', Placeholders::strip( $protected ) ) );
	}

	private static function weighted_length( string $text ): int {
		$dense = (int) preg_match_all( '/[' . self::DENSE . ']/u', $text );
		return mb_strlen( $text, 'UTF-8' ) + 2 * $dense;
	}

	/** @return string[] */
	private static function words( string $text ): array {
		preg_match_all( '/[\p{L}\p{M}]+/u', mb_strtolower( $text, 'UTF-8' ), $m );
		return $m[0];
	}
}
