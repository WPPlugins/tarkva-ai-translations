<?php

namespace TarkvaAit\Routing;

use TarkvaAit\Language\Context;
use TarkvaAit\Language\Language;
use TarkvaAit\Slug\Slug;
use TarkvaAit\Slug\SlugStore;

defined( 'ABSPATH' ) || exit;

final class LinkGenerator {
	private const CORE_FILES = array( 'wp-login.php', 'xmlrpc.php', 'wp-cron.php', 'wp-signup.php', 'wp-activate.php', 'wp-trackback.php' );

	private static ?string $exclude = null;

	private static function excluded( string $path ): bool {
		if ( null === self::$exclude ) {
			$home  = trailingslashit( (string) wp_parse_url( (string) get_option( 'home' ), PHP_URL_PATH ) );
			$parts = array_map( static fn( string $f ): string => preg_quote( $f, '#' ), self::CORE_FILES );
			foreach ( array( admin_url(), includes_url(), content_url(), plugins_url(), \TarkvaAit\Core\Locations::mu_plugins_url() ) as $url ) {
				$dir = trailingslashit( (string) wp_parse_url( (string) $url, PHP_URL_PATH ) );
				if ( $dir !== $home && str_starts_with( $dir, $home ) ) {
					$parts[] = preg_quote( trim( substr( $dir, strlen( $home ) ), '/' ), '#' );
				}
			}
			self::$exclude = '#^/?(' . implode( '|', array_unique( $parts ) ) . ')(/|$|\?)#';
		}
		return 1 === preg_match( self::$exclude, $path );
	}

	private ?Language $override = null;

	public function __construct(
		private readonly Context $context,
		private readonly SlugStore $slugs,
	) {}

	public function register(): void {
		add_filter( 'home_url', array( $this, 'filter_home_url' ), 10, 4 );
		add_filter( 'mod_rewrite_rules', array( $this, 'server_rules' ), 1, 1 );
		add_filter( 'post_link', array( $this, 'filter_post_link' ), 20, 2 );
		add_filter( 'post_type_link', array( $this, 'filter_post_link' ), 20, 2 );
		add_filter( 'page_link', array( $this, 'filter_page_link' ), 20, 2 );
		add_filter( 'attachment_link', array( $this, 'filter_page_link' ), 20, 2 );
		add_filter( 'term_link', array( $this, 'filter_term_link' ), 20, 3 );
		add_filter( 'post_type_archive_link', array( $this, 'filter_archive_link' ), 20, 1 );
		add_filter( 'get_pagenum_link', array( $this, 'filter_page_number' ), 20, 2 );
		foreach ( array( 'paginate_links', 'aioseo_canonical_url', 'wpseo_canonical', 'wpseo_opengraph_url', 'rank_math/frontend/canonical' ) as $hook ) {
			add_filter( $hook, array( $this, 'filter_page_number' ), 20, 1 );
		}
		add_filter( 'admin_url', array( $this, 'filter_admin_url' ), 10, 2 );
		add_filter( 'the_posts', array( $this, 'prime_posts' ), 20, 1 );
		add_filter( 'get_terms', array( $this, 'prime_terms' ), 20, 1 );
	}

	public function language(): ?Language {
		return $this->override ?? $this->context->current();
	}

	/**
	 * @template T
	 * @param callable():T $fn
	 * @return T
	 */
	public function in_language( Language $lang, callable $fn ): mixed {
		$prev           = $this->override;
		$this->override = $lang;
		try {
			return $fn();
		} finally {
			$this->override = $prev;
		}
	}

	/** @param mixed ...$rest */
	public function filter_home_url( mixed $url, mixed $path = '', mixed ...$rest ): mixed {
		$lang = $this->language();
		if ( ! is_string( $url ) || ! $lang || $lang->is_source() || null === $lang->url_slug ) {
			return $url;
		}
		$path = is_string( $path ) ? $path : '';
		if ( self::excluded( $path ) ) {
			return $url;
		}
		$page = substr( $path, 0, strcspn( $path, '?#' ) );
		if ( '' !== trim( $page, '/' ) && \TarkvaAit\Store\Exclusions::address_kept( $page ) ) {
			return $url;
		}
		$base = $this->home_base( $url );
		if ( null === $base ) {
			return $url;
		}
		$rest_of = substr( $url, strlen( $base ) );
		$prefix  = '/' . $lang->url_slug;
		if ( $rest_of === $prefix || str_starts_with( $rest_of, $prefix . '/' ) ) {
			return $url;
		}
		return esc_url_raw( $base . $prefix . ( '' === $rest_of ? '' : ( str_starts_with( $rest_of, '/' ) ? $rest_of : '/' . $rest_of ) ) );
	}

