<?php

namespace TarkvaAit\Slug;

use TarkvaAit\Store\Schema;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- plugin-owned tables (Schema::table()); values always go through $wpdb->prepare().

final class SlugStore {

	public const TYPE_POST = 1;
	public const TYPE_TERM = 2;
	public const TYPE_BASE = 5;

	public const STATUS_AUTO     = 1;
	public const STATUS_HUMAN    = 2;
	public const STATUS_LOCKED   = 3;
	public const STATUS_IMPORTED = 4;
	public const STATUS_REVIEW   = 5;

	/** @var array<string, string|false> */
	private array $cache = array();

	/** @var array<string, array<int, true>> */
	private array $pending = array();

	/** @var array<int, array<string,string>>|null */
	private ?array $bases = null;

	public static function post_namespace( string $post_type ): string {
		return 'post:' . $post_type;
	}

	public static function term_namespace( string $taxonomy ): string {
		return 'term:' . $taxonomy;
	}

	/** @param int[] $ids */
	public function prime( int $object_type, array $ids, int $lang_id ): void {
		global $wpdb;
		if ( self::TYPE_TERM === $object_type ) {
			if ( ! isset( $this->all_terms[ $lang_id ] ) ) {
				$this->load_all_terms( $lang_id );
			}
			if ( $this->all_terms[ $lang_id ] ) {
				return;
			}
		}
		foreach ( $ids as $id ) {
			$id = (int) $id;
			if ( $id && ! array_key_exists( "$object_type:$id:$lang_id", $this->cache ) ) {
				$this->pending[ "$object_type:$lang_id" ][ $id ] = true;
			}
		}
	}

	private function flush_pending( int $object_type, int $lang_id ): void {
		global $wpdb;
		$ids = array_keys( $this->pending[ "$object_type:$lang_id" ] ?? array() );
		unset( $this->pending[ "$object_type:$lang_id" ] );
		$ids = array_filter( $ids, fn( $id ) => ! array_key_exists( "$object_type:$id:$lang_id", $this->cache ) );
		if ( ! $ids ) {
			return;
		}
		$keys = array();
		foreach ( $ids as $id ) {
			$keys[ $id ] = \TarkvaAit\Store\Cache::key( (string) $lang_id, 's', (string) $object_type, (string) $id );
		}
		$cached = \TarkvaAit\Store\Cache::get_many( array_values( $keys ) );
		$misses = array();
		foreach ( $keys as $id => $key ) {
			if ( isset( $cached[ $key ] ) ) {
				$this->cache[ "$object_type:$id:$lang_id" ] = '' === $cached[ $key ] ? false : (string) $cached[ $key ];
			} else {
				$misses[]                                   = $id;
				$this->cache[ "$object_type:$id:$lang_id" ] = false;
			}
		}
		if ( ! $misses ) {
			return;
		}
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT object_id, slug FROM %i WHERE object_type = %d AND lang_id = %d AND is_current = 1 AND object_id IN (' . implode( ',', array_fill( 0, count( $misses ), '%d' ) ) . ')', array_merge( array( Schema::table( 'slugs' ), $object_type, $lang_id ), array_map( 'intval', $misses ) ) ) );
		foreach ( $rows as $r ) {
			$this->cache[ "$object_type:{$r->object_id}:$lang_id" ] = (string) $r->slug;
		}
		foreach ( $misses as $id ) {
			$v = $this->cache[ "$object_type:$id:$lang_id" ];
			\TarkvaAit\Store\Cache::set( $keys[ $id ], false === $v ? '' : $v );
		}
	}

	/** @var array<int, bool> */
	private array $all_terms = array();

