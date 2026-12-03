<?php

namespace TarkvaAit\Data;

use TarkvaAit\Core\Module;
use TarkvaAit\Plugin;
use TarkvaAit\Store\FieldRegistry;
use TarkvaAit\Store\Schema;
use TarkvaAit\Store\TextStore;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- plugin-owned tables (Schema::table()) and core tables read by id; values always go through $wpdb->prepare().

final class Maintenance implements Module {

	public const HOOK = 'tarkva_ait_weekly_maintenance';

	public const JUNK_HOOK = 'tarkva_ait_drop_junk_jobs';

	private const JUNK_OPTION = 'tarkva_ait_junk_rules_version';

	private const PERSONAL_OPTION = 'tarkva_ait_personal_texts_version';

	private const RAW_OUTPUT_DAYS = 30;

	private const GETTEXT_JOB_DAYS = 14;

	private const GETTEXT_KEY_DAYS = 60;

	public function register( Plugin $plugin ): void {
		add_action(
			self::HOOK,
			function (): void {
				$this->run( false );
			}
		);
		if ( $plugin->registry()->is_configured() && ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + DAY_IN_SECONDS, 'weekly', self::HOOK );
		}
		add_action(
			self::JUNK_HOOK,
			static function (): void {
				self::drop_junk_jobs();
				self::drop_style_sheets();
				self::drop_personal_texts();
			}
		);
		if ( (int) get_option( self::PERSONAL_OPTION, 0 ) !== \TarkvaAit\Import\JunkFilter::VERSION ) {
			add_action(
				'admin_init',
				static function (): void {
					update_option( self::PERSONAL_OPTION, \TarkvaAit\Import\JunkFilter::VERSION, false );
					self::drop_personal_texts();
				}
			);
		}
		if ( (int) get_option( self::JUNK_OPTION, 0 ) !== \TarkvaAit\Import\JunkFilter::VERSION && ! wp_next_scheduled( self::JUNK_HOOK ) ) {
			update_option( self::JUNK_OPTION, \TarkvaAit\Import\JunkFilter::VERSION, false );
			wp_schedule_single_event( time() + 30, self::JUNK_HOOK );
		}
	}

	public static function prune_page_texts(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DELETE p FROM %i p LEFT JOIN %i s ON s.hash = p.hash WHERE p.state = %d AND s.id IS NULL', \TarkvaAit\Store\Schema::table( 'page_texts' ), \TarkvaAit\Store\Schema::table( 'sources' ), \TarkvaAit\Html\PageCapture::STATE_RECORDED ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- plugin-owned tables; values bound through prepare()
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE (state = %d AND checked < %s) OR (state = %d AND checked < %s)', \TarkvaAit\Store\Schema::table( 'page_texts' ), \TarkvaAit\Html\PageCapture::STATE_REJECTED, gmdate( 'Y-m-d', time() - 30 * DAY_IN_SECONDS ), \TarkvaAit\Html\PageCapture::STATE_PENDING, gmdate( 'Y-m-d', time() - 2 * DAY_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- plugin-owned table; values bound through prepare()
	}

	public static function drop_junk_jobs(): int {
		global $wpdb;
		$q       = Schema::table( 'queue' );
		$dropped = 0;
		$after   = 0;
		do {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT q.id, s.text, s.format FROM %i q JOIN %i s ON s.id = q.source_id WHERE q.state IN (0,3,4) AND q.kind = 1 AND q.id > %d ORDER BY q.id LIMIT 1000', $q, Schema::table( 'sources' ), $after ) );
			$junk = array();
			foreach ( (array) $rows as $r ) {
				$after = (int) $r->id;
				if ( ! \TarkvaAit\Store\Text::is_translatable( \TarkvaAit\Store\Text::normalize( (string) $r->text, (int) $r->format ) ) ) {
					$junk[] = (int) $r->id;
				}
			}
			if ( $junk ) {
				$dropped += (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $junk ), '%d' ) ) . ')', array_merge( array( $q ), $junk ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- a list of %d placeholders
			}
		} while ( count( (array) $rows ) === 1000 );
		return $dropped;
	}

	public static function drop_style_sheets(): int {
		global $wpdb;
		$tables = array( 'translations', 'queue', 'object_fields', 'object_strings' );
		$rows   = $wpdb->get_results( $wpdb->prepare( 'SELECT id, text FROM %i WHERE ( text LIKE %s OR text LIKE %s ) AND text NOT LIKE %s', Schema::table( 'sources' ), '%{%', '/*%', '%<%' ) );
		$ids    = array();
		foreach ( (array) $rows as $r ) {
			if ( \TarkvaAit\Import\JunkFilter::REASON_CSS === \TarkvaAit\Import\JunkFilter::shared()->check_source( (string) $r->text ) ) {
				$ids[] = (int) $r->id;
			}
		}
		foreach ( array_chunk( $ids, 500 ) as $chunk ) {
			foreach ( $tables as $table ) {
				$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE source_id IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ')', array_merge( array( Schema::table( $table ) ), $chunk ) ) ); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- a list of %d placeholders
			}
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ')', array_merge( array( Schema::table( 'sources' ) ), $chunk ) ) ); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- a list of %d placeholders
		}
		if ( $ids ) {
			\TarkvaAit\Store\Cache::bump();
		}
		return count( $ids );
	}

	public static function drop_personal_texts(): int {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT s.id, s.text FROM %i s WHERE s.text LIKE %s AND EXISTS (SELECT 1 FROM %i g WHERE g.source_id = s.id OR g.plural_source_id = s.id) AND NOT EXISTS (SELECT 1 FROM %i f WHERE f.source_id = s.id) AND NOT EXISTS (SELECT 1 FROM %i o WHERE o.source_id = s.id)', Schema::table( 'sources' ), '%@%', Schema::table( 'gettext_keys' ), Schema::table( 'object_fields' ), Schema::table( 'object_strings' ) ) );
		$ids  = array();
		foreach ( (array) $rows as $r ) {
			if ( \TarkvaAit\Gettext\GettextLayer::personal( (string) $r->text ) ) {
				$ids[] = (int) $r->id;
			}
		}
		foreach ( array_chunk( $ids, 500 ) as $chunk ) {
			foreach ( array( 'translations', 'queue' ) as $table ) {
				$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE source_id IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ')', array_merge( array( Schema::table( $table ) ), $chunk ) ) ); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- a list of %d placeholders
			}
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE source_id IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ') OR plural_source_id IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ')', array_merge( array( Schema::table( 'gettext_keys' ) ), $chunk, $chunk ) ) ); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- a list of %d placeholders
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ')', array_merge( array( Schema::table( 'sources' ) ), $chunk ) ) ); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- a list of %d placeholders
		}
		if ( $ids ) {
			update_option( 'tarkva_ait_gettext_generation', (int) get_option( 'tarkva_ait_gettext_generation', 1 ) + 1 );
			\TarkvaAit\Store\Cache::bump();
		}
		return count( $ids );
	}

	public static function drop_unused_jobs(): int {
		global $wpdb;
		return (int) $wpdb->query(
			$wpdb->prepare(
				'DELETE q FROM %i q WHERE q.state IN (0,3,4) AND q.kind = 1
				 AND NOT EXISTS (SELECT 1 FROM %i f WHERE f.source_id = q.source_id)
				 AND NOT EXISTS (SELECT 1 FROM %i o WHERE o.source_id = q.source_id)
				 AND NOT EXISTS (SELECT 1 FROM %i g WHERE g.source_id = q.source_id)',
				Schema::table( 'queue' ),
				Schema::table( 'object_fields' ),
				Schema::table( 'object_strings' ),
				Schema::table( 'gettext_keys' )
			)
		);
	}

	/** @return array{stale_gettext_jobs: int, stale_gettext_keys: int} */
	public static function prune_gettext_keys( bool $dry_run ): array {
		global $wpdb;
		$k        = Schema::table( 'gettext_keys' );
		$job_days = gmdate( 'Y-m-d', time() - self::GETTEXT_JOB_DAYS * DAY_IN_SECONDS );
		$key_days = gmdate( 'Y-m-d', time() - max( self::GETTEXT_JOB_DAYS, (int) apply_filters( 'tarkva_ait_gettext_key_days', self::GETTEXT_KEY_DAYS ) ) * DAY_IN_SECONDS );
		if ( $dry_run ) {
			return array(
				'stale_gettext_jobs' => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i q WHERE q.state IN (0,3,4) AND EXISTS (SELECT 1 FROM %i g WHERE g.source_id = q.source_id OR g.plural_source_id = q.source_id) AND NOT EXISTS (SELECT 1 FROM %i g2 WHERE ( g2.source_id = q.source_id OR g2.plural_source_id = q.source_id ) AND g2.last_seen >= %s) AND NOT EXISTS (SELECT 1 FROM %i f WHERE f.source_id = q.source_id) AND NOT EXISTS (SELECT 1 FROM %i o WHERE o.source_id = q.source_id)', Schema::table( 'queue' ), $k, $k, $job_days, Schema::table( 'object_fields' ), Schema::table( 'object_strings' ) ) ), // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- plugin-owned tables
				'stale_gettext_keys' => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i g WHERE g.last_seen < %s AND NOT EXISTS (SELECT 1 FROM %i t WHERE t.source_id = g.source_id OR t.source_id = g.plural_source_id)', $k, $key_days, Schema::table( 'translations' ) ) ), // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- plugin-owned tables
			);
		}
		$jobs = (int) $wpdb->query( $wpdb->prepare( 'DELETE q FROM %i q WHERE q.state IN (0,3,4) AND EXISTS (SELECT 1 FROM %i g WHERE g.source_id = q.source_id OR g.plural_source_id = q.source_id) AND NOT EXISTS (SELECT 1 FROM %i g2 WHERE ( g2.source_id = q.source_id OR g2.plural_source_id = q.source_id ) AND g2.last_seen >= %s) AND NOT EXISTS (SELECT 1 FROM %i f WHERE f.source_id = q.source_id) AND NOT EXISTS (SELECT 1 FROM %i o WHERE o.source_id = q.source_id)', Schema::table( 'queue' ), $k, $k, $job_days, Schema::table( 'object_fields' ), Schema::table( 'object_strings' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- plugin-owned tables
		$keys = (int) $wpdb->query( $wpdb->prepare( 'DELETE g FROM %i g WHERE g.last_seen < %s AND NOT EXISTS (SELECT 1 FROM %i t WHERE t.source_id = g.source_id OR t.source_id = g.plural_source_id)', $k, $key_days, Schema::table( 'translations' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- plugin-owned tables
		if ( $keys ) {
			update_option( 'tarkva_ait_gettext_generation', (int) get_option( 'tarkva_ait_gettext_generation', 1 ) + 1 );
		}
		return array(
			'stale_gettext_jobs' => $jobs,
			'stale_gettext_keys' => $keys,
		);
	}

	/** @return array<string, int> */
	public function run( bool $dry_run ): array {
		global $wpdb;
		$of    = Schema::table( 'object_fields' );
		$q     = Schema::table( 'queue' );
		$stats = self::prune_gettext_keys( $dry_run );

		$types = FieldRegistry::post_types( true );
		$stale = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT f.object_id FROM %i f LEFT JOIN %i p ON p.ID = f.object_id WHERE f.object_type = %d AND ( p.ID IS NULL OR p.post_type NOT IN (' . implode( ',', array_fill( 0, count( $types ), '%s' ) ) . ') )', array_merge( array( $of, $wpdb->posts, TextStore::OBJ_POST ), $types ) ) ); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- a list of %s placeholders filled from $types
		$stats['stale_post_links'] = count( $stale );
		$stale_terms                = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT f.object_id FROM %i f LEFT JOIN %i t ON t.term_id = f.object_id WHERE f.object_type = %d AND t.term_id IS NULL', $of, $wpdb->terms, TextStore::OBJ_TERM ) );
		$stats['stale_term_links'] = count( $stale_terms );

		$orphans = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT s.id FROM %i s
				 WHERE NOT EXISTS (SELECT 1 FROM %i f WHERE f.source_id = s.id)
				   AND NOT EXISTS (SELECT 1 FROM %i o WHERE o.source_id = s.id)
				   AND NOT EXISTS (SELECT 1 FROM %i g WHERE g.source_id = s.id OR g.plural_source_id = s.id)
				   AND NOT EXISTS (SELECT 1 FROM %i t WHERE t.source_id = s.id AND t.status IN (2,3,4))
				   AND NOT EXISTS (SELECT 1 FROM %i j WHERE j.source_id = s.id AND j.state = 1)
				 LIMIT 50000',
				Schema::table( 'sources' ),
				$of,
				Schema::table( 'object_strings' ),
				Schema::table( 'gettext_keys' ),
				Schema::table( 'translations' ),
				$q
			)
		);
		$stats['orphan_sources'] = count( $orphans );

		$stats['finished_jobs'] = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE state = 2', $q ) );
		$cutoff                 = gmdate( 'Y-m-d H:i:s', time() - self::RAW_OUTPUT_DAYS * DAY_IN_SECONDS );
		$stats['raw_outputs']   = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE raw_output IS NOT NULL AND created_at < %s', Schema::table( 'jobs' ), $cutoff ) );

		if ( $dry_run ) {
			return $stats;
		}

		foreach ( array_chunk( array_map( 'intval', $stale ), 500 ) as $chunk ) {
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE object_type = %d AND object_id IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ')', array_merge( array( $of, TextStore::OBJ_POST ), $chunk ) ) );
		}
		foreach ( array_chunk( array_map( 'intval', $stale_terms ), 500 ) as $chunk ) {
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE object_type = %d AND object_id IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ')', array_merge( array( $of, TextStore::OBJ_TERM ), $chunk ) ) );
		}
		foreach ( array_chunk( array_map( 'intval', $orphans ), 500 ) as $chunk ) {
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE source_id IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ')', array_merge( array( Schema::table( 'translations' ) ), $chunk ) ) );
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE source_id IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ')', array_merge( array( $q ), $chunk ) ) );
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ')', array_merge( array( Schema::table( 'sources' ) ), $chunk ) ) );
		}
		self::drop_unused_jobs();
		self::drop_junk_jobs();
		self::prune_page_texts();
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE state = 2', $q ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE day < %s', Schema::table( 'usage_daily' ), gmdate( 'Y-m-d', time() - 400 * DAY_IN_SECONDS ) ) );
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET raw_output = NULL WHERE raw_output IS NOT NULL AND created_at < %s', Schema::table( 'jobs' ), $cutoff ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE created_at < %s AND status NOT IN (3, 5, 6)', Schema::table( 'jobs' ), gmdate( 'Y-m-d H:i:s', time() - 90 * DAY_IN_SECONDS ) ) );
		\TarkvaAit\Store\Cache::bump();
		return $stats;
	}
}
