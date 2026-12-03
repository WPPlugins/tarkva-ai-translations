<?php

namespace TarkvaAit\Import\TranslatePress;

use TarkvaAit\Import\ImportMap;
use TarkvaAit\Import\ImportReport;
use TarkvaAit\Store\Schema;
use TarkvaAit\Store\Status;
use TarkvaAit\Store\TextStore;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- the importer reads the source plugin's tables (no API exists for them) and writes plugin-owned tables (Schema::table()); values always go through $wpdb->prepare().

final class Writer {

	public const WRITTEN   = 'written';
	public const UNCHANGED = 'unchanged';
	public const KEPT      = 'kept';
	public const PLANNED   = 'planned';

	public const ENGINE = 'import';

	public const UNASSIGNED_OBJECT_TYPE = TextStore::OBJ_EXT;
	public const UNASSIGNED_KIND        = 2;

	/** @var array<int, true> */
	private array $loaded = array();

	/** @var array<int, true> */
	private array $unassigned = array();

	public function __construct(
		private readonly TextStore $store,
		private readonly ImportMap $map,
		private readonly ImportReport $report,
		public readonly bool $dry_run,
		private readonly bool $force,
	) {}

	public function source( string $text, int $format, int $lang_id ): int {
		if ( $this->dry_run ) {
			return 0;
		}
		return $this->store->source_id( $text, $format, $lang_id );
	}

	public function forget_language( int $lang_id ): void {
		$this->flush();
		$this->map->forget( "tr:$lang_id:" );
		unset( $this->loaded[ $lang_id ] );
		if ( function_exists( 'wp_cache_flush_runtime' ) ) {
			wp_cache_flush_runtime();
		}
	}

	public function translation( int $source_id, int $lang_id, string $lang_code, string $text, int $status, int $form = 0 ): string {
		if ( $this->dry_run || $source_id <= 0 || $lang_id <= 0 ) {
			return self::PLANNED;
		}
		if ( ! isset( $this->loaded[ $lang_id ] ) ) {
			$this->map->load( "tr:$lang_id:" );
			$this->loaded[ $lang_id ] = true;
		}
		$key      = "tr:$lang_id:$source_id:$form";
		$desired  = ImportMap::checksum( $text, $status );
		$existing = $this->store->translation( $source_id, $lang_id, 0, $form );
		if ( $existing ) {
			$cur_status = (int) $existing->status;
			if ( (string) $existing->text === $text && $cur_status === $status ) {
				$this->map->put( $key, $desired, ImportMap::T_TRANSLATION, (string) $source_id );
				return self::UNCHANGED;
			}
			$rec     = $this->map->get( $key );
			$ours    = null !== $rec && $rec[0] === ImportMap::checksum( (string) $existing->text, $cur_status );
			$allowed = $this->force || $ours || ( null === $rec && in_array( $cur_status, array( Status::MACHINE, Status::REVIEW, Status::IMPORTED ), true ) );
			if ( ! $allowed ) {
				$this->report->add( $lang_code, ImportReport::KEPT_LOCAL_EDIT, 1, mb_substr( (string) $existing->text, 0, 80 ) );
				return self::KEPT;
			}
		}
		$this->store->save_translation( $source_id, $lang_id, $text, $status, self::ENGINE, null, 0, $form );
		$this->map->put( $key, $desired, ImportMap::T_TRANSLATION, (string) $source_id );
		$this->complete_queue( $source_id, $lang_id );
		$this->report->add( $lang_code, ImportReport::WRITTEN );
		return self::WRITTEN;
	}

	public function unassigned( int $source_id ): void {
		if ( ! $this->dry_run && $source_id > 0 ) {
			$this->unassigned[ $source_id ] = true;
		}
	}

	public function flush(): void {
		global $wpdb;
		$this->map->flush();
		if ( ! $this->unassigned ) {
			return;
		}
		$table = Schema::table( 'object_strings' );
		$now   = current_time( 'mysql', true );
		foreach ( array_chunk( array_keys( $this->unassigned ), 500 ) as $chunk ) {
			$args = array( $table );
			foreach ( $chunk as $sid ) {
				array_push( $args, self::UNASSIGNED_OBJECT_TYPE, self::UNASSIGNED_KIND, $sid, $now );
			}
			$wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (object_type, object_id, kind, source_id, updated_at) VALUES ' . implode( ',', array_fill( 0, count( $chunk ), '(%d, 0, %d, %d, %s)' ) ), $args ) ); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- one row of placeholders per item; the checker cannot count a variable-length VALUES list
		}
		$this->unassigned = array();
	}

	private function complete_queue( int $source_id, int $lang_id ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET state = 2, updated_at = %s WHERE source_id = %d AND lang_id = %d AND state IN (0, 4)', Schema::table( 'queue' ), current_time( 'mysql', true ), $source_id, $lang_id ) );
	}

	public function map(): ImportMap {
		return $this->map;
	}

	public static function status( int $trp_status ): ?int {
		return match ( $trp_status ) {
			TrpData::HUMAN_REVIEWED     => Status::LOCKED,
			TrpData::MACHINE_TRANSLATED => Status::IMPORTED,
			TrpData::SIMILAR_TRANSLATED => Status::REVIEW,
			default                     => null,
		};
	}

	/** @param int[] $statuses */
	public static function weakest( array $statuses ): int {
		if ( in_array( Status::REVIEW, $statuses, true ) ) {
			return Status::REVIEW;
		}
		if ( in_array( Status::IMPORTED, $statuses, true ) || ! $statuses ) {
			return Status::IMPORTED;
		}
		return Status::LOCKED;
	}
}