	private function load_all_terms( int $lang_id ): void {
		global $wpdb;
		$table  = Schema::table( 'slugs' );
		$ckey   = \TarkvaAit\Store\Cache::key( (string) $lang_id, 'termslugs' );
		$cached = \TarkvaAit\Store\Cache::get( $ckey );
		if ( is_array( $cached ) ) {
			foreach ( $cached as $id => $slug ) {
				$this->cache[ self::TYPE_TERM . ':' . $id . ':' . $lang_id ] = (string) $slug;
			}
			$this->all_terms[ $lang_id ] = true;
			return;
		}
		$count = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE object_type = %d AND lang_id = %d AND is_current = 1', $table, self::TYPE_TERM, $lang_id ) );
		if ( $count > 20000 ) {
			$this->all_terms[ $lang_id ] = false;
			return;
		}
		$map = array();
		foreach ( $wpdb->get_results( $wpdb->prepare( 'SELECT object_id, slug FROM %i WHERE object_type = %d AND lang_id = %d AND is_current = 1', $table, self::TYPE_TERM, $lang_id ) ) as $r ) {
			$this->cache[ self::TYPE_TERM . ':' . $r->object_id . ':' . $lang_id ] = (string) $r->slug;
			$map[ (int) $r->object_id ]                                            = (string) $r->slug;
		}
		\TarkvaAit\Store\Cache::set( $ckey, $map );
		$this->all_terms[ $lang_id ] = true;
	}

	public function get( int $object_type, int $object_id, int $lang_id ): ?Slug {
		if ( self::TYPE_TERM === $object_type && ! isset( $this->all_terms[ $lang_id ] ) ) {
			$this->load_all_terms( $lang_id );
		}
		$key = "$object_type:$object_id:$lang_id";
		if ( self::TYPE_TERM === $object_type && true === $this->all_terms[ $lang_id ] && ! array_key_exists( $key, $this->cache ) ) {
			return null;
		}
		if ( ! array_key_exists( $key, $this->cache ) ) {
			$this->prime( $object_type, array( $object_id ), $lang_id );
			$this->flush_pending( $object_type, $lang_id );
		}
		$v = $this->cache[ $key ];
		return false === $v ? null : Slug::from_canonical( $v );
	}

	/** @return array<string,string> */
	public function bases( int $lang_id ): array {
		global $wpdb;
		if ( null === $this->bases ) {
			$cached = \TarkvaAit\Store\Cache::get( \TarkvaAit\Store\Cache::key( 'bases' ) );
			if ( is_array( $cached ) ) {
				$this->bases = $cached;
				return $this->bases[ $lang_id ] ?? array();
			}
			$this->bases = array();
			$rows        = $wpdb->get_results( $wpdb->prepare( 'SELECT lang_id, namespace, slug FROM %i WHERE object_type = 5 AND is_current = 1', Schema::table( 'slugs' ) ) );
			foreach ( $rows as $r ) {
				$this->bases[ (int) $r->lang_id ][ substr( (string) $r->namespace, 5 ) ] = (string) $r->slug;
			}
			\TarkvaAit\Store\Cache::set( \TarkvaAit\Store\Cache::key( 'bases' ), $this->bases );
		}
		return $this->bases[ $lang_id ] ?? array();
	}

	public function set_base( int $lang_id, string $base, string $word ): bool {
		global $wpdb;
		$source = Slug::from_input( $base );
		$slug   = Slug::from_input( $word );
		if ( ! $slug->is_empty() && $slug->value !== $source->value ) {
			return $this->save( self::TYPE_BASE, 0, $lang_id, 'base:' . $source->value, $slug, self::STATUS_HUMAN );
		}
		$wpdb->delete( Schema::table( 'slugs' ), array( 'object_type' => self::TYPE_BASE, 'lang_id' => $lang_id, 'namespace' => 'base:' . $source->value ) );
		$this->bases = null;
		\TarkvaAit\Store\Cache::bump();
		return true;
	}

	/**
	 * @param string[] $slugs
	 * @return object[]
	 */
	public function lookup( int $lang_id, array $slugs ): array {
		global $wpdb;
		$slugs = array_values( array_unique( $slugs ) );
		if ( ! $slugs ) {
			return array();
		}
		return $wpdb->get_results( $wpdb->prepare( 'SELECT object_type, object_id, namespace, parent_id, slug, is_current FROM %i WHERE lang_id = %d AND slug IN (' . implode( ',', array_fill( 0, count( $slugs ), '%s' ) ) . ')', array_merge( array( Schema::table( 'slugs' ), $lang_id ), $slugs ) ) );
	}

