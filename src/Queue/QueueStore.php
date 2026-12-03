<?php

namespace TarkvaAit\Queue;

use TarkvaAit\Store\Schema;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- plugin-owned tables (Schema::table()); values always go through $wpdb->prepare().

final class QueueStore {

	private bool $signalled = false;

	public const KIND_TEXT   = 1;
	public const KIND_SLUG   = 2;
	public const KIND_PLURAL = 3;

	public const PENDING  = 0;
	public const CLAIMED  = 1;
	public const DONE     = 2;
	public const FAILED   = 3;
	public const DEFERRED = 4;

	public const PRIO_SLUG  = 1;
	public const PRIO_TITLE = 2;
	public const PRIO_SHORT = 4;
	public const PRIO_LONG  = 6;

	public function retranslate( int $source_id, int $lang_id ): void {
		global $wpdb;
		$row     = $wpdb->get_row( $wpdb->prepare( 'SELECT kind, context FROM %i WHERE source_id = %d AND lang_id = %d AND kind IN (%d, %d) ORDER BY id DESC LIMIT 1', Schema::table( 'queue' ), $source_id, $lang_id, self::KIND_TEXT, self::KIND_PLURAL ) );
		$context = $row ? ( json_decode( (string) $row->context, true ) ?: array() ) : array();
		$kind    = $row ? (int) $row->kind : ( $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i WHERE source_id = %d AND lang_id = %d AND form > 0 LIMIT 1', Schema::table( 'translations' ), $source_id, $lang_id ) ) ? self::KIND_PLURAL : self::KIND_TEXT );
		$this->enqueue( $source_id, $lang_id, $kind, self::PRIO_SHORT, array( 'retranslate' => true ) + $context, true );
	}

	public function enqueue( int $source_id, int $lang_id, int $kind = self::KIND_TEXT, int $priority = self::PRIO_SHORT, array $context = array(), bool $reopen = false ): void {
		if ( ! $reopen && ! apply_filters( 'tarkva_ait_queue_text', true, $lang_id, $context ) ) {
			return;
		}
		global $wpdb;
		$now      = current_time( 'mysql', true );
		$re       = $reopen ? 1 : 0;
		$priority = Importance::priority( $priority, $context );
		$wpdb->query(
			$wpdb->prepare(
				'INSERT INTO %i (source_id, lang_id, kind, priority, state, attempts, context, created_at, updated_at)
				 VALUES (%d, %d, %d, %d, 0, 0, %s, %s, %s)
				 ON DUPLICATE KEY UPDATE
				   attempts = IF(state = 1 OR (%d = 0 AND state IN (3, 4)), attempts, 0),
				   claimed_until = IF(state = 1 OR (%d = 0 AND state IN (3, 4)), claimed_until, NULL),
				   context = IF(state <> 1 AND %d = 0 AND state IN (3, 4), context, VALUES(context)),
				   priority = LEAST(priority, VALUES(priority)),
				   updated_at = VALUES(updated_at),
				   state = IF(state = 1 OR (%d = 0 AND state IN (3, 4)), state, 0)',
				Schema::table( 'queue' ),
				$source_id,
				$lang_id,
				$kind,
				$priority,
				wp_json_encode( $context ),
				$now,
				$now,
				$re,
				$re,
				$re,
				$re
			)
		);		$this->queued( (int) $wpdb->rows_affected );
	}

	/** @return object[] */
	public function claim_text( int $source_id, int $lang_id, int $lease_seconds = 120 ): array {
		global $wpdb;
		$table = Schema::table( 'queue' );
		$token = substr( wp_generate_uuid4(), 0, 32 );
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET state = 1, claimed_by = %s, claimed_until = %s, attempts = attempts + 1 WHERE state = 0 AND source_id = %d AND lang_id = %d AND kind IN (%d, %d)', $table, $token, gmdate( 'Y-m-d H:i:s', time() + $lease_seconds ), $source_id, $lang_id, self::KIND_TEXT, self::KIND_PLURAL ) );
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE claimed_by = %s AND state = 1', $table, $token ) );
	}

	public function enqueue_once( int $source_id, int $lang_id, int $kind = self::KIND_TEXT, int $priority = self::PRIO_SHORT, array $context = array() ): void {
		global $wpdb;
		$now      = current_time( 'mysql', true );
		$priority = Importance::priority( $priority, $context );
		$wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (source_id, lang_id, kind, priority, state, attempts, context, created_at, updated_at) VALUES (%d, %d, %d, %d, 0, 0, %s, %s, %s)', Schema::table( 'queue' ), $source_id, $lang_id, $kind, $priority, wp_json_encode( $context ), $now, $now ) );		$this->queued( (int) $wpdb->rows_affected );
	}

	private function queued( int $rows ): void {
		if ( $rows > 0 && ! $this->signalled ) {
			$this->signalled = true;
			do_action( 'tarkva_ait_queued' );
		}
	}

	public function close_text( int $source_id, int $lang_id ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET state = 2, claimed_by = NULL, claimed_until = NULL, last_error = NULL WHERE source_id = %d AND lang_id = %d AND kind IN (%d, %d) AND state IN (0, 3, 4)', Schema::table( 'queue' ), $source_id, $lang_id, self::KIND_TEXT, self::KIND_PLURAL ) );
	}

	public function complete( int $id ): void {
		global $wpdb;
		$wpdb->update( Schema::table( 'queue' ), array( 'state' => self::DONE, 'claimed_by' => null, 'last_error' => null, 'updated_at' => current_time( 'mysql', true ) ), array( 'id' => $id ) );
	}

	public function fail( int $id, string $error, int $max_attempts = 3 ): void {
		global $wpdb;
		$table = Schema::table( 'queue' );
		$now   = time();
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET state = IF(attempts >= %d, 3, 0), claimed_by = NULL, claimed_until = IF(attempts >= %d, NULL, IF(attempts >= 2, %s, %s)), last_error = %s, updated_at = %s WHERE id = %d', $table, $max_attempts, $max_attempts, gmdate( 'Y-m-d H:i:s', $now + HOUR_IN_SECONDS ), gmdate( 'Y-m-d H:i:s', $now + 15 * MINUTE_IN_SECONDS ), mb_substr( $error, 0, 250 ), current_time( 'mysql', true ), $id ) );
	}

	public function release( int $id, int $delay = 0, string $error = '' ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET state = 0, claimed_by = NULL, attempts = GREATEST(attempts - 1, 0), claimed_until = %s, last_error = %s WHERE id = %d AND state = 1', Schema::table( 'queue' ), gmdate( 'Y-m-d H:i:s', time() + max( 0, $delay ) ), mb_substr( $error, 0, 250 ), $id ) );
	}

	public function defer( int $id ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET state = 4, claimed_by = NULL, claimed_until = NULL, attempts = GREATEST(attempts - 1, 0) WHERE id = %d', Schema::table( 'queue' ), $id ) );
	}

	public function retry_failed(): int {
		global $wpdb;
		return (int) $wpdb->query( $wpdb->prepare( 'UPDATE %i SET state = 0, attempts = 0, claimed_until = NULL WHERE state = 3 AND kind <> %d', Schema::table( 'queue' ), self::KIND_SLUG ) );
	}

	public function resume_deferred(): int {
		global $wpdb;
		return (int) $wpdb->query( $wpdb->prepare( 'UPDATE %i SET state = 0, claimed_until = NULL WHERE state = 4', Schema::table( 'queue' ) ) );
	}

	/** @param int[] $lang_ids */
	public function waiting( array $lang_ids ): int {
		global $wpdb;
		if ( ! $lang_ids ) {
			return 0;
		}
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE state = 0 AND lang_id IN (' . implode( ',', array_fill( 0, count( $lang_ids ), '%d' ) ) . ')', array_merge( array( Schema::table( 'queue' ) ), $lang_ids ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- a list of %d placeholders
	}
}
