<?php

namespace TarkvaAit\Queue;

use TarkvaAit\Store\Schema;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- set-based priority updates on the plugin's own queue table; values always go through $wpdb->prepare().

final class Importance {

	public const HOME    = 0;
	public const SITE    = 1;
	public const POPULAR = 2;
	public const OTHER   = 3;

	public const BOOST = 'tarkva_ait_importance_boost';

	private const CACHE = 'tarkva_ait_importance';

	private const POPULAR_PRODUCTS = 50;

	private const RECENT_POSTS = 20;

	/** @var array{home: int[], menu_posts: int[], menu_terms: int[], popular: int[]}|null */
	private static ?array $sets = null;

	/** @param array<string, mixed> $context */
	public static function rank( array $context ): int {
		$type = (string) ( $context['type'] ?? '' );
		$id   = (int) ( $context['id'] ?? 0 );
		$sets = self::sets();
		if ( 'post' === $type ) {
			if ( in_array( $id, $sets['home'], true ) || 'nav_menu_item' === ( $context['post_type'] ?? '' ) ) {
				return self::HOME;
			}
			if ( in_array( $id, $sets['menu_posts'], true ) ) {
				return self::SITE;
			}
			return in_array( $id, $sets['popular'], true ) ? self::POPULAR : self::OTHER;
		}
		if ( 'term' === $type ) {
			return in_array( $id, $sets['menu_terms'], true ) ? self::SITE : self::OTHER;
		}
		if ( 'page' === $type ) {
			return self::is_home_path( (string) ( $context['field'] ?? '' ) ) ? self::HOME : self::OTHER;
		}
		return in_array( $type, array( 'gettext', 'string', 'option', 'html' ), true ) ? self::SITE : self::OTHER;
	}

	/** @param array<string, mixed> $context */
	public static function priority( int $kind_priority, array $context ): int {
		return self::rank( $context ) * 10 + ( QueueStore::PRIO_SLUG === $kind_priority ? 0 : 5 );
	}

	public static function register(): void {
		add_action( self::BOOST, array( self::class, 'boost' ) );
		add_action( \TarkvaAit\Data\SyncJob::CATCHUP, array( self::class, 'boost' ), 20 );
		add_action( 'wp_update_nav_menu', array( self::class, 'forget' ) );
		add_action( 'update_option_page_on_front', array( self::class, 'forget' ) );
		add_action( 'update_option_show_on_front', array( self::class, 'forget' ) );
	}

	public static function forget(): void {
		self::$sets = null;
		delete_transient( self::CACHE );
	}

	public static function boost(): void {
		global $wpdb;
		$table = Schema::table( 'queue' );
		$sets  = self::sets();
		$rules = array(
			array( self::HOME, 'post', $sets['home'] ),
			array( self::SITE, 'post', $sets['menu_posts'] ),
			array( self::SITE, 'term', $sets['menu_terms'] ),
			array( self::POPULAR, 'post', $sets['popular'] ),
		);
		foreach ( $rules as [ $rank, $type, $ids ] ) {
			foreach ( array_chunk( $ids, 200 ) as $chunk ) {
				$wpdb->query( $wpdb->prepare( "UPDATE %i SET priority = %d + priority %% 10 WHERE state IN (0, 4) AND priority >= %d AND JSON_UNQUOTE(JSON_EXTRACT(context, '$.type')) = %s AND CAST(JSON_EXTRACT(context, '$.id') AS UNSIGNED) IN (" . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ")", array_merge( array( $table, $rank * 10, ( $rank + 1 ) * 10, $type ), $chunk ) ) ); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- a list of %d placeholders
			}
		}
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET priority = %d + priority %% 10 WHERE state IN (0, 4) AND priority >= %d AND JSON_UNQUOTE(JSON_EXTRACT(context, '$.post_type')) = %s", $table, self::HOME * 10, ( self::HOME + 1 ) * 10, 'nav_menu_item' ) );
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET priority = %d + priority %% 10 WHERE state IN (0, 4) AND priority >= %d AND JSON_UNQUOTE(JSON_EXTRACT(context, '$.type')) IN ('gettext', 'string', 'option', 'html')", $table, self::SITE * 10, ( self::SITE + 1 ) * 10 ) );
		$home = (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH );
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET priority = %d + priority %% 10 WHERE state IN (0, 4) AND priority >= %d AND JSON_UNQUOTE(JSON_EXTRACT(context, '$.type')) = %s AND JSON_UNQUOTE(JSON_EXTRACT(context, '$.field')) IN (%s, %s)", $table, self::HOME * 10, ( self::HOME + 1 ) * 10, 'page', '/' === $home ? '/' : $home, '' === $home ? '/' : rtrim( $home, '/' ) ) );
	}

	/** @return array{home: int[], menu_posts: int[], menu_terms: int[], popular: int[]} */
	private static function sets(): array {
		if ( null !== self::$sets ) {
			return self::$sets;
		}
		$cached = get_transient( self::CACHE );
		if ( is_array( $cached ) && isset( $cached['home'], $cached['menu_posts'], $cached['menu_terms'], $cached['popular'] ) ) {
			self::$sets = $cached;
			return self::$sets;
		}
		$home = array();
		if ( 'page' === get_option( 'show_on_front' ) && (int) get_option( 'page_on_front' ) ) {
			$home[] = (int) get_option( 'page_on_front' );
		}
		$menu_posts = array();
		$menu_terms = array();
		foreach ( array_unique( array_filter( array_map( 'intval', (array) get_nav_menu_locations() ) ) ) as $menu ) {
			foreach ( (array) wp_get_nav_menu_items( $menu ) as $item ) {
				if ( ! is_object( $item ) ) {
					continue;
				}
				if ( 'post_type' === ( $item->type ?? '' ) ) {
					$menu_posts[] = (int) $item->object_id;
				} elseif ( 'taxonomy' === ( $item->type ?? '' ) ) {
					$menu_terms[] = (int) $item->object_id;
				}
			}
		}
		if ( function_exists( 'wc_get_page_id' ) && wc_get_page_id( 'shop' ) > 0 ) {
			$menu_posts[] = (int) wc_get_page_id( 'shop' );
		}
		$popular = function_exists( 'wc_get_products' ) ? array_map( 'intval', (array) wc_get_products( array( 'status' => 'publish', 'orderby' => 'popularity', 'order' => 'DESC', 'limit' => self::POPULAR_PRODUCTS, 'return' => 'ids' ) ) ) : array();
		$recent  = get_posts( array( 'post_type' => array( 'post', 'page' ), 'post_status' => 'publish', 'numberposts' => self::RECENT_POSTS, 'fields' => 'ids' ) );
		self::$sets = array(
			'home'       => array_values( array_unique( $home ) ),
			'menu_posts' => array_values( array_unique( array_diff( $menu_posts, $home ) ) ),
			'menu_terms' => array_values( array_unique( $menu_terms ) ),
			'popular'    => array_values( array_unique( array_diff( array_merge( $popular, array_map( 'intval', $recent ) ), $home, $menu_posts ) ) ),
		);
		set_transient( self::CACHE, self::$sets, HOUR_IN_SECONDS );
		return self::$sets;
	}

	private static function is_home_path( string $path ): bool {
		$home = (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH );
		return '' === $path || '/' === $path || rtrim( $path, '/' ) === rtrim( $home, '/' );
	}
}
