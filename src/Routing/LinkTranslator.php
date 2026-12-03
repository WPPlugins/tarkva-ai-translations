<?php

namespace TarkvaAit\Routing;

use TarkvaAit\Language\Language;
use TarkvaAit\Language\Registry;
use TarkvaAit\Routing\LinkGenerator;

defined( 'ABSPATH' ) || exit;

final class LinkTranslator {

	private const GROUP = 'tarkva_ait_elementor';

	private const TTL = HOUR_IN_SECONDS;

	/** @var array<string, ?string> */
	private array $memo = array();

	public function __construct(
		private readonly Registry $registry,
		private readonly LinkGenerator $links,
	) {}

	public function translate( string $url, Language $lang ): ?string {
		if ( $lang->is_source() ) {
			return null;
		}
		$key = $lang->id . '|' . $url;
		if ( array_key_exists( $key, $this->memo ) ) {
			return $this->memo[ $key ];
		}
		$cache_key = 'link2:' . (int) wp_cache_get( 'links_gen', self::GROUP ) . ':' . md5( $key );
		$cached    = wp_cache_get( $cache_key, self::GROUP );
		if ( is_array( $cached ) ) {
			return $this->memo[ $key ] = $cached[0];
		}
		try {
			$new = $this->resolve( $url, $lang );
			wp_cache_set( $cache_key, array( $new ), self::GROUP, self::TTL );
		} catch ( \Throwable $e ) {
			$new = null;
		}
		return $this->memo[ $key ] = $new;
	}

	public function flush(): void {
		$this->memo = array();
		wp_cache_set( 'links_gen', (int) wp_cache_get( 'links_gen', self::GROUP ) + 1, self::GROUP );
	}

	private function resolve( string $url, Language $lang ): ?string {
		$source = $this->registry->source();
		$home   = untrailingslashit( (string) get_option( 'home' ) );
		$url    = trim( $url );
		if ( ! $source || ! UrlRules::is_internal( $url, $home ) ) {
			return null;
		}
		$relative = '/' === $url[0] && ! str_starts_with( $url, '//' );
		$origin   = (string) preg_replace( '#^(https?://[^/]+).*$#i', '$1', $home );
		$absolute = $relative ? $origin . $url : $url;

		[ $base, $query, $fragment ] = UrlRules::split( $absolute );

		$path      = (string) wp_parse_url( $base, PHP_URL_PATH );
		$home_path = untrailingslashit( (string) wp_parse_url( $home, PHP_URL_PATH ) );
		$rest      = ltrim( substr( $path, strlen( $home_path ) ), '/' );
		$first     = strtolower( (string) strtok( $rest, '/' ) );
		if ( '' !== $first && null !== $this->registry->by_url_slug( $first ) ) {
			return null;
		}

		$new = $this->object_link( $base . $query, $rest, $source, $lang );
		if ( null === $new ) {
			$new = (string) $this->links->in_language( $lang, static fn() => home_url( '/' . $rest ) );
			if ( '' !== $query ) {
				$new .= str_contains( $new, '?' ) ? '&' . substr( $query, 1 ) : $query;
			}
		} elseif ( '' !== $query && ! str_contains( $new, '?' ) ) {
			$new .= $query;
		}
		$new .= $fragment;

		if ( $relative ) {
			$new = (string) preg_replace( '#^https?://[^/]+#i', '', $new );
		}
		return $new === $url ? null : $new;
	}

	private function object_link( string $absolute, string $path, Language $source, Language $lang ): ?string {
		$post_id = (int) $this->links->in_language( $source, static fn() => url_to_postid( $absolute ) );
		if ( $post_id > 0 ) {
			$link = $this->links->in_language( $lang, static fn() => get_permalink( $post_id ) );
			return is_string( $link ) && '' !== $link ? $link : null;
		}
		$term = $this->term_for_path( trim( $path, '/' ) );
		if ( $term ) {
			$link = $this->links->in_language( $lang, static fn() => get_term_link( $term ) );
			return is_string( $link ) ? $link : null;
		}
		return null;
	}

	private function term_for_path( string $path ): ?\WP_Term {
		global $wp_rewrite;
		if ( '' === $path || ! $wp_rewrite instanceof \WP_Rewrite || ! $wp_rewrite->using_permalinks() ) {
			return null;
		}
		$vars = array();
		foreach ( get_taxonomies( array( 'public' => true ), 'objects' ) as $tax ) {
			if ( is_string( $tax->query_var ) && '' !== $tax->query_var ) {
				$vars[ $tax->query_var ] = $tax->name;
			}
		}
		foreach ( (array) $wp_rewrite->wp_rewrite_rules() as $match => $query ) {
			if ( ! preg_match( '#^' . $match . '#u', $path, $m ) && ! preg_match( '#^' . $match . '#u', urldecode( $path ), $m ) ) {
				continue;
			}
			$query = (string) preg_replace( '#^.+\?#', '', (string) $query );
			parse_str( \WP_MatchesMapRegex::apply( $query, $m ), $qv );
			foreach ( $vars as $var => $taxonomy ) {
				if ( isset( $qv[ $var ] ) && is_string( $qv[ $var ] ) && '' !== $qv[ $var ] ) {
					$slug = basename( $qv[ $var ] );
					$term = get_term_by( 'slug', sanitize_title( $slug ), $taxonomy );
					return $term instanceof \WP_Term ? $term : null;
				}
			}
			return null;
		}
		return null;
	}
}