	private static function exists( int $type, int $id ): bool {
		return match ( $type ) {
			self::TYPE_POST => null !== get_post( $id ),
			self::TYPE_TERM => null !== get_term( $id ) && ! is_wp_error( get_term( $id ) ),
			default         => true,
		};
	}

	public function release_auto( int $object_type, int $object_id, int $lang_id, string $namespace, Slug $slug, int $parent_id = 0 ): void {
		global $wpdb;
		$released = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE lang_id = %d AND namespace = %s AND parent_type = 0 AND parent_id = %d AND slug = %s AND status = %d AND NOT ( object_type = %d AND object_id = %d )', Schema::table( 'slugs' ), $lang_id, $namespace, $parent_id, $slug->value, self::STATUS_AUTO, $object_type, $object_id ) );
		if ( $released ) {
			$this->cache     = array();
			$this->bases     = null;
			$this->all_terms = array();
		}
	}

	public function save( int $object_type, int $object_id, int $lang_id, string $namespace, Slug $slug, int $status, int $parent_id = 0, ?string $source_hash = null ): bool {
		global $wpdb;
		$table = Schema::table( 'slugs' );
		$now   = current_time( 'mysql', true );

		$previous = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT slug FROM %i WHERE object_type = %d AND object_id = %d AND lang_id = %d AND namespace = %s AND is_current = 1 LIMIT 1', $table, $object_type, $object_id, $lang_id, $namespace ) );
		$existing = $wpdb->get_row( $wpdb->prepare( 'SELECT id, object_type, object_id FROM %i WHERE lang_id = %d AND namespace = %s AND parent_type = 0 AND parent_id = %d AND slug = %s', $table, $lang_id, $namespace, $parent_id, $slug->value ) );
		if ( $existing && ( (int) $existing->object_type !== $object_type || (int) $existing->object_id !== $object_id ) && ! self::exists( (int) $existing->object_type, (int) $existing->object_id ) ) {
			$wpdb->delete( $table, array( 'id' => $existing->id ) );
			$existing = null;
		}
		if ( $existing ) {
			if ( (int) $existing->object_type !== $object_type || (int) $existing->object_id !== $object_id ) {
				return false;
			}
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET is_current = 0 WHERE object_type = %d AND object_id = %d AND lang_id = %d AND namespace = %s AND id <> %d', $table, $object_type, $object_id, $lang_id, $namespace, $existing->id ) );
			$wpdb->update( $table, array( 'is_current' => 1, 'status' => $status, 'updated_at' => $now ), array( 'id' => $existing->id ) );
		} else {
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET is_current = 0 WHERE object_type = %d AND object_id = %d AND lang_id = %d AND namespace = %s', $table, $object_type, $object_id, $lang_id, $namespace ) );
			$ok = $wpdb->insert(
				$table,
				array(
					'lang_id'     => $lang_id,
					'namespace'   => $namespace,
					'parent_type' => 0,
					'parent_id'   => $parent_id,
					'object_type' => $object_type,
					'object_id'   => $object_id,
					'slug'        => $slug->value,
					'is_current'  => 1,
					'status'      => $status,
					'source_hash' => $source_hash,
					'updated_at'  => $now,
				)
			);
			if ( ! $ok ) {
				return false;
			}
		}
		unset( $this->cache[ "$object_type:$object_id:$lang_id" ] );
		$this->bases     = null;
		$this->all_terms = array();
		do_action( 'tarkva_ait_slug_changed', $object_type, $object_id, $lang_id, $slug, '' !== $previous && $previous !== $slug->value ? Slug::from_canonical( $previous ) : null );
		return true;
	}

	public function flush(): void {
		$this->cache     = array();
		$this->bases     = null;
		$this->all_terms = array();
	}
}
