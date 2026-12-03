<?php

namespace TarkvaAit\Routing;

use TarkvaAit\Language\Language;
use TarkvaAit\Plugin;

defined( 'ABSPATH' ) || exit;

final class Alternates {

	/** @var array<int, string>|null */
	private ?array $cache = null;

	public function __construct( private readonly Plugin $plugin ) {}

	/** @return array<int, string> */
	public function for_request(): array {
		if ( null !== $this->cache ) {
			return $this->cache;
		}
		$this->cache = array();
		if ( is_404() || is_admin() ) {
			return $this->cache;
		}
		foreach ( $this->plugin->registry()->public_languages() as $lang ) {
			$url = $this->url_for( $lang );
			if ( $url ) {
				$this->cache[ $lang->id ] = $url;
			}
		}
		global $wp;
		if ( is_object( $wp ) && \TarkvaAit\Store\Exclusions::address_kept( (string) $wp->request ) ) {
			$source      = $this->plugin->registry()->source();
			$this->cache = $source ? array_intersect_key( $this->cache, array( $source->id => true ) ) : array();
		}
		$this->cache = (array) apply_filters( 'tarkva_ait_alternates', $this->cache );
		return $this->cache;
	}

	public function url_for( Language $lang ): ?string {
		/** @var LinkGenerator $links */
		$links = $this->plugin->get( 'links' );
		return $links->in_language(
			$lang,
			function () {
				$obj   = get_queried_object();
				$paged = true;
				if ( is_search() ) {
					$url   = get_search_link( get_search_query( false ) );
					$paged = false;
				} elseif ( is_singular() && $obj instanceof \WP_Post ) {
					$url   = get_permalink( $obj );
					$paged = false;
				} elseif ( ( is_category() || is_tag() || is_tax() ) && $obj instanceof \WP_Term ) {
					$url = get_term_link( $obj );
				} elseif ( is_home() && ! is_front_page() && (int) get_option( 'page_for_posts' ) ) {
					$url = get_permalink( (int) get_option( 'page_for_posts' ) );
				} elseif ( is_front_page() || is_home() ) {
					$url = home_url( '/' );
				} elseif ( is_post_type_archive() ) {
					$type = get_query_var( 'post_type' );
					$url  = get_post_type_archive_link( (string) ( is_array( $type ) ? reset( $type ) : $type ) );
				} elseif ( is_author() && $obj instanceof \WP_User ) {
					$url = get_author_posts_url( $obj->ID );
				} else {
					/** @var Router $router */
					$router = $this->plugin->get( 'router' );
					$path   = $router->source_path();
					if ( '' === $path ) {
						$uri  = (string) wp_parse_url( \TarkvaAit\Core\Request::uri(), PHP_URL_PATH );
						$path = substr( $uri, strlen( RequestLanguage::home_path() ) );
					}
					$url   = home_url( '/' . ltrim( $path, '/' ) );
					$paged = false;
				}
				if ( $paged && is_string( $url ) && is_paged() ) {
					$url = $this->plugin->get( 'links' )->filter_page_number( trailingslashit( $url ) . user_trailingslashit( 'page/' . (int) get_query_var( 'paged' ), 'paged' ) );
				}
				return is_string( $url ) ? $url : null;
			}
		);
	}

	public function reset(): void {
		$this->cache = null;
	}
}
