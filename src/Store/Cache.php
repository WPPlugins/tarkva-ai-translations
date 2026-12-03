<?php

namespace TarkvaAit\Store;

use TarkvaAit\Core\Module;
use TarkvaAit\Plugin;

defined( 'ABSPATH' ) || exit;

final class Cache implements Module {

	public const GROUP  = 'tarkva_ait_obj';
	private const GEN   = 'tarkva_ait_cache_generation';
	private const TTL   = DAY_IN_SECONDS;

	public static function enabled(): bool {
		return (bool) apply_filters( 'tarkva_ait_object_cache_enabled', wp_using_ext_object_cache() );
	}

	private static ?int $generation = null;

	private static bool $stale = false;

	public static function key( string ...$parts ): string {
		return self::generation() . ':' . implode( ':', $parts );
	}

	private static function generation(): int {
		if ( null === self::$generation ) {
			global $wpdb;
			self::$generation = self::enabled() ? max( 1, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, self::GEN ) ) ) : 1; // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- read past the object cache on purpose: a cache that ignores WP-CLI would hide changes made there
		}
		return self::$generation;
	}

	private static function later(): void {
		if ( self::$stale || ! defined( 'WP_CLI' ) || ! WP_CLI ) {
			return;
		}
		self::$stale = true;
		add_action( 'shutdown', array( self::class, 'bump' ) );
	}

	/**
	 * @param string[] $keys
	 * @return array<string, mixed>
	 */
	public static function get_many( array $keys ): array {
		if ( ! self::enabled() || ! $keys ) {
			return array();
		}
		$out = array();
		foreach ( wp_cache_get_multiple( $keys, self::GROUP ) as $k => $v ) {
			if ( false !== $v ) {
				$out[ (string) $k ] = $v;
			}
		}
		return $out;
	}

	public static function get( string $key ): mixed {
		return self::enabled() ? wp_cache_get( $key, self::GROUP ) : false;
	}

	public static function set( string $key, mixed $value ): void {
		if ( self::enabled() ) {
			wp_cache_set( $key, $value, self::GROUP, self::TTL );
		}
	}

	public static function delete( string $key ): void {
		if ( self::enabled() ) {
			wp_cache_delete( $key, self::GROUP );
		}
	}

	public static function version( string $name ): string {
		if ( ! self::enabled() ) {
			return '0';
		}
		$version = wp_cache_get( 'v:' . $name, self::GROUP );
		if ( ! is_string( $version ) || '' === $version ) {
			$version = self::renew( $name );
		}
		return $version;
	}

	public static function renew( string $name ): string {
		$version = uniqid( '', true );
		if ( self::enabled() ) {
			wp_cache_set( 'v:' . $name, $version, self::GROUP );
		}
		return $version;
	}

	public static function bump(): void {
		global $wpdb;
		$next = max( 1, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, self::GEN ) ) ) + 1; // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- see generation()
		$wpdb->query( $wpdb->prepare( "INSERT INTO %i (option_name, option_value, autoload) VALUES (%s, %s, 'off') ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)", $wpdb->options, self::GEN, (string) $next ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- written past the object cache on purpose, read the same way in generation()
		self::$generation = $next;
	}

	private Plugin $plugin;

	public function register( Plugin $plugin ): void {
		$this->plugin = $plugin;
		add_option( self::GEN, 1, '', true );
		add_action( 'tarkva_ait_translation_saved', array( $this, 'on_translation_saved' ), 5, 2 );
		add_action( 'tarkva_ait_translation_deleted', array( $this, 'on_translation_saved' ), 5, 2 );
		add_action( 'tarkva_ait_object_linked', array( $this, 'on_object_linked' ), 5, 2 );
		add_action( 'tarkva_ait_slug_changed', array( $this, 'on_slug_changed' ), 5, 3 );
		add_action( 'post_updated', array( $this, 'on_post_updated' ), 5, 3 );
		add_action( 'edited_term', array( $this, 'on_term_edited' ), 5, 0 );
		foreach ( array( 'tarkva_ait_import_finished', 'tarkva_ait_language_added', 'tarkva_ait_language_updated', 'tarkva_ait_language_removed', 'tarkva_ait_sync_finished' ) as $hook ) {
			add_action( $hook, array( self::class, 'bump' ) );
		}
	}

	public function on_translation_saved( mixed $source_id = 0, mixed $lang_id = 0 ): void {
		self::later();
		if ( ! self::enabled() ) {
			return;
		}
		$terms = false;
		$store = $this->plugin->get( 'text_store' );
		$src   = $store->source( (int) $source_id );
		if ( $src ) {
			self::delete( self::key( (string) $lang_id, 'tm', bin2hex( (string) $src->hash ) ) );
		}
		foreach ( $store->objects_using( (int) $source_id ) as [ $type, $id ] ) {
			self::delete( self::key( (string) $lang_id, 'o', (string) $type, (string) $id ) );
			self::delete( self::key( (string) $lang_id, 'ds', (string) $type ) );
			$terms = $terms || TextStore::OBJ_TERM === $type;
		}
		if ( $terms ) {
			self::renew( 'terms:' . $lang_id );
		}
	}

	public function on_object_linked( mixed $type = 0, mixed $id = 0 ): void {
		self::later();
		if ( ! self::enabled() ) {
			return;
		}
		foreach ( $this->plugin->registry()->targets() as $lang ) {
			self::delete( self::key( (string) $lang->id, 'o', (string) $type, (string) $id ) );
			self::delete( self::key( (string) $lang->id, 'ds', (string) $type ) );
			if ( TextStore::OBJ_TERM === (int) $type ) {
				self::renew( 'terms:' . $lang->id );
			}
		}
	}

	public function on_slug_changed( mixed $type = 0, mixed $id = 0, mixed $lang_id = 0 ): void {
		self::later();
		if ( ! self::enabled() ) {
			return;
		}
		$langs = (int) $lang_id ? array( (int) $lang_id ) : array_map( static fn( $l ): int => $l->id, $this->plugin->registry()->targets() );
		foreach ( $langs as $l ) {
			self::delete( self::key( (string) $l, 's', (string) $type, (string) $id ) );
			self::delete( self::key( (string) $l, 'termslugs' ) );
			wp_cache_set( 'pathgen:' . $l, uniqid( '', true ), self::GROUP );
		}
		self::delete( self::key( 'bases' ) );
	}

	/**
	 * @param mixed $id
	 * @param mixed $after
	 * @param mixed $before
	 */
	public function on_post_updated( mixed $id = 0, mixed $after = null, mixed $before = null ): void {
		if ( $after instanceof \WP_Post && $before instanceof \WP_Post && ( $after->post_name !== $before->post_name || $after->post_parent !== $before->post_parent ) ) {
			$this->new_paths();
		}
	}

	public function on_term_edited(): void {
		$this->new_paths();
	}

	private function new_paths(): void {
		self::later();
		if ( ! self::enabled() ) {
			return;
		}
		foreach ( $this->plugin->registry()->targets() as $lang ) {
			wp_cache_set( 'pathgen:' . $lang->id, uniqid( '', true ), self::GROUP );
		}
		$this->plugin->get( 'link_translator' )->flush();
	}

	public static function path_generation( int $lang_id ): string {
		$gen = wp_cache_get( 'pathgen:' . $lang_id, self::GROUP );
		if ( ! is_string( $gen ) || '' === $gen ) {
			$gen = uniqid( '', true );
			wp_cache_add( 'pathgen:' . $lang_id, $gen, self::GROUP );
			$gen = (string) ( wp_cache_get( 'pathgen:' . $lang_id, self::GROUP ) ?: $gen );
		}
		return $gen;
	}
}
