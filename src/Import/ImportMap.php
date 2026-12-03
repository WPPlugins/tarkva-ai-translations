<?php

namespace TarkvaAit\Import;

use TarkvaAit\Store\Schema;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- plugin-owned tables (Schema::table()); values always go through $wpdb->prepare().

final class ImportMap {
	public const T_MAPPED      = 1;
	public const T_GETTEXT     = 2;
	public const T_TM_ONLY     = 3;
	public const T_UNASSIGNED  = 4;
	public const T_SLUG        = 5;
	public const T_REJECTED    = 6;
	public const T_SKIPPED     = 7;
	public const T_TRANSLATION = 8;

	private const BATCH = 500;

	/** @var array<string, array{0:string,1:int,2:string}> */
	private array $rows = array();

	/** @var array<string, true> */
	private array $loaded = array();

	/** @var array<string, array{0:string,1:int,2:string}> */
	private array $pending = array();

	private int $writes = 0;

	public function __construct(
		private readonly string $source,
		private readonly int $run_id,
		private readonly bool $dry_run,
	) {}

	public static function checksum( string|int|null ...$parts ): string {
		return hash( 'xxh128', implode( "\0", array_map( 'strval', $parts ) ), true );
	}

	public function load( string $prefix ): void {
		if ( isset( $this->loaded[ $prefix ] ) ) {
			return;
		}
		$this->loaded[ $prefix ] = true;
		global $wpdb;
		$table = Schema::table( 'import_map' );
		$last  = '';
		do {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT source_key, checksum, target_type, target_ref FROM %i WHERE source = %s AND source_key LIKE %s AND source_key > %s ORDER BY source_key LIMIT 5000', $table, $this->source, $wpdb->esc_like( $prefix ) . '%', $last ) );
			foreach ( (array) $rows as $r ) {
				$this->rows[ (string) $r->source_key ] = array( (string) $r->checksum, (int) $r->target_type, (string) $r->target_ref );
				$last                                  = (string) $r->source_key;
			}
		} while ( count( (array) $rows ) === 5000 );
	}

	public function forget( string $prefix ): void {
		$this->flush();
		unset( $this->loaded[ $prefix ] );
		foreach ( array_keys( $this->rows ) as $key ) {
			if ( str_starts_with( (string) $key, $prefix ) ) {
				unset( $this->rows[ $key ] );
			}
		}
	}

	/** @return array{0:string,1:int,2:string}|null */
	public function get( string $key ): ?array {
		return $this->rows[ $key ] ?? null;
	}

	public function same( string $key, string $checksum, int $target_type ): bool {
		$row = $this->rows[ $key ] ?? null;
		return null !== $row && $row[0] === $checksum && $row[1] === $target_type;
	}

	public function put( string $key, string $checksum, int $target_type, string $target_ref = '' ): bool {
		$target_ref = substr( $target_ref, 0, 64 );
		$row        = $this->rows[ $key ] ?? null;
		if ( null !== $row && $row[0] === $checksum && $row[1] === $target_type && $row[2] === $target_ref ) {
			return false;
		}
		$this->rows[ $key ] = array( $checksum, $target_type, $target_ref );
		if ( ! $this->dry_run ) {
			$this->pending[ $key ] = $this->rows[ $key ];
			if ( count( $this->pending ) >= self::BATCH ) {
				$this->flush();
			}
		}
		return true;
	}

	public function flush(): void {
		global $wpdb;
		if ( ! $this->pending ) {
			return;
		}
		$args = array( Schema::table( 'import_map' ) );
		foreach ( $this->pending as $key => [ $checksum, $type, $ref ] ) {
			array_push( $args, $this->source, substr( (string) $key, 0, 191 ), $checksum, $type, $ref, $this->run_id );
		}
		$wpdb->query( $wpdb->prepare( 'INSERT INTO %i (source, source_key, checksum, target_type, target_ref, run_id) VALUES ' . implode( ',', array_fill( 0, count( $this->pending ), '(%s, %s, %s, %d, %s, %d)' ) ) . ' ON DUPLICATE KEY UPDATE checksum = VALUES(checksum), target_type = VALUES(target_type), target_ref = VALUES(target_ref), run_id = VALUES(run_id)', $args ) ); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- one row of placeholders per item; the checker cannot count a variable-length VALUES list
		$this->writes += count( $this->pending );
		$this->pending = array();
	}

	public function writes(): int {
		return $this->writes;
	}
}
