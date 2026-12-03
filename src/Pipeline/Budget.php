<?php

namespace TarkvaAit\Pipeline;

use TarkvaAit\Store\Schema;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- plugin-owned tables (Schema::table()); values always go through $wpdb->prepare().

final class Budget {

	public const OPTION = 'tarkva_ait_budget';

	public const DEFAULT_DAILY   = 100000;
	public const DEFAULT_MONTHLY = 2000000;

	/** @return array{daily: int, monthly: int} */
	public static function limits(): array {
		$caps = (array) get_option( self::OPTION, array() );
		return array(
			'daily'   => max( 0, (int) ( $caps['daily_words'] ?? self::DEFAULT_DAILY ) ),
			'monthly' => max( 0, (int) ( $caps['monthly_words'] ?? self::DEFAULT_MONTHLY ) ),
		);
	}

	public function would_exceed( int $words ): bool {
		$limits = self::limits();
		if ( $limits['daily'] > 0 && $this->used_words( gmdate( 'Y-m-d' ) ) + $words > $limits['daily'] ) {
			return true;
		}
		return $limits['monthly'] > 0 && $this->used_words( gmdate( 'Y-m-01' ), gmdate( 'Y-m-d' ) ) + $words > $limits['monthly'];
	}

	public function record( string $engine, int $lang_id, int $chars, int $micros, int $words = 0, int $tokens_in = 0, int $tokens_out = 0 ): void {
		global $wpdb;
		$wpdb->query(
			$wpdb->prepare(
				'INSERT INTO %i (day, engine, lang_id, chars, words, tokens_in, tokens_out, cost_micros) VALUES (%s, %s, %d, %d, %d, %d, %d, %d) ON DUPLICATE KEY UPDATE chars = chars + VALUES(chars), words = words + VALUES(words), tokens_in = tokens_in + VALUES(tokens_in), tokens_out = tokens_out + VALUES(tokens_out), cost_micros = cost_micros + VALUES(cost_micros)',
				Schema::table( 'usage_daily' ),
				gmdate( 'Y-m-d' ),
				$engine,
				$lang_id,
				$chars,
				$words,
				max( 0, $tokens_in ),
				max( 0, $tokens_out ),
				$micros
			)
		);
	}

	/** @return array{words: int, tokens_in: int, tokens_out: int, chars: int} */
	public function totals( string $from, string $to ): array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT COALESCE(SUM(words),0) words, COALESCE(SUM(tokens_in),0) tin, COALESCE(SUM(tokens_out),0) tout, COALESCE(SUM(CASE WHEN engine IN (%s, %s) THEN chars ELSE 0 END),0) chars FROM %i WHERE day BETWEEN %s AND %s', 'deepl', 'google', Schema::table( 'usage_daily' ), $from, $to ) );
		return array(
			'words'      => (int) ( $row->words ?? 0 ),
			'tokens_in'  => (int) ( $row->tin ?? 0 ),
			'tokens_out' => (int) ( $row->tout ?? 0 ),
			'chars'      => (int) ( $row->chars ?? 0 ),
		);
	}

	public function refund_words( string $day, string $engine, int $lang_id, int $words ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET words = GREATEST(CAST(words AS SIGNED) - %d, 0) WHERE day = %s AND engine = %s AND lang_id = %d', Schema::table( 'usage_daily' ), max( 0, $words ), $day, $engine, $lang_id ) );
	}

	public function used_words( string $from, ?string $to = null ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COALESCE(SUM(words),0) FROM %i WHERE day BETWEEN %s AND %s', Schema::table( 'usage_daily' ), $from, $to ?? $from ) );
	}

	public static function words( string $text ): int {
		$plain = (string) preg_replace( '/<[^>]*>/', ' ', $text );
		$cjk   = (int) preg_match_all( '/[\p{Han}\p{Hiragana}\p{Katakana}\p{Thai}\p{Lao}\p{Khmer}\p{Myanmar}]/u', $plain );
		$rest  = (string) preg_replace( '/[\p{Han}\p{Hiragana}\p{Katakana}\p{Thai}\p{Lao}\p{Khmer}\p{Myanmar}]/u', ' ', $plain );
		return (int) preg_match_all( '/[\p{L}\p{N}]+(?:[\'’\-.][\p{L}\p{N}]+)*/u', $rest ) + (int) ceil( $cjk / 2 );
	}
}