	public function server_rules( mixed $rules ): mixed {
		if ( ! is_string( $rules ) ) {
			return $rules;
		}
		$shown = trailingslashit( (string) wp_parse_url( home_url(), PHP_URL_PATH ) );
		$real  = trailingslashit( (string) wp_parse_url( (string) get_option( 'home' ), PHP_URL_PATH ) );
		if ( $shown === $real ) {
			return $rules;
		}
		return str_replace( array( 'RewriteBase ' . $shown . "\n", ' ' . $shown . 'index.php ' ), array( 'RewriteBase ' . $real . "\n", ' ' . $real . 'index.php ' ), $rules );
	}

	public function page_word( Language $lang ): string {
		global $wp_rewrite;
		$base = (string) ( $wp_rewrite->pagination_base ?? 'page' );
		$word = $this->slugs->bases( $lang->id )[ $base ] ?? null;
		return null === $word ? $base : Slug::from_canonical( $word )->to_url_segment();
	}

	public function filter_page_number( mixed $url, mixed $number = null ): mixed {
		global $wp_rewrite;
		$lang = $this->language();
		if ( ! is_string( $url ) || ! $lang || $lang->is_source() || ! is_object( $wp_rewrite ) || ! $wp_rewrite->using_permalinks() ) {
			return $url;
		}
		$word  = $this->page_word( $lang );
		$known = array( Slug::from_input( (string) $wp_rewrite->pagination_base )->value, Slug::from_input( $word )->value );
		$found = 0;
		$parts = explode( '?', $url, 2 );
		$path  = (string) preg_replace_callback(
			'#/([^/]+)/(\d+)(?=/|$)#',
			static function ( array $m ) use ( $known, &$found ): string {
				if ( ! in_array( Slug::from_input( $m[1] )->value, $known, true ) ) {
					return $m[0];
				}
				$found = (int) $m[2];
				return '';
			},
			$parts[0]
		);
		$page  = null === $number ? $found : (int) $number;
		if ( $page > 1 ) {
			$path = trailingslashit( $path ) . user_trailingslashit( $word . '/' . $page, 'paged' );
		}
		return esc_url_raw( $path . ( isset( $parts[1] ) ? '?' . $parts[1] : '' ) );
	}

	/** @param mixed ...$rest */
	public function filter_admin_url( mixed $url, mixed $path = '', mixed ...$rest ): mixed {
		$lang = $this->language();
		if ( ! is_string( $url ) || ! $lang || $lang->is_source() || ( is_admin() && ! wp_doing_ajax() ) || ! str_starts_with( ltrim( (string) $path, '/' ), 'admin-ajax.php' ) ) {
			return $url;
		}
		return esc_url_raw( add_query_arg( RequestLanguage::PARAM, $lang->url_slug, $url ) );
	}

	/** @param mixed ...$rest */
	public function filter_post_link( mixed $url, mixed $post = null, mixed ...$rest ): mixed {
		$post = get_post( $post );
		$lang = $this->language();
		if ( ! is_string( $url ) || ! $post || ! $lang || $lang->is_source() ) {
			return $url;
		}
		return $this->translate_segments( $url, $this->post_map( $post, $lang ), $lang );
	}

	/** @param mixed ...$rest */
	public function filter_page_link( mixed $url, mixed $post_id = 0, mixed ...$rest ): mixed {
		return $this->filter_post_link( $url, $post_id );
	}

	/** @param mixed ...$rest */
	public function filter_term_link( mixed $url, mixed $term = null, mixed ...$rest ): mixed {
		$lang = $this->language();
		if ( ! is_string( $url ) || ! $term instanceof \WP_Term || ! $lang || $lang->is_source() ) {
			return $url;
		}
		$map = $this->bases_map( $lang );
		$this->add_term_chain( $map, $term, $lang );
		return $this->translate_segments( $url, $map, $lang );
	}

	public function filter_archive_link( mixed $url ): mixed {
		$lang = $this->language();
		return is_string( $url ) && $lang && ! $lang->is_source() ? $this->translate_segments( $url, $this->bases_map( $lang ), $lang ) : $url;
	}

	/** @param mixed $posts */
	public function prime_posts( mixed $posts ): mixed {
		$lang = $this->language();
		if ( is_array( $posts ) && $lang && ! $lang->is_source() ) {
			$this->slugs->prime( SlugStore::TYPE_POST, wp_list_pluck( array_filter( $posts, static fn( $p ) => $p instanceof \WP_Post ), 'ID' ), $lang->id );
		}
		return $posts;
	}

