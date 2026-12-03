<?php

namespace TarkvaAit\Compat\Cache;

use TarkvaAit\Core\Module;
use TarkvaAit\Plugin;
use TarkvaAit\Store\Schema;
use TarkvaAit\Store\TextStore;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- plugin-owned tables (Schema::table()); values always go through $wpdb->prepare().

final class CachePurgeModule implements Module {

	private Plugin $plugin;

	/** @var array<string, true> */
	private array $urls = array();

	/** @var array<string, true> */
	private array $seen = array();

	/** @var array<int, true> */
	private array $posts = array();

	/** @var string[] */
	private array $purging = array();

	public const OPTION = 'tarkva_ait_cache_purge';

	public const WARM = 'tarkva_ait_cache_warm';

	public const WARM_HOOK = 'tarkva_ait_cache_warm';

	private const WARM_MAX = 500;

	private const WARM_SECONDS = 20;

	public function register( Plugin $plugin ): void {
		$this->plugin = $plugin;
		if ( ! $plugin->registry()->is_configured() || '0' === (string) get_option( self::OPTION, '1' ) ) {
			return;
		}
		add_action( 'tarkva_ait_translation_saved', array( $this, 'translation_saved' ), 20, 2 );
		add_action( 'tarkva_ait_translation_deleted', array( $this, 'translation_saved' ), 20, 2 );
		add_action( 'tarkva_ait_slug_changed', array( $this, 'object_changed' ), 20, 5 );
		add_action( 'save_post', array( $this, 'post_saved' ), 99, 1 );
		add_action( 'edited_term', array( $this, 'term_saved' ), 99, 1 );
		add_action( 'shutdown', array( $this, 'purge' ), 0 );
		add_action( self::WARM_HOOK, array( $this, 'warm' ) );
		add_filter( 'cloudflare_purge_by_url', array( $this, 'cloudflare' ), 10, 2 );
	}

	public static function active(): bool {
		return (bool) self::detected() || has_filter( 'tarkva_ait_purge_urls' );
	}

	/** @return string[] */
	public static function detected(): array {
		$found = array(
			'WP Rocket'                 => function_exists( 'rocket_clean_files' ),
			'LiteSpeed Cache'           => defined( 'LSCWP_V' ),
			'W3 Total Cache'            => function_exists( 'w3tc_flush_url' ),
			'WP Super Cache'            => function_exists( 'wpsc_delete_url_cache' ),
			'WP Fastest Cache'          => class_exists( 'WpFastestCache' ),
			'Hummingbird'               => defined( 'WPHB_VERSION' ),
			'WP-Optimize'               => class_exists( 'WPO_Page_Cache' ),
			'SiteGround Speed Optimizer' => function_exists( 'sg_cachepress_purge_cache' ),
			'Nginx Helper'              => isset( $GLOBALS['nginx_purger'] ),
			'Proxy Cache Purge'         => class_exists( 'VarnishPurger' ),
			'Cache Enabler'             => has_action( 'cache_enabler_clear_page_cache_by_url' ) || class_exists( 'Cache_Enabler' ),
			'FlyingPress'               => is_callable( array( 'FlyingPress\\Purge', 'purge_urls' ) ),
			'Super Page Cache'          => has_action( 'swcfpc_purge_cache' ),
			'NitroPack'                 => function_exists( 'nitropack_sdk_purge' ),
			'Breeze'                    => has_action( 'breeze_clear_all_cache' ),
			'Cloudflare'                => null !== self::cloudflare_hooks(),
		);
		return array_keys( array_filter( $found ) );
	}

