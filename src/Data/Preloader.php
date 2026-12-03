<?php

namespace TarkvaAit\Data;

use TarkvaAit\Html\Served;
use TarkvaAit\Store\Exclusions;
use TarkvaAit\Store\FieldRegistry;
use TarkvaAit\Store\Schema;
use TarkvaAit\Store\TextStore;

defined( 'ABSPATH' ) || exit;

final class Preloader {

	/** @var array<int, array<int, array<int, array<int, string>>>> */
	private array $loaded = array();

	/** @var array<int, array<int, array<int, true>>> */
	private array $pending = array();

	public int $single_loads = 0;

	/** @var string[] */
	public array $single_ids = array();

	/** @var array<int, bool> */
	private array $all_terms = array();

	private const ALL_TERMS_LIMIT = 5000;

	/** @var string[]|null */
	private ?array $kept_types = null;

	/** @var string[]|null */
	private ?array $kept_taxonomies = null;

	public function __construct(
		private readonly TextStore $store,
		private readonly FieldRegistry $fields,
	) {}

	/** @param int[] $ids */
	public function prime( int $type, array $ids, int $lang_id ): void {
		foreach ( $ids as $id ) {
			$id = (int) $id;
			if ( $id >= 0 && ! isset( $this->loaded[ $lang_id ][ $type ][ $id ] ) ) {
				$this->pending[ $lang_id ][ $type ][ $id ] = true;
			}
		}
	}

	public function reset(): void {
		$this->loaded    = array();
		$this->pending   = array();
		$this->all_terms = array();
	}

	private function kept( int $type, int $id, string $field ): bool {
		if ( TextStore::OBJ_POST === $type ) {
			$this->kept_types ??= Exclusions::list( Exclusions::POST_TYPES );
			return $this->kept_types && in_array( get_post_type( $id ), $this->kept_types, true );
		}
		if ( TextStore::OBJ_TERM === $type && 'name' === $field ) {
			$this->kept_taxonomies ??= Exclusions::list( Exclusions::TAXONOMIES );
			if ( ! $this->kept_taxonomies ) {
				return false;
			}
			$term = \WP_Term::get_instance( $id );
			return $term instanceof \WP_Term && in_array( $term->taxonomy, $this->kept_taxonomies, true );
		}
		return false;
	}

	private function shown_as_written( int $type, int $id, int $field_id ): void {
		if ( ! Served::on() ) {
			return;
		}
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- plugin-owned tables, only for objects left as written
		Served::text( $wpdb->get_var( $wpdb->prepare( 'SELECT s.text FROM %i f JOIN %i s ON s.id = f.source_id WHERE f.object_type = %d AND f.object_id = %d AND f.field_id = %d', Schema::table( 'object_fields' ), Schema::table( 'sources' ), $type, $id, $field_id ) ) );
	}

	public function get( int $type, int $id, string $field, int $lang_id ): ?string {
		$row = $this->fields->find( $type, $field );
		if ( ! $row ) {
			return null;
		}
		if ( $this->kept( $type, $id, $field ) ) {
			$this->shown_as_written( $type, $id, (int) $row->id );
			return null;
		}
		if ( TextStore::OBJ_TERM === $type && ! isset( $this->all_terms[ $lang_id ] ) ) {
			$this->load_all_terms( $lang_id );
		}
		if ( TextStore::OBJ_TERM === $type && true === ( $this->all_terms[ $lang_id ] ?? false ) ) {
			return $this->loaded[ $lang_id ][ $type ][ $id ][ (int) $row->id ] ?? null;
		}
		if ( ! isset( $this->loaded[ $lang_id ][ $type ][ $id ] ) ) {
			if ( ! isset( $this->pending[ $lang_id ][ $type ][ $id ] ) ) {
				++$this->single_loads;
				$this->single_ids[] = $type . ':' . $id;
			}
			$this->pending[ $lang_id ][ $type ][ $id ] = true;
			$this->flush_pending( $type, $lang_id );
		}
		return $this->loaded[ $lang_id ][ $type ][ $id ][ (int) $row->id ] ?? null;
	}

	/** @param int[] $ids */
	public function mark_empty( int $type, array $ids, int $lang_id ): void {
		foreach ( $ids as $id ) {
			$this->loaded[ $lang_id ][ $type ][ (int) $id ] ??= array();
		}
	}

	private function load_all_terms( int $lang_id ): void {
		global $wpdb;
		unset( $wpdb );
		if ( (int) get_option( 'tarkva_ait_term_link_count', 0 ) > self::ALL_TERMS_LIMIT ) {
			$this->all_terms[ $lang_id ] = false;
			return;
		}
		$key = \TarkvaAit\Store\Cache::key( (string) $lang_id, 'terms', \TarkvaAit\Store\Cache::version( 'terms:' . $lang_id ) );
		$all = \TarkvaAit\Store\Cache::get( $key );
		if ( ! is_array( $all ) ) {
			$all = $this->store->load_all( TextStore::OBJ_TERM, $lang_id );
			\TarkvaAit\Store\Cache::set( $key, $all );
		}
		foreach ( $all as $id => $fields ) {
			$this->loaded[ $lang_id ][ TextStore::OBJ_TERM ][ $id ] = $fields;
		}
		if ( \TarkvaAit\Html\Served::on() ) {
			\TarkvaAit\Html\Served::all( TextStore::OBJ_TERM );
			foreach ( $all as $fields ) {
				\TarkvaAit\Html\Served::texts( $fields );
			}
		}
		$this->all_terms[ $lang_id ] = true;
	}

	private function flush_pending( int $type, int $lang_id ): void {
		$ids = array_keys( $this->pending[ $lang_id ][ $type ] ?? array() );
		unset( $this->pending[ $lang_id ][ $type ] );
		if ( ! $ids ) {
			return;
		}
		\TarkvaAit\Html\Served::objects( $type, $ids );
		$keys = array();
		foreach ( $ids as $id ) {
			$keys[ $id ] = \TarkvaAit\Store\Cache::key( (string) $lang_id, 'o', (string) $type, (string) $id );
		}
		$cached = \TarkvaAit\Store\Cache::get_many( array_values( $keys ) );
		$misses = array();
		foreach ( $keys as $id => $key ) {
			if ( isset( $cached[ $key ] ) && is_array( $cached[ $key ] ) ) {
				$this->loaded[ $lang_id ][ $type ][ $id ] = $cached[ $key ];
				\TarkvaAit\Html\Served::texts( $cached[ $key ] );
			} else {
				$misses[] = $id;
			}
		}
		if ( ! $misses ) {
			return;
		}
		$rows = $this->store->load_objects( $type, $misses, $lang_id );
		foreach ( $misses as $id ) {
			$this->loaded[ $lang_id ][ $type ][ $id ] = $rows[ $id ] ?? array();
			\TarkvaAit\Store\Cache::set( $keys[ $id ], $this->loaded[ $lang_id ][ $type ][ $id ] );
			\TarkvaAit\Html\Served::texts( $this->loaded[ $lang_id ][ $type ][ $id ] );
		}
	}
}