	/** @param mixed $terms */
	public function prime_terms( mixed $terms ): mixed {
		$lang = $this->language();
		if ( is_array( $terms ) && $lang && ! $lang->is_source() ) {
			$ids = array();
			foreach ( $terms as $t ) {
				if ( $t instanceof \WP_Term ) {
					$ids[] = $t->term_id;
				}
			}
			$this->slugs->prime( SlugStore::TYPE_TERM, $ids, $lang->id );
		}
		return $terms;
	}

	/** @return array<string,string> */
	private function post_map( \WP_Post $post, Language $lang ): array {
		$map = $this->bases_map( $lang );
		$ids = array_merge( array( $post->ID ), get_post_ancestors( $post ) );
		$this->slugs->prime( SlugStore::TYPE_POST, $ids, $lang->id );
		foreach ( $ids as $id ) {
			$t = $this->slugs->get( SlugStore::TYPE_POST, (int) $id, $lang->id );
			$s = get_post_field( 'post_name', (int) $id, 'raw' );
			if ( $t && is_string( $s ) && '' !== $s ) {
				$map[ $s ] = $t->to_url_segment();
			}
		}
		foreach ( get_object_taxonomies( $post->post_type ) as $tax ) {
			$struct = (string) get_option( 'permalink_structure' );
			$ptype  = get_post_type_object( $post->post_type );
			$base   = is_object( $ptype ) && is_array( $ptype->rewrite ) ? (string) ( $ptype->rewrite['slug'] ?? '' ) : '';
			if ( ! str_contains( $base . $struct, '%' . $tax . '%' ) ) {
				continue;
			}
			$terms = get_the_terms( $post, $tax );
			if ( is_array( $terms ) ) {
				foreach ( $terms as $term ) {
					$this->add_term_chain( $map, $term, $lang );
				}
			}
		}
		return $map;
	}

	private function add_term_chain( array &$map, \WP_Term $term, Language $lang ): void {
		$ids = array_merge( array( $term->term_id ), get_ancestors( $term->term_id, $term->taxonomy, 'taxonomy' ) );
		$this->slugs->prime( SlugStore::TYPE_TERM, $ids, $lang->id );
		foreach ( $ids as $id ) {
			$t   = $this->slugs->get( SlugStore::TYPE_TERM, (int) $id, $lang->id );
			$src = (int) $id === $term->term_id ? $term : get_term( (int) $id );
			if ( $t && $src instanceof \WP_Term ) {
				$map[ $src->slug ] = $t->to_url_segment();
			}
		}
	}

	/** @return array<string,string> */
	private function bases_map( Language $lang ): array {
		$map = array();
		foreach ( $this->slugs->bases( $lang->id ) as $source => $translated ) {
			$map[ Slug::from_canonical( $source )->to_url_segment() ] = Slug::from_canonical( $translated )->to_url_segment();
		}
		return $map;
	}

	private function translate_segments( string $url, array $map, Language $lang ): string {
		if ( ! $map ) {
			return $url;
		}
		$base = $this->home_base( $url );
		if ( null === $base ) {
			return $url;
		}
		$rest  = substr( $url, strlen( $base ) );
		$query = '';
		if ( false !== ( $q = strpos( $rest, '?' ) ) ) {
			$query = substr( $rest, $q );
			$rest  = substr( $rest, 0, $q );
		}
		$parts = explode( '/', $rest );
		$skip  = $lang->url_slug;
		if ( null !== $skip && ! str_starts_with( $rest . '/', '/' . $skip . '/' ) && \TarkvaAit\Store\Exclusions::address_kept( $rest ) ) {
			return $url;
		}
		foreach ( $parts as $i => $p ) {
			if ( '' === $p || ( null !== $skip && $p === $skip && 1 === $i ) ) {
				continue;
			}
			$key = Slug::from_input( $p )->to_url_segment();
			if ( isset( $map[ $key ] ) ) {
				$parts[ $i ] = $map[ $key ];
			}
		}
		return esc_url_raw( $base . implode( '/', $parts ) . $query );
	}

	private function home_base( string $url ): ?string {
		$scheme = wp_parse_url( $url, PHP_URL_SCHEME );
		$home   = untrailingslashit( set_url_scheme( (string) get_option( 'home' ), is_string( $scheme ) ? $scheme : null ) );
		return str_starts_with( $url, $home ) ? $home : null;
	}
}
