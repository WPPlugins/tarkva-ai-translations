<?php

namespace TarkvaAit\Compat\Aioseo;

use TarkvaAit\Core\Module;
use TarkvaAit\Language\Language;
use TarkvaAit\Plugin;
use TarkvaAit\Queue\QueueStore;
use TarkvaAit\Seo\Sitemaps;
use TarkvaAit\Store\FieldRegistry;
use TarkvaAit\Store\Kses;
use TarkvaAit\Store\Text;
use TarkvaAit\Store\TextStore;

defined( 'ABSPATH' ) || exit;

final class AioseoModule implements Module {

	public const WALK = 'tarkva_ait_aioseo_walk';

	private const FIELDS = array(
		'title'               => 'title',
		'description'         => 'description',
		'og_title'            => 'title',
		'og_description'      => 'description',
		'twitter_title'       => 'title',
		'twitter_description' => 'description',
	);

	private const TAGS = '/#(post_(content|excerpt)|current_(date|day|month)|page_number|search_term|archive_|woocommerce_|post_modified_date)/';

	private const WALK_SIZE = 100;

	private Plugin $plugin;

	/** @var list<array<string, mixed>> */
	private array $more = array();

	public function register( Plugin $plugin ): void {
		$this->plugin = $plugin;
		if ( $plugin->registry()->is_configured() ) {
			add_action( 'plugins_loaded', array( $this, 'init' ), 20 );
		}
	}

	public function init(): void {
		if ( ! function_exists( 'aioseo' ) ) {
			return;
		}
		add_filter( 'aioseo_facebook_tags', array( $this, 'locale' ), 20, 1 );
		add_action( 'aioseo_insert_post', array( $this, 'sync' ), 20, 1 );
		add_action( 'save_post', array( $this, 'sync' ), 40, 1 );
		add_action( 'tarkva_ait_sync_finished', array( $this, 'walk_start' ), 30, 0 );
		add_action( self::WALK, array( $this, 'walk' ), 10, 1 );
		add_filter( 'aioseo_title', array( $this, 'title' ), 20, 1 );
		add_filter( 'aioseo_description', array( $this, 'description' ), 20, 1 );
		add_filter( 'aioseo_facebook_tags', array( $this, 'facebook' ), 20, 1 );
		add_filter( 'aioseo_twitter_tags', array( $this, 'twitter' ), 20, 1 );
		add_filter( 'tarkva_ait_sitemap_index_path', array( $this, 'sitemap_path' ) );
		add_filter( 'aioseo_sitemap_indexes', array( $this, 'indexes' ) );
		add_filter( 'aioseo_sitemap_post', array( $this, 'post_entry' ), 10, 2 );
		add_filter( 'aioseo_sitemap_term', array( $this, 'term_entry' ), 10, 2 );
		foreach ( array( 'aioseo_sitemap_posts', 'aioseo_sitemap_terms', 'aioseo_sitemap_post_archives', 'aioseo_sitemap_additional_pages', 'aioseo_sitemap_author_archives', 'aioseo_sitemap_date_archives' ) as $hook ) {
			add_filter( $hook, array( $this, 'entries' ) );
		}
	}

	public function walk_start(): void {
		if ( ! wp_next_scheduled( self::WALK, array( 0 ) ) ) {
			wp_schedule_single_event( time(), self::WALK, array( 0 ) );
		}
	}

