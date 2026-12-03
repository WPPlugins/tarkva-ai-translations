<?php

namespace TarkvaAit\Tools;

use TarkvaAit\Language\Language;
use TarkvaAit\Plugin;
use TarkvaAit\Routing\LinkGenerator;
use TarkvaAit\Routing\RequestLanguage;
use TarkvaAit\Routing\UrlResolver;
use TarkvaAit\Slug\Slug;

defined( 'ABSPATH' ) || exit;

final class ObjectResolver {

	public function __construct( private readonly Plugin $plugin ) {}

	/** @return array{on_site: bool, lang: ?Language, source_url: string, object: string, expected: string} */
	public function resolve( string $url ): array {
		$registry = $this->plugin->registry();
		$home     = (string) get_option( 'home' );
		$on_site  = self::same_site( $url, $home );
		$none     = array( 'on_site' => $on_site, 'lang' => null, 'source_url' => '', 'object' => '', 'expected' => '' );
		$source   = $registry->source();
		if ( ! $on_site || ! $source ) {
			return $none;
		}
		/** @var UrlResolver $resolver */
		$resolver            = $this->plugin->get( 'url_resolver' );
		[ $source_url, $in ] = $resolver->to_source( set_url_scheme( $url, (string) wp_parse_url( $home, PHP_URL_SCHEME ) ) );
		$lang                = $in ?? $source;
		/** @var LinkGenerator $links */
		$links = $this->plugin->get( 'links' );

		$found = $links->in_language( $source, fn() => $this->find( $source_url ) );
		if ( null === $found ) {
			return array_merge( $none, array( 'lang' => $lang, 'source_url' => $source_url ) );
		}
		[ $kind, $id, $label, $paged ] = $found;
		$expected                      = (string) $links->in_language(
			$lang,
			static function () use ( $kind, $id, $label, $paged ) {
				$u = match ( $kind ) {
					'post'    => get_permalink( $id ),
					'term'    => get_term_link( $id ),
					'archive' => get_post_type_archive_link( substr( $label, 8 ) ),
					'author'  => get_author_posts_url( $id ),
					default   => home_url( '/' ),
				};
				if ( ! is_string( $u ) ) {
					return '';
				}
				return $paged > 1 ? trailingslashit( $u ) . user_trailingslashit( 'page/' . $paged, 'paged' ) : $u;
			}
		);
		return array(
			'on_site'    => true,
			'lang'       => $lang,
			'source_url' => $source_url,
			'object'     => $label,
			'expected'   => $expected,
		);
	}

	public static function same_path( string $a, string $b ): bool {
		$seg = static fn( string $u ): array => array_map( static fn( Slug $s ): string => $s->value, Slug::path_segments( (string) wp_parse_url( $u, PHP_URL_PATH ) ) );
		return $seg( $a ) === $seg( $b );
	}

	public static function same_site( string $url, string $home ): bool {
		$u = wp_parse_url( $url );
		$h = wp_parse_url( $home );
		if ( ! is_array( $u ) || ! is_array( $h ) ) {
			return false;
		}
		if ( strtolower( (string) ( $u['host'] ?? '' ) ) !== strtolower( (string) ( $h['host'] ?? '' ) ) || ( $u['port'] ?? null ) !== ( $h['port'] ?? null ) ) {
			return false;
		}
		$base = rtrim( (string) ( $h['path'] ?? '' ), '/' ) . '/';
		return str_starts_with( rtrim( (string) ( $u['path'] ?? '/' ), '/' ) . '/', $base );
	}

	/** @return array{0: string, 1: int, 2: string, 3: int}|null */
	private function find( string $source_url ): ?array {
		$vars  = $this->query_vars( $source_url );
		$paged = (int) ( $vars['paged'] ?? 0 );
		$id    = url_to_postid( $source_url );
		if ( $id > 0 ) {
			return array( 'post', $id, sprintf( 'post:%d %s', $id, (string) get_post_type( $id ) ), $paged );
		}
		if ( null === $vars ) {
			return null;
		}
		if ( isset( $vars['__home'] ) ) {
			return array( 'home', 0, 'home', $paged );
		}
		foreach ( get_taxonomies( array( 'public' => true ), 'objects' ) as $tax ) {
			$qv = is_string( $tax->query_var ) && '' !== $tax->query_var ? $tax->query_var : ( 'category' === $tax->name ? 'category_name' : '' );
			if ( '' === $qv || empty( $vars[ $qv ] ) || ! is_string( $vars[ $qv ] ) ) {
				continue;
			}
			$parts = explode( '/', trim( $vars[ $qv ], '/' ) );
			$slug  = (string) end( $parts );
			$term  = get_term_by( 'slug', $slug, $tax->name );
			if ( ! $term ) {
				$term = get_term_by( 'slug', Slug::from_input( $slug )->to_wp_storage(), $tax->name );
			}
			if ( $term instanceof \WP_Term ) {
				return array( 'term', (int) $term->term_id, sprintf( 'term:%d %s', $term->term_id, $term->taxonomy ), $paged );
			}
			return null;
		}
		if ( ! empty( $vars['author_name'] ) && is_string( $vars['author_name'] ) ) {
			$user = get_user_by( 'slug', $vars['author_name'] );
			return $user ? array( 'author', (int) $user->ID, 'author:' . (int) $user->ID, $paged ) : null;
		}
		if ( ! empty( $vars['post_type'] ) && is_string( $vars['post_type'] ) && count( array_diff( array_keys( $vars ), array( 'post_type', 'paged' ) ) ) === 0 && get_post_type_archive_link( $vars['post_type'] ) ) {
			return array( 'archive', 0, 'archive:' . $vars['post_type'], $paged );
		}
		return null;
	}

	/** @return array<string, mixed>|null */
	private function query_vars( string $url ): ?array {
		global $wp_rewrite;
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		$base = rtrim( RequestLanguage::home_path(), '/' );
		if ( '' !== $base && str_starts_with( $path, $base ) ) {
			$path = substr( $path, strlen( $base ) );
		}
		$path = trim( $path, '/' );
		if ( '' === $path ) {
			return array( '__home' => 1 );
		}
		if ( preg_match( '~^page/(\d+)$~', $path, $m ) ) {
			return array( '__home' => 1, 'paged' => (int) $m[1] );
		}
		$rules = $wp_rewrite instanceof \WP_Rewrite ? $wp_rewrite->wp_rewrite_rules() : array();
		if ( ! is_array( $rules ) ) {
			return null;
		}
		foreach ( $rules as $match => $query ) {
			if ( preg_match( "#^$match#", $path, $m ) || preg_match( "#^$match#", urldecode( $path ), $m ) ) {
				$query = (string) preg_replace( '!^.+\?!', '', (string) $query );
				parse_str( \WP_MatchesMapRegex::apply( $query, $m ), $vars );
				return $vars;
			}
		}
		return null;
	}
}
