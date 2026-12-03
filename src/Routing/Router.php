<?php

namespace TarkvaAit\Routing;

use TarkvaAit\Core\Module;
use TarkvaAit\Language\Language;
use TarkvaAit\Plugin;
use TarkvaAit\Store\Exclusions;
use TarkvaAit\Store\FieldRegistry;
use TarkvaAit\Store\Text;

defined( 'ABSPATH' ) || exit;

final class Router implements Module {

	private Plugin $plugin;

	private ?string $original_uri = null;

	private string $source_path = '';

	private bool $historical = false;

	private bool $fallback = false;

	private bool $old_language_slug = false;

	public function register( Plugin $plugin ): void {
		$this->plugin = $plugin;
		$registry     = $plugin->registry();
		if ( ! $registry->is_configured() || is_admin() && ! wp_doing_ajax() ) {
			return;
		}
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return;
		}

		$uri = \TarkvaAit\Core\Request::uri();
		[ $lang, $matched ] = RequestLanguage::detect( $registry, $uri, \TarkvaAit\Core\Request::query( array( 'wc-ajax', 'rest_route', RequestLanguage::PARAM ) ) );

		if ( $lang && $lang->is_source() && '' !== $matched ) {
			add_action( 'template_redirect', array( $this, 'redirect_to_root' ), 0 );
			return;
		}
		$source = $registry->source();
		if ( ( ! $lang || $lang->is_source() ) && $source && $source->locale !== ( get_option( 'WPLANG' ) ?: 'en_US' ) ) {
			add_filter( 'locale', static fn( $locale ) => $source->locale, 1 );
		}
		if ( $lang && ! $lang->is_source() ) {
			$plugin->context()->set_request_language( $lang );
			$this->old_language_slug = '' !== $matched && $matched !== $lang->url_slug;
			add_filter( 'locale', static fn( $locale ) => $lang->locale, 1 );
			if ( '' !== $matched ) {
				add_filter( 'do_parse_request', array( $this, 'pre_translate' ), 1, 1 );
				add_action( 'parse_request', array( $this, 'restore_uri' ), 1 );
			}
			add_action( 'template_redirect', array( $this, 'guard' ), 0 );
			add_filter( 'rest_pre_dispatch', array( $this, 'guard_rest' ), 0, 1 );
			add_filter( 'comment_id_fields', array( $this, 'comment_return' ), 10, 1 );
			add_filter( 'redirect_canonical', array( $this, 'filter_redirect_canonical' ), 10, 2 );
			if ( self::is_builder_editor( \TarkvaAit\Core\Request::query_names() ) ) {
				add_action( 'template_redirect', array( $this, 'editor_to_source' ), -1 );
			}
		}
	}

	private const EDITOR_PARAMS = array( 'et_fb', 'et_bfb', 'bricks', 'ct_builder', 'oxygen_iframe', 'breakdance', 'breakdance_iframe', 'brizy-edit', 'brizy-edit-iframe', 'vc_editable', 'vc_action', 'fl_builder', 'elementor-preview', 'tve', 'fb-edit', 'tatsu', 'cs-render', 'uxb_iframe', 'siteorigin_panels_live_editor', 'op3editor' );

	/** @param array<int|string, mixed> $query */
	/** @param string[] $names */
	public static function is_builder_editor( array $names ): bool {
		$params = (array) apply_filters( 'tarkva_ait_builder_editor_params', self::EDITOR_PARAMS );
		return (bool) array_intersect( $params, $names );
	}

	public function editor_to_source(): void {
		$source = $this->plugin->registry()->source();
		$url    = $source ? $this->plugin->get( 'alternates' )->url_for( $source ) : null;
		$query  = (string) wp_parse_url( $this->original_uri ?? \TarkvaAit\Core\Request::uri(), PHP_URL_QUERY );
		if ( $url ) {
			wp_safe_redirect( $url . ( '' !== $query ? ( str_contains( $url, '?' ) ? '&' : '?' ) . $query : '' ), 302, 'Tarkva AI Translations' );
			exit;
		}
	}

	public function redirect_to_root(): void {
		$uri  = \TarkvaAit\Core\Request::uri();
		$home = RequestLanguage::home_path();
		$rest = substr( $uri, strlen( $home ) );
		$rest = (string) preg_replace( '#^[^/?]+/?#', '', $rest );
		wp_safe_redirect( home_url( '/' . $rest ), 301, 'tarkva-ai-translations' );
		exit;
	}

	public function source_path(): string {
		return $this->source_path;
	}

	public function pre_translate( mixed $do ): mixed {
		$lang = $this->plugin->context()->request_language();
		if ( ! $lang || null === $lang->url_slug ) {
			return $do;
		}
		$uri   = \TarkvaAit\Core\Request::uri();
		$path  = (string) wp_parse_url( $uri, PHP_URL_PATH );
		$query = (string) wp_parse_url( $uri, PHP_URL_QUERY );
		$home  = RequestLanguage::home_path();

		$after = substr( $path, strlen( $home ) );
		$after = (string) preg_replace( '#^[^/]+/?#', '', $after, 1 );

		$rest = rest_get_url_prefix();
		if ( $after === $rest || str_starts_with( $after, $rest . '/' ) ) {
			$this->source_path      = $after;
			$this->original_uri     = $uri;
			$_SERVER['REQUEST_URI'] = $home . $after . ( '' !== $query ? '?' . $query : '' );
			return $do;
		}

		$result = $this->plugin->get( 'path_translator' )->to_source( $after, $lang->id );

		$this->source_path  = $result['path'];
		$this->historical   = $result['historical'];
		$this->fallback     = ! empty( $result['fallback'] );
		$this->original_uri = $uri;

		$_SERVER['REQUEST_URI'] = $home . ltrim( $result['path'], '/' ) . ( '' !== $query ? '?' . $query : '' );
		return $do;
	}

	public function restore_uri( mixed $wp = null ): void {
		if ( null === $this->original_uri ) {
			return;
		}
		$_SERVER['REQUEST_URI'] = $this->original_uri;
		if ( $wp instanceof \WP && ! str_starts_with( $this->source_path, rest_get_url_prefix() ) ) {
			$path        = substr( (string) wp_parse_url( $this->original_uri, PHP_URL_PATH ), strlen( RequestLanguage::home_path() ) );
			$wp->request = trim( (string) preg_replace( '#^[^/]+/?#', '', rawurldecode( $path ), 1 ), '/' );
		}
	}

	public function comment_return( mixed $fields ): mixed {
		$lang = $this->plugin->context()->request_language();
		$url  = $lang && is_string( $fields ) ? $this->plugin->get( 'alternates' )->url_for( $lang ) : null;
		return $url ? $fields . '<input type="hidden" name="redirect_to" value="' . esc_url( $url ) . '">' : $fields;
	}

	public function guard_rest( mixed $result ): mixed {
		$lang = $this->plugin->context()->request_language();
		if ( null === $result && $lang && Language::STATUS_HIDDEN === $lang->status && ! current_user_can( 'edit_posts' ) ) {
			return new \WP_Error( 'rest_no_route', __( 'Not found.', 'tarkva-ai-translations' ), array( 'status' => 404 ) );
		}
		return $result;
	}

	private function keep_out_of_search( Language $lang ): void {
		$post = is_singular() ? get_queried_object() : null;
		if ( ! $post instanceof \WP_Post || ! in_array( $post->post_type, FieldRegistry::post_types(), true ) || ! isset( FieldRegistry::post_fields( $post->post_type )['post_title'] ) ) {
			return;
		}
		if ( ! Text::is_translatable( Text::normalize( $post->post_title, Text::FORMAT_PLAIN ) ) || null !== $this->plugin->get( 'preloader' )->get( \TarkvaAit\Store\TextStore::OBJ_POST, $post->ID, 'post_title', $lang->id ) ) {
			return;
		}
		if ( ! headers_sent() ) {
			header( 'X-Robots-Tag: noindex' );
		}
		add_filter( 'wp_robots', 'wp_robots_no_robots' );
	}

	public function guard(): void {
		$lang = $this->plugin->context()->request_language();
		if ( ! $lang ) {
			return;
		}
		$this->keep_out_of_search( $lang );
		if ( Language::STATUS_HIDDEN === $lang->status && ! current_user_can( 'edit_posts' ) ) {
			global $wp_query;
			$wp_query->set_404();
			status_header( 404 );
			nocache_headers();
			return;
		}
		$source = $this->plugin->registry()->source();
		if ( ! $lang->is_source() && $source && 'GET' === \TarkvaAit\Core\Request::method() && ! is_404() && ! wp_doing_ajax() && Exclusions::address_kept( $this->source_path ) ) {
			$target = $this->plugin->get( 'alternates' )->url_for( $source );
			if ( $target ) {
				wp_safe_redirect( $target, 301, 'Tarkva AI Translations' );
				exit;
			}
		}
		$method = \TarkvaAit\Core\Request::method( 'GET' );
		if ( is_paged() && 'GET' === $method && ! is_404() ) {
			$here   = $this->current_url();
			$target = (string) $this->plugin->get( 'links' )->filter_page_number( $here );
			if ( rawurldecode( $target ) !== rawurldecode( $here ) ) {
				wp_safe_redirect( $target, 301, 'Tarkva AI Translations' );
				exit;
			}
		}
		$tail     = $this->tail();
		$fallback = $this->fallback && ( is_singular() || is_category() || is_tag() || is_tax() ) && ! is_paged() && ! is_feed() && ! is_embed()
			&& 'GET' === \TarkvaAit\Core\Request::method( 'GET' ) && empty( $_GET ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only checks whether the request is a plain GET without parameters
		if ( ( $this->historical || $this->old_language_slug || $fallback ) && ! is_404() ) {
			$target = $this->plugin->get( 'alternates' )->url_for( $lang );
			if ( null === $tail ) {
				return;
			}
			if ( $target && '' !== $tail ) {
				$target = trailingslashit( $target ) . $tail;
			}
			$query = null === $this->original_uri ? '' : (string) wp_parse_url( $this->original_uri, PHP_URL_QUERY );
			if ( $target && '' !== $query ) {
				$target .= ( str_contains( $target, '?' ) ? '&' : '?' ) . $query;
			}
			if ( $target && rawurldecode( $target ) !== rawurldecode( $this->current_url() ) ) {
				wp_safe_redirect( $target, 301, 'Tarkva AI Translations' );
				exit;
			}
		}
	}

	public function tail(): ?string {
		global $wp, $wp_rewrite;
		$vars = is_object( $wp ) ? (array) $wp->query_vars : array();
		if ( ! empty( $vars['cpage'] ) ) {
			return null;
		}
		$tail = '';
		foreach ( (array) ( $wp_rewrite->endpoints ?? array() ) as $ep ) {
			$var = (string) ( $ep[2] ?? '' );
			if ( '' !== $var && isset( $vars[ $var ] ) ) {
				$tail .= $ep[1] . '/' . ( '' !== (string) $vars[ $var ] ? rawurlencode( (string) $vars[ $var ] ) . '/' : '' );
			}
		}
		if ( ! empty( $vars['page'] ) && (int) $vars['page'] > 1 ) {
			$tail .= (int) $vars['page'] . '/';
		}
		if ( is_embed() ) {
			$tail .= 'embed/';
		}
		return $tail;
	}

	public function filter_redirect_canonical( mixed $redirect, mixed $requested = '' ): mixed {
		if ( ! is_string( $redirect ) || '' === $redirect ) {
			return $redirect;
		}
		$requested = is_string( $requested ) && '' !== $requested ? $requested : $this->current_url();
		$redirect  = $this->without_double_page( $redirect );
		if ( rawurldecode( $redirect ) === rawurldecode( $requested ) ) {
			return false;
		}
		return $redirect;
	}

	private function without_double_page( string $url ): string {
		global $wp_rewrite;
		$paged = (int) get_query_var( 'paged' );
		$lang  = $this->plugin->context()->current();
		if ( $paged < 2 || ! $lang || $lang->is_source() || ! is_object( $wp_rewrite ) ) {
			return $url;
		}
		$word  = $this->plugin->get( 'links' )->page_word( $lang );
		$words = preg_quote( $word, '#' ) . '|' . preg_quote( (string) $wp_rewrite->pagination_base, '#' );
		return (string) preg_replace( '#/(?:' . $words . ')/' . $paged . '/(?:' . $words . ')/' . $paged . '(/?)(?=$|[?\#])#', '/' . $word . '/' . $paged . '$1', $url );
	}

	private function current_url(): string {
		$uri = $this->original_uri ?? \TarkvaAit\Core\Request::uri();
		$home = untrailingslashit( (string) get_option( 'home' ) );
		return $home . substr( $uri, strlen( rtrim( RequestLanguage::home_path(), '/' ) ) );
	}
}