	public function walk( mixed $after = 0 ): void {
		global $wpdb;
		$types = FieldRegistry::post_types();
		if ( ! $types ) {
			return;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter -- placeholders built from a count
		$ids = (array) $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM %i WHERE ID > %d AND post_status = 'publish' AND post_type IN (" . implode( ',', array_fill( 0, count( $types ), '%s' ) ) . ') ORDER BY ID LIMIT %d', array_merge( array( $wpdb->posts, absint( $after ) ), $types, array( self::WALK_SIZE ) ) ) );
		foreach ( $ids as $id ) {
			$this->sync( (int) $id );
		}
		if ( self::WALK_SIZE === count( $ids ) ) {
			wp_schedule_single_event( time() + 1, self::WALK, array( (int) end( $ids ) ) );
		}
	}

	public function sync( mixed $post_id ): void {
		$post   = get_post( absint( $post_id ) );
		$source = $this->plugin->registry()->source();
		if ( ! $post || ! $source || wp_is_post_revision( $post ) || ! in_array( $post->post_type, FieldRegistry::post_types(), true ) ) {
			return;
		}
		$values = self::page_texts( $post );
		$store  = $this->plugin->get( 'text_store' );
		$fields = $this->plugin->get( 'fields' );
		foreach ( self::FIELDS as $key => $type ) {
			if ( ! array_key_exists( $key, $values ) ) {
				continue;
			}
			$fid  = $fields->id( TextStore::OBJ_POST, 'aioseo:' . $key, Text::FORMAT_PLAIN, 'compat:aioseo' );
			$text = trim( (string) $values[ $key ] );
			if ( ! Text::is_translatable( $text ) ) {
				$store->unlink( TextStore::OBJ_POST, $post->ID, $fid );
				continue;
			}
			$sid = $store->source_id( $text, Text::FORMAT_PLAIN, $source->id );
			$store->link( TextStore::OBJ_POST, $post->ID, $fid, $sid );
			if ( 'publish' !== $post->post_status || '' !== $post->post_password || FieldRegistry::waits_for_page( $post->post_type ) ) {
				continue;
			}
			foreach ( $this->plugin->registry()->targets() as $lang ) {
				if ( ! $store->translation( $sid, $lang->id ) ) {
					$this->plugin->get( 'queue' )->enqueue( $sid, $lang->id, QueueStore::KIND_TEXT, QueueStore::PRIO_SHORT, array( 'type' => 'post', 'id' => $post->ID, 'post_type' => $post->post_type, 'field' => 'aioseo:' . $key, 'item' => $type ) );
				}
			}
		}
	}

	/** @return array<string, string|null> */
	public static function page_texts( \WP_Post $post ): array {
		$out = array();
		try {
			$meta = class_exists( \AIOSEO\Plugin\Common\Models\Post::class ) ? \AIOSEO\Plugin\Common\Models\Post::getPost( $post->ID ) : aioseo()->meta->metaData->getMetaData( $post );
		} catch ( \Throwable ) {
			return $out;
		}
		foreach ( array_keys( self::FIELDS ) as $key ) {
			$raw = is_object( $meta ) && isset( $meta->$key ) ? trim( (string) $meta->$key ) : '';
			if ( preg_match( self::TAGS, $raw ) ) {
				$out[ $key ] = null;
			} elseif ( '' !== $raw ) {
				try {
					$out[ $key ] = (string) aioseo()->tags->replaceTags( $raw, $post->ID );
				} catch ( \Throwable ) {
					$out[ $key ] = null;
				}
			}
		}
		return $out;
	}

	/** @param list<string> $keys */
	private function stored( array $keys ): ?string {
		$lang = $this->plugin->context()->current();
		$obj  = get_queried_object();
		if ( ! $lang || $lang->is_source() || ! $obj instanceof \WP_Post ) {
			return null;
		}
		foreach ( $keys as $key ) {
			$text = $this->plugin->get( 'preloader' )->get( TextStore::OBJ_POST, $obj->ID, 'aioseo:' . $key, $lang->id );
			if ( null !== $text ) {
				return $text;
			}
		}
		return null;
	}

	/** @param list<string> $keys */
	private function text( mixed $value, array $keys ): mixed {
		if ( ! is_string( $value ) ) {
			return $value;
		}
		$lang = $this->plugin->context()->current();
		if ( ! $lang || $lang->is_source() ) {
			do_action( 'tarkva_ait_aioseo_source_text', $keys[0], $value );
			return $value;
		}
		$text = $this->stored( $keys ) ?? apply_filters( 'tarkva_ait_aioseo_text', $value, $keys[0] );
		return Kses::text( is_string( $text ) ? $text : $value );
	}

	public function title( mixed $value ): mixed {
		return $this->text( $value, array( 'title' ) );
	}

	public function description( mixed $value ): mixed {
		return $this->text( $value, array( 'description' ) );
	}

	public function facebook( mixed $tags ): mixed {
		if ( is_array( $tags ) ) {
			foreach ( array( 'og:title' => array( 'og_title', 'title' ), 'og:description' => array( 'og_description', 'description' ) ) as $tag => $keys ) {
				if ( isset( $tags[ $tag ] ) ) {
					$tags[ $tag ] = $this->text( $tags[ $tag ], $keys );
				}
			}
		}
		return $tags;
	}

	public function twitter( mixed $tags ): mixed {
		if ( is_array( $tags ) ) {
			foreach ( array( 'twitter:title' => array( 'twitter_title', 'og_title', 'title' ), 'twitter:description' => array( 'twitter_description', 'og_description', 'description' ) ) as $tag => $keys ) {
				if ( isset( $tags[ $tag ] ) ) {
					$tags[ $tag ] = $this->text( $tags[ $tag ], $keys );
				}
			}
		}
		return $tags;
	}

	private function in_default_language(): bool {
		$lang = $this->plugin->context()->current();
		return ! $lang || $lang->is_source();
	}

	private static function home(): string {
		return untrailingslashit( (string) get_option( 'home' ) );
	}

	/** @return Language[] */
	private function languages(): array {
		return array_filter( $this->plugin->registry()->targets( true ), static fn( Language $l ): bool => null !== $l->url_slug );
	}

	/** @param mixed $indexes */
	public function indexes( mixed $indexes ): mixed {
		if ( ! is_array( $indexes ) || ! $this->in_default_language() ) {
			return $indexes;
		}
		$home = self::home();
		$more = array();
		foreach ( $this->languages() as $lang ) {
			foreach ( $indexes as $entry ) {
				if ( is_array( $entry ) && str_starts_with( (string) ( $entry['loc'] ?? '' ), $home . '/' ) ) {
					$more[] = array_merge( $entry, array( 'loc' => esc_url_raw( $home . '/' . $lang->url_slug . substr( (string) $entry['loc'], strlen( $home ) ) ) ) );
				}
			}
		}
		return array_merge( $indexes, $more );
	}

	/** @param mixed $entry */
	public function post_entry( mixed $entry, mixed $id = 0 ): mixed {
		$this->other_languages( $entry, static fn() => get_permalink( (int) $id ) );
		return $entry;
	}

	/** @param mixed $entry */
	public function term_entry( mixed $entry, mixed $id = 0 ): mixed {
		$this->other_languages( $entry, static fn() => get_term_link( (int) $id ) );
		return $entry;
	}

	private function other_languages( mixed $entry, callable $link ): void {
		if ( ! is_array( $entry ) || ! $this->in_default_language() || ! $this->one_file() ) {
			return;
		}
		$links = $this->plugin->get( 'links' );
		foreach ( $this->languages() as $lang ) {
			$url = $links->in_language( $lang, $link );
			if ( is_string( $url ) && Sitemaps::in_language( $url, self::home(), (string) $lang->url_slug ) ) {
				$this->more[] = array_merge( $entry, array( 'loc' => esc_url_raw( $url ) ) );
			}
		}
	}

	private function one_file(): bool {
		try {
			return 'general' === aioseo()->sitemap->type && ! aioseo()->options->sitemap->general->indexes;
		} catch ( \Throwable ) {
			return false;
		}
	}

	/** @param mixed $entries */
	public function entries( mixed $entries ): mixed {
		if ( ! is_array( $entries ) ) {
			return $entries;
		}
		$lang = $this->plugin->context()->current();
		if ( $lang && ! $lang->is_source() && null !== $lang->url_slug ) {
			$home = self::home();
			return array_values( array_filter( $entries, static fn( mixed $e ): bool => ! is_array( $e ) || Sitemaps::in_language( (string) ( $e['loc'] ?? '' ), $home, (string) $lang->url_slug ) ) );
		}
		$entries    = array_merge( $entries, $this->more );
		$this->more = array();
		return $entries;
	}

	public function sitemap_path( mixed $path ): mixed {
		try {
			if ( aioseo()->options->sitemap->general->enable ) {
				$own = (string) wp_parse_url( (string) aioseo()->sitemap->helpers->getUrl( 'general' ), PHP_URL_PATH );
				return '' !== $own ? $own : $path;
			}
		} catch ( \Throwable ) {
		}
		return $path;
	}

	public function locale( mixed $tags ): mixed {
		$lang = $this->plugin->context()->current();
		if ( is_array( $tags ) && $lang && ! $lang->is_source() ) {
			$tags['og:locale'] = esc_attr( self::og_locale( $lang->locale ) );
		}
		return $tags;
	}

	public static function og_locale( string $locale ): string {
		$parts = explode( '_', $locale );
		if ( isset( $parts[1] ) && 2 === strlen( $parts[1] ) ) {
			return strtolower( $parts[0] ) . '_' . strtoupper( $parts[1] );
		}
		$code   = strtolower( $parts[0] );
		$region = self::REGIONS[ $code ] ?? ( 2 === strlen( $code ) ? strtoupper( $code ) : '' );
		return '' !== $region ? $code . '_' . $region : $locale;
	}

	private const REGIONS = array(
		'af' => 'ZA',
		'ar' => 'AR',
		'be' => 'BY',
		'bn' => 'BD',
		'bs' => 'BA',
		'ca' => 'ES',
		'cs' => 'CZ',
		'cy' => 'GB',
		'da' => 'DK',
		'el' => 'GR',
		'en' => 'US',
		'et' => 'EE',
		'eu' => 'ES',
		'fa' => 'IR',
		'ga' => 'IE',
		'gl' => 'ES',
		'gu' => 'IN',
		'he' => 'IL',
		'hi' => 'IN',
		'hy' => 'AM',
		'ja' => 'JP',
		'ka' => 'GE',
		'kk' => 'KZ',
		'km' => 'KH',
		'kn' => 'IN',
		'ko' => 'KR',
		'lo' => 'LA',
		'ml' => 'IN',
		'mr' => 'IN',
		'ms' => 'MY',
		'my' => 'MM',
		'nb' => 'NO',
		'ne' => 'NP',
		'nn' => 'NO',
		'pa' => 'IN',
		'si' => 'LK',
		'sl' => 'SI',
		'sq' => 'AL',
		'sr' => 'RS',
		'sv' => 'SE',
		'sw' => 'KE',
		'ta' => 'IN',
		'te' => 'IN',
		'tl' => 'PH',
		'uk' => 'UA',
		'ur' => 'PK',
		'vi' => 'VN',
		'zh' => 'CN',
	);
}
