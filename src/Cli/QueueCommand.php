<?php

namespace TarkvaAit\Cli;

use WP_CLI;
use TarkvaAit\Store\Schema;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- plugin-owned tables (Schema::table()); values always go through $wpdb->prepare().

final class QueueCommand {
	public function status(): void {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT l.locale, q.kind, q.state, COUNT(*) n, LEFT(MAX(q.last_error), 80) last_error FROM %i q LEFT JOIN %i l ON l.id = q.lang_id GROUP BY l.locale, q.kind, q.state ORDER BY l.locale, q.kind, q.state', Schema::table( 'queue' ), Schema::table( 'languages' ) ), ARRAY_A );
		$states = array( 'pending', 'claimed', 'done', 'failed', 'deferred' );
		$kinds  = array( 1 => 'text', 2 => 'slug', 3 => 'plural' );
		foreach ( $rows as &$r ) {
			$r['state'] = $states[ (int) $r['state'] ] ?? $r['state'];
			$r['kind']  = $kinds[ (int) $r['kind'] ] ?? $r['kind'];
		}
		WP_CLI\Utils\format_items( 'table', $rows, array( 'locale', 'kind', 'state', 'n', 'last_error' ) );
	}

	/**
	 * @param string[] $args
	 * @param array<string, string> $assoc
	 */
	public function estimate( array $args, array $assoc ): void {
		global $wpdb;
		$plugin = \TarkvaAit\Plugin::instance();
		$worker = $plugin->get( 'worker' );
		$only   = (string) ( $assoc['lang'] ?? '' );
		$detail = isset( $assoc['details'] );
		$size   = max( 0, (int) ( $assoc['sample'] ?? 0 ) );
		$out    = array();
		foreach ( $plugin->registry()->targets( true ) as $lang ) {
			if ( '' !== $only && $only !== (string) $lang->url_slug && $only !== $lang->locale ) {
				continue;
			}
			$sending = array();
			$row     = array( 'language' => $lang->name, 'texts' => 0, 'words waiting' => 0, 'words to send' => 0 );
			$kinds   = array();
			$sample  = array();
			$seen    = 0;
			$last    = 0;
			do {
				$jobs = $wpdb->get_results( $wpdb->prepare( 'SELECT q.*, s.text AS source_text FROM %i q JOIN %i s ON s.id = q.source_id WHERE q.state = 0 AND q.kind <> 2 AND q.lang_id = %d AND q.id > %d ORDER BY q.id LIMIT 500', Schema::table( 'queue' ), Schema::table( 'sources' ), $lang->id, $last ) );
				foreach ( $jobs as $job ) {
					$last  = (int) $job->id;
					$words = $worker->estimate( $lang, $job, $sending );
					++$row['texts'];
					$row['words waiting'] += \TarkvaAit\Pipeline\Budget::words( (string) $job->source_text );
					$row['words to send'] += $words;
					if ( $words <= 0 ) {
						continue;
					}
					$context = json_decode( (string) $job->context, true ) ?: array();
					$type    = (string) ( $context['type'] ?? '?' );
					$field   = in_array( $type, array( 'page', 'html' ), true ) ? '' : (string) strtok( (string) ( $context['field'] ?? $context['domain'] ?? '' ), '/' );
					$key     = trim( $type . ' ' . $field );
					$kinds[ $key ] = array( 'kind' => $key, 'texts' => ( $kinds[ $key ]['texts'] ?? 0 ) + 1, 'words to send' => ( $kinds[ $key ]['words to send'] ?? 0 ) + $words );
					if ( $size ) {
						$line = array( 'kind' => $key, 'where' => mb_substr( isset( $context['id'] ) ? '#' . (int) $context['id'] : (string) ( $context['field'] ?? '' ), 0, 60 ), 'words' => $words, 'text' => mb_substr( trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( (string) $job->source_text ) ) ), 0, 140 ) );
						if ( ++$seen <= $size ) {
							$sample[] = $line;
						} elseif ( wp_rand( 1, $seen ) <= $size ) {
							$sample[ wp_rand( 0, $size - 1 ) ] = $line;
						}
					}
				}
			} while ( count( $jobs ) === 500 );
			$out[] = $row;
			WP_CLI::log( $lang->name . ': ' . $row['words to send'] . ' words to send of ' . $row['words waiting'] . ' waiting' );
			if ( $detail && $kinds ) {
				usort( $kinds, static fn( array $a, array $b ): int => $b['words to send'] <=> $a['words to send'] );
				WP_CLI\Utils\format_items( 'table', $kinds, array( 'kind', 'texts', 'words to send' ) );
			}
			if ( $sample ) {
				WP_CLI\Utils\format_items( 'table', $sample, array( 'kind', 'where', 'words', 'text' ) );
			}
		}
		WP_CLI\Utils\format_items( 'table', $out, array( 'language', 'texts', 'words waiting', 'words to send' ) );
	}

	/**
	 * @param string[] $args
	 * @param array<string, string> $assoc
	 */
	public function reuse( array $args, array $assoc ): void {
		global $wpdb;
		$plugin = \TarkvaAit\Plugin::instance();
		$worker = $plugin->get( 'worker' );
		$only   = (string) ( $assoc['lang'] ?? '' );
		$out    = array();
		foreach ( $plugin->registry()->targets( true ) as $lang ) {
			if ( '' !== $only && $only !== (string) $lang->url_slug && $only !== $lang->locale ) {
				continue;
			}
			$row  = array( 'language' => $lang->name, 'checked' => 0, 'filled' => 0 );
			$last = 0;
			do {
				$jobs = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE state = 0 AND kind = 1 AND lang_id = %d AND id > %d ORDER BY id LIMIT 500', Schema::table( 'queue' ), $lang->id, $last ) );
				foreach ( $jobs as $job ) {
					$last = (int) $job->id;
					++$row['checked'];
					$context = json_decode( (string) $job->context, true ) ?: array();
					if ( ! apply_filters( 'tarkva_ait_queue_text', true, $lang->id, $context ) ) {
						continue;
					}
					if ( $worker->reuse( $lang, $job ) ) {
						++$row['filled'];
					}
				}
				WP_CLI::log( sprintf( '%s: %d checked, %d filled from existing translations', $lang->name, $row['checked'], $row['filled'] ) );
			} while ( count( $jobs ) === 500 );
			$out[] = $row;
		}
		WP_CLI\Utils\format_items( 'table', $out, array( 'language', 'checked', 'filled' ) );
		WP_CLI::success( 'Done. Run wp tarkva-ait queue estimate to see what is left to send.' );
	}

	public function retry(): void {
		$queue = \TarkvaAit\Plugin::instance()->get( 'queue' );
		$n     = $queue->retry_failed() + $queue->resume_deferred();
		WP_CLI::success( "$n jobs re-queued." );
	}

	public function prune(): void {
		global $wpdb;
		$n = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE state = 2', Schema::table( 'queue' ) ) );
		WP_CLI::success( "$n finished jobs removed." );
	}
}
