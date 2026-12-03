<?php

namespace TarkvaAit\Routing;

use TarkvaAit\Core\Module;
use TarkvaAit\Language\Language;
use TarkvaAit\Plugin;
use TarkvaAit\Store\Schema;
use TarkvaAit\Store\TextStore;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- plugin-owned table; values always go through $wpdb->prepare().

final class Redirects implements Module {
	private const MAX_CHILDREN = 500;

	private Plugin $plugin;

	/** @var array<int, string> */
	private array $posts = array();

	/** @var array<int, string> */
	private array $terms = array();

	public function register( Plugin $plugin ): void {
		$this->plugin = $plugin;
		if ( ! $plugin->registry()->is_configured() ) {
			return;
		}
		add_action( 'pre_post_update', array( $this, 'post_before' ), 10, 2 );
		add_action( 'post_updated', array( $this, 'post_after' ), 20, 1 );
		add_action( 'save_post', array( $this, 'post_saved' ), 30, 1 );
		add_action( 'edit_terms', array( $this, 'term_before' ), 10, 2 );
		add_action( 'edited_term', array( $this, 'term_after' ), 20, 1 );
		add_action( 'created_term', array( $this, 'term_saved' ), 20, 1 );
		add_action( 'template_redirect', array( $this, 'redirect' ), 1 );
	}

	/**
	 * @param mixed $post_id
	 * @param mixed $data
	 */
	public function post_before( mixed $post_id, mixed $data = array() ): void {
		$post = get_post( (int) $post_id );
		$data = (array) $data;
		if ( ! $post || 'publish' !== $post->post_status || ! is_post_type_viewable( $post->post_type ) ) {
			return;
		}
		if ( $post->post_name === ( $data['post_name'] ?? $post->post_name ) && (int) $post->post_parent === (int) ( $data['post_parent'] ?? $post->post_parent ) ) {
			return;
		}
		$this->posts[ $post->ID ] = $this->post_path( $post->ID );
		if ( is_post_type_hierarchical( $post->post_type ) ) {
			$children = get_pages( array( 'child_of' => $post->ID, 'post_type' => $post->post_type ) );
			foreach ( array_slice( is_array( $children ) ? $children : array(), 0, self::MAX_CHILDREN ) as $child ) {
				$this->posts[ (int) $child->ID ] = $this->post_path( (int) $child->ID );
			}
		}
	}

	public function post_after(): void {
		foreach ( $this->posts as $id => $old ) {
			if ( 'publish' === get_post_status( $id ) ) {
				$this->store( $old, $this->post_path( $id ), TextStore::OBJ_POST, $id );
			}
		}
		$this->posts = array();
	}

	public function post_saved( mixed $post_id ): void {
		if ( 'publish' === get_post_status( (int) $post_id ) && ! wp_is_post_revision( (int) $post_id ) ) {
			$this->forget( $this->post_path( (int) $post_id ) );
		}
	}

	/**
	 * @param mixed $term_id
	 * @param mixed $taxonomy
	 */
	public function term_before( mixed $term_id, mixed $taxonomy = '' ): void {
		if ( is_taxonomy_viewable( (string) $taxonomy ) ) {
			$this->terms[ (int) $term_id ] = $this->term_path( (int) $term_id );
		}
	}

	public function term_after( mixed $term_id ): void {
		if ( isset( $this->terms[ (int) $term_id ] ) ) {
			$this->store( $this->terms[ (int) $term_id ], $this->term_path( (int) $term_id ), TextStore::OBJ_TERM, (int) $term_id );
			unset( $this->terms[ (int) $term_id ] );
		}
		$this->term_saved( $term_id );
	}

	public function term_saved( mixed $term_id ): void {
		$this->forget( $this->term_path( (int) $term_id ) );
	}

	private function store( string $old, string $new, int $type, int $id ): void {
		global $wpdb;
		if ( '' !== $old && '' !== $new && $old !== $new && strlen( $old ) <= 500 ) {
			$wpdb->replace(
				Schema::table( 'redirects' ),
				array( 'path_hash' => md5( $old, true ), 'path' => $old, 'object_type' => $type, 'object_id' => $id, 'created' => gmdate( 'Y-m-d' ) )
			);
		}
	}

	private function forget( string $path ): void {
		global $wpdb;
		if ( '' !== $path ) {
			$wpdb->delete( Schema::table( 'redirects' ), array( 'path_hash' => md5( strtolower( $path ), true ) ) );
		}
	}

	private function post_path( int $id ): string {
		return $this->path( fn(): string => (string) get_permalink( $id ) );
	}

	private function term_path( int $id ): string {
		return $this->path(
			static function () use ( $id ): string {
				$link = get_term_link( $id );
				return is_string( $link ) ? $link : '';
			}
		);
	}

	private function path( callable $link ): string {
		$source = $this->plugin->registry()->source();
		$url    = $source ? (string) $this->plugin->get( 'links' )->in_language( $source, $link ) : '';
		$home   = untrailingslashit( (string) get_option( 'home' ) );
		return str_starts_with( $url, $home ) && ! str_contains( $url, '?' ) ? trim( substr( $url, strlen( $home ) ), '/' ) : '';
	}

	public function redirect(): void {
		if ( ! is_404() || ! in_array( \TarkvaAit\Core\Request::method(), array( 'GET', 'HEAD' ), true ) ) {
			return;
		}
		global $wpdb;
		$uri  = \TarkvaAit\Core\Request::uri();
		$home = untrailingslashit( (string) get_option( 'home' ) );
		$base = untrailingslashit( (string) wp_parse_url( $home, PHP_URL_PATH ) );
		[ $source_url, $lang ] = $this->plugin->get( 'url_resolver' )->to_source( $home . substr( $uri, strlen( $base ) ) );
		$path = trim( substr( (string) wp_parse_url( (string) $source_url, PHP_URL_PATH ), strlen( $base ) ), '/' );
		$row  = '' === $path ? null : $wpdb->get_row( $wpdb->prepare( 'SELECT object_type, object_id FROM %i WHERE path_hash = %s', Schema::table( 'redirects' ), md5( strtolower( $path ), true ) ) );
		$lang = $lang instanceof Language ? $lang : $this->plugin->registry()->source();
		if ( ! $row || ! $lang ) {
			return;
		}
		$id     = (int) $row->object_id;
		$target = TextStore::OBJ_POST === (int) $row->object_type
			? ( 'publish' === get_post_status( $id ) ? $this->plugin->get( 'links' )->in_language( $lang, static fn() => get_permalink( $id ) ) : '' )
			: $this->plugin->get( 'links' )->in_language( $lang, static fn() => get_term_link( $id ) );
		if ( ! is_string( $target ) || '' === $target ) {
			return;
		}
		$query = (string) wp_parse_url( $uri, PHP_URL_QUERY );
		wp_safe_redirect( '' !== $query ? $target . '?' . $query : $target, 301, 'Tarkva AI Translations' );
		exit;
	}
}