	public function translation_saved( mixed $source_id = 0, mixed $lang_id = 0 ): void {
		if ( ! self::active() ) {
			return;
		}
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT object_type, object_id FROM %i WHERE source_id = %d AND object_type IN (%d, %d) UNION SELECT object_type, object_id FROM %i WHERE source_id = %d AND object_type IN (%d, %d) LIMIT 200',
				Schema::table( 'object_fields' ),
				(int) $source_id,
				TextStore::OBJ_POST,
				TextStore::OBJ_TERM,
				Schema::table( 'object_strings' ),
				(int) $source_id,
				TextStore::OBJ_POST,
				TextStore::OBJ_TERM
			)
		);
		foreach ( (array) $rows as $r ) {
			$this->object_changed( (int) $r->object_type, (int) $r->object_id, (int) $lang_id );
		}
	}

	public function post_saved( mixed $post_id ): void {
		if ( self::active() && ! wp_is_post_revision( (int) $post_id ) ) {
			$this->object_changed( TextStore::OBJ_POST, (int) $post_id, 0 );
		}
	}

	public function term_saved( mixed $term_id ): void {
		if ( self::active() ) {
			$this->object_changed( TextStore::OBJ_TERM, (int) $term_id, 0 );
		}
	}

	public static function previous_url( string $url, mixed $slug, mixed $previous ): ?string {
		if ( ! $slug instanceof \TarkvaAit\Slug\Slug || ! $previous instanceof \TarkvaAit\Slug\Slug || $slug->equals( $previous ) ) {
			return null;
		}
		$new = '/' . $slug->to_url_segment();
		$at  = strrpos( $url, $new . '/' );
		$at  = false === $at && str_ends_with( $url, $new ) ? strlen( $url ) - strlen( $new ) : $at;
		return false === $at ? null : substr_replace( $url, '/' . $previous->to_url_segment(), $at, strlen( $new ) );
	}

	public function object_changed( mixed $type = 0, mixed $id = 0, mixed $lang_id = 0, mixed $slug = null, mixed $previous = null ): void {
		if ( ! self::active() ) {
			return;
		}
		$links = $this->plugin->get( 'links' );
		$langs = (int) $lang_id ? array_filter( array( $this->plugin->registry()->by_id( (int) $lang_id ) ) ) : $this->plugin->registry()->targets();
		if ( $slug instanceof \TarkvaAit\Slug\Slug && ! $previous instanceof \TarkvaAit\Slug\Slug ) {
			$term     = TextStore::OBJ_TERM === (int) $type ? get_term( (int) $id ) : null;
			$original = TextStore::OBJ_POST === (int) $type ? (string) get_post_field( 'post_name', (int) $id, 'raw' ) : ( $term instanceof \WP_Term ? $term->slug : '' );
			$previous = '' !== $original ? \TarkvaAit\Slug\Slug::from_input( $original ) : null;
		}
		if ( TextStore::OBJ_POST === (int) $type && (int) $lang_id ) {
			$this->posts[ (int) $id ] = true;
		}
		foreach ( $langs as $lang ) {
			if ( $lang->is_source() || isset( $this->seen[ "$type:$id:{$lang->id}" ] ) ) {
				continue;
			}
			$this->seen[ "$type:$id:{$lang->id}" ] = true;
			$url = $links->in_language(
				$lang,
				static function () use ( $type, $id ) {
					if ( TextStore::OBJ_POST === (int) $type ) {
						return 'publish' === get_post_status( (int) $id ) ? get_permalink( (int) $id ) : '';
					}
					$link = TextStore::OBJ_TERM === (int) $type ? get_term_link( (int) $id ) : '';
					return is_string( $link ) ? $link : '';
				}
			);
			if ( is_string( $url ) && '' !== $url ) {
				$this->urls[ $url ] = true;
				$old = self::previous_url( $url, $slug, $previous );
				if ( null !== $old ) {
					$this->urls[ $old ] = true;
				}
			}
			if ( TextStore::OBJ_POST === (int) $type && class_exists( 'WpFastestCache' ) ) {
				$links->in_language( $lang, static fn() => do_action( 'wpfc_clear_post_cache_by_id', false, (int) $id ) );
			}
			if ( TextStore::OBJ_POST === (int) $type && defined( 'WPHB_VERSION' ) ) {
				$links->in_language( $lang, static fn() => do_action( 'wphb_clear_page_cache', (int) $id ) );
			}
		}
	}

	/**
	 * @param mixed $urls
	 * @param mixed $post_id
	 */
	public function cloudflare( mixed $urls, mixed $post_id = 0 ): mixed {
		if ( ! is_array( $urls ) || ! (int) $post_id ) {
			return $urls;
		}
		$links = $this->plugin->get( 'links' );
		foreach ( $this->plugin->registry()->targets() as $lang ) {
			$url = $links->in_language( $lang, static fn() => get_permalink( (int) $post_id ) );
			if ( is_string( $url ) && '' !== $url ) {
				$urls[] = $url;
			}
		}
		return array_values( array_unique( array_merge( $urls, $this->purging ) ) );
	}

	private static function cloudflare_hooks(): ?object {
		$hooks = $GLOBALS['cloudflareHooks'] ?? null;
		return is_object( $hooks ) && method_exists( $hooks, 'purgeCacheByRelevantURLs' ) ? $hooks : null;
	}

	public function purge(): void {
		if ( ! $this->urls && ! $this->posts ) {
			return;
		}
		$urls        = array_keys( $this->urls );
		$posts       = array_keys( $this->posts );
		$this->urls  = array();
		$this->posts = array();
		$urls = (array) apply_filters( 'tarkva_ait_purge_urls', $urls );
		$cloudflare = self::cloudflare_hooks();
		if ( $cloudflare && $posts ) {
			$this->purging = array_values( array_filter( $urls, 'is_string' ) );
			$cloudflare->purgeCacheByRelevantURLs( $posts );
			$this->purging = array();
		}
		if ( function_exists( 'rocket_clean_files' ) ) {
			rocket_clean_files( $urls );
		}
		$flying = array( 'FlyingPress\\Purge', 'purge_urls' );
		if ( is_callable( $flying ) ) {
			call_user_func( $flying, $urls );
		}
		if ( has_action( 'swcfpc_purge_cache' ) ) {
			do_action( 'swcfpc_purge_cache', $urls ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Super Page Cache's own purge action
		}
		if ( has_action( 'breeze_clear_all_cache' ) ) {
			do_action( 'breeze_clear_all_cache' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Breeze's own purge action; it has none by URL
		}
		foreach ( $urls as $url ) {
			if ( defined( 'LSCWP_V' ) ) {
				do_action( 'litespeed_purge_url', $url ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache's own purge action
			}
			if ( function_exists( 'w3tc_flush_url' ) ) {
				w3tc_flush_url( $url );
			}
			if ( function_exists( 'wpsc_delete_url_cache' ) ) {
				wpsc_delete_url_cache( $url );
			}
			$wpo = array( 'WPO_Page_Cache', 'delete_cache_by_url' );
			if ( is_callable( $wpo ) ) {
				call_user_func( $wpo, $url );
			}
			if ( function_exists( 'sg_cachepress_purge_cache' ) ) {
				sg_cachepress_purge_cache( $url );
			}
			if ( isset( $GLOBALS['nginx_purger'] ) && is_object( $GLOBALS['nginx_purger'] ) && method_exists( $GLOBALS['nginx_purger'], 'purge_url' ) ) {
				$GLOBALS['nginx_purger']->purge_url( $url );
			}
			$varnish = array( 'VarnishPurger', 'purge_url' );
			if ( is_callable( $varnish ) ) {
				call_user_func( $varnish, $url );
			}
			if ( has_action( 'cache_enabler_clear_page_cache_by_url' ) ) {
				do_action( 'cache_enabler_clear_page_cache_by_url', $url ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Cache Enabler's own purge action
			}
			if ( function_exists( 'nitropack_sdk_purge' ) ) {
				nitropack_sdk_purge( $url );
			}
		}
		$waiting = (array) get_option( self::WARM, array() );
		foreach ( $urls as $url ) {
			if ( ! isset( $waiting[ $url ] ) && count( $waiting ) < self::WARM_MAX ) {
				$waiting[ $url ] = time();
			}
		}
		update_option( self::WARM, $waiting, false );
		if ( ! wp_next_scheduled( self::WARM_HOOK ) ) {
			wp_schedule_single_event( time() + 60, self::WARM_HOOK );
		}
	}

	public function warm(): void {
		$urls = (array) get_option( self::WARM, array() );
		if ( ! $urls ) {
			return;
		}
		$busy = apply_filters( 'tarkva_ait_queue_running', false ) && $this->plugin->get( 'queue' )->waiting( array_keys( $this->plugin->registry()->targets( true ) ) );
		if ( $busy && time() - (int) min( $urls ) < HOUR_IN_SECONDS ) {
			wp_schedule_single_event( time() + 5 * MINUTE_IN_SECONDS, self::WARM_HOOK );
			return;
		}
		$stop = time() + self::WARM_SECONDS;
		while ( $urls && time() < $stop ) {
			$url = (string) array_key_first( $urls );
			unset( $urls[ $url ] );
			update_option( self::WARM, $urls, false );
			wp_remote_get(
				(string) apply_filters( 'tarkva_ait_capture_fetch_url', $url ),
				array(
					'timeout'     => 15,
					'redirection' => 2,
					'sslverify'   => (bool) apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core's filter for requests to the site itself
					'user-agent'  => 'Mozilla/5.0 (compatible; TarkvaAiTranslations; cache preload)',
				)
			);
		}
		if ( $urls ) {
			wp_schedule_single_event( time() + 1, self::WARM_HOOK );
		}
	}
}
