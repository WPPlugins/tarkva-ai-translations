<?php

namespace TarkvaAit\Data;

use TarkvaAit\Language\Context;
use TarkvaAit\Language\Language;
use TarkvaAit\Store\Kses;
use TarkvaAit\Store\TextStore;

defined( 'ABSPATH' ) || exit;

final class ReadFilters {

	/** @var array<string,true>|null */
	private ?array $meta_keys = null;

	/** @var array<string,true>|null */
	private ?array $term_meta_keys = null;

	public function __construct(
		private readonly Context $context,
		private readonly Preloader $preloader,
	) {}

	public function register(): void {
		add_filter( 'the_posts', array( $this, 'prime_posts' ), 5, 1 );
		add_action( 'wp', array( $this, 'prime_common' ), 1 );
		add_filter( 'update_post_metadata_cache', array( $this, 'prime_post_ids' ), 5, 2 );
		add_filter( 'get_terms', array( $this, 'filter_terms' ), 10, 1 );
		add_filter( 'get_object_terms', array( $this, 'filter_terms' ), 10, 1 );

		add_filter( 'the_title', array( $this, 'filter_title' ), 1, 2 );
		add_filter( 'single_post_title', array( $this, 'filter_single_post_title' ), 1, 2 );
		add_filter( 'the_content', array( $this, 'filter_content' ), 1, 1 );
		add_filter( 'get_the_excerpt', array( $this, 'filter_excerpt' ), 1, 2 );
		add_filter( 'content_pagination', array( $this, 'filter_pages' ), 1, 2 );
		add_filter( 'woocommerce_short_description', array( $this, 'filter_short_description' ), 1, 1 );
		add_filter( 'get_post_metadata', array( $this, 'filter_post_meta' ), 10, 4 );
		add_filter( 'wp_setup_nav_menu_item', array( $this, 'filter_nav_item' ), 10, 1 );

		add_filter( 'get_term', array( $this, 'filter_term' ), 10, 1 );
		add_filter( 'get_term_metadata', array( $this, 'filter_term_meta' ), 10, 4 );

		foreach ( array( 'product', 'product_variation' ) as $p ) {
			add_filter( "woocommerce_{$p}_get_name", array( $this, 'filter_wc_name' ), 10, 2 );
			add_filter( "woocommerce_{$p}_get_description", array( $this, 'filter_wc_description' ), 10, 2 );
			add_filter( "woocommerce_{$p}_get_short_description", array( $this, 'filter_wc_short_description' ), 10, 2 );
		}
	}

	private function lang(): ?Language {
		$lang = $this->context->current();
		return ( $lang && ! $lang->is_source() ) ? $lang : null;
	}

	public function prime_posts( mixed $posts ): mixed {
		$lang = $this->lang();
		if ( $lang && is_array( $posts ) ) {
			$ids = array();
			foreach ( $posts as $p ) {
				if ( $p instanceof \WP_Post ) {
					$ids[] = $p->ID;
				}
			}
			$this->preloader->prime( TextStore::OBJ_POST, $ids, $lang->id );
		}
		return $posts;
	}

	public function prime_common(): void {
		$lang = $this->lang();
		if ( ! $lang ) {
			return;
		}
		$ids = array( (int) get_option( 'page_on_front' ), (int) get_option( 'page_for_posts' ), (int) get_option( 'wp_page_for_privacy_policy' ) );
		if ( function_exists( 'wc_get_page_id' ) ) {
			foreach ( array( 'shop', 'cart', 'checkout', 'myaccount', 'terms' ) as $page ) {
				$ids[] = (int) wc_get_page_id( $page );
			}
		}
		$ids = array_filter( $ids, static fn( $id ) => $id > 0 );
		$this->preloader->prime( TextStore::OBJ_POST, $ids, $lang->id );
		\TarkvaAit\Plugin::instance()->get( 'slugs' )->prime( \TarkvaAit\Slug\SlugStore::TYPE_POST, $ids, $lang->id );
	}

	/** @param mixed $ids */
	public function prime_post_ids( mixed $check, mixed $ids = array() ): mixed {
		$lang = $this->lang();
		if ( $lang && is_array( $ids ) ) {
			$ids = array_map( 'intval', $ids );
			$this->preloader->prime( TextStore::OBJ_POST, $ids, $lang->id );
			\TarkvaAit\Plugin::instance()->get( 'slugs' )->prime( \TarkvaAit\Slug\SlugStore::TYPE_POST, $ids, $lang->id );
		}
		return $check;
	}

	public function filter_terms( mixed $terms ): mixed {
		$lang = $this->lang();
		if ( ! $lang || ! is_array( $terms ) ) {
			return $terms;
		}
		$ids = array();
		foreach ( $terms as $t ) {
			if ( $t instanceof \WP_Term ) {
				$ids[] = $t->term_id;
			}
		}
		if ( ! $ids ) {
			return $terms;
		}
		$this->preloader->prime( TextStore::OBJ_TERM, $ids, $lang->id );
		foreach ( $terms as $k => $t ) {
			if ( $t instanceof \WP_Term ) {
				$terms[ $k ] = $this->translate_term( $t, $lang );
			}
		}
		return $terms;
	}

	public function filter_term( mixed $term ): mixed {
		$lang = $this->lang();
		return ( $lang && $term instanceof \WP_Term ) ? $this->translate_term( $term, $lang ) : $term;
	}

	private function translate_term( \WP_Term $term, Language $lang ): \WP_Term {
		$name = $this->preloader->get( TextStore::OBJ_TERM, $term->term_id, 'name', $lang->id );
		$desc = $this->preloader->get( TextStore::OBJ_TERM, $term->term_id, 'description', $lang->id );
		if ( null === $name && null === $desc ) {
			return $term;
		}
		$copy = clone $term;
		if ( null !== $name ) {
			$copy->name = Kses::text( $name, (string) $term->name );
		}
		if ( null !== $desc ) {
			$copy->description = Kses::html( $desc, (string) $term->description );
		}
		return $copy;
	}

	/** @param mixed ...$rest */
	public function filter_title( mixed $title, mixed $post_id = 0, mixed ...$rest ): mixed {
		$lang = $this->lang();
		if ( ! $lang || ! is_string( $title ) || ! $post_id ) {
			return $title;
		}
		$translated = $this->preloader->get( TextStore::OBJ_POST, (int) $post_id, 'post_title', $lang->id );
		return null === $translated ? $title : Kses::text( $translated, $title );
	}

	/** @param mixed ...$rest */
	public function filter_single_post_title( mixed $title, mixed $post = null, mixed ...$rest ): mixed {
		return $post instanceof \WP_Post ? $this->filter_title( $title, $post->ID ) : $title;
	}

	public function filter_content( mixed $content ): mixed {
		$lang = $this->lang();
		$post = get_post();
		if ( ! $lang || ! is_string( $content ) || ! $post ) {
			return $content;
		}
		if ( trim( $content ) !== trim( (string) $post->post_content ) ) {
			return $content;
		}
		$translated = $this->preloader->get( TextStore::OBJ_POST, $post->ID, 'post_content', $lang->id );
		$out        = null === $translated ? $content : $translated;
		if ( str_contains( $out, 'href' ) ) {
			$links = \TarkvaAit\Plugin::instance()->get( 'link_translator' );
			$out   = \TarkvaAit\Routing\UrlRules::rewrite_hrefs( $out, static fn( string $url ): ?string => $links->translate( $url, $lang ) );
		}
		return $out === $content ? $content : Kses::html( $out, $content );
	}

	/** @param mixed ...$rest */
	public function filter_excerpt( mixed $excerpt, mixed $post = null, mixed ...$rest ): mixed {
		$lang = $this->lang();
		$post = get_post( $post );
		if ( ! $lang || ! is_string( $excerpt ) || ! $post || '' === $post->post_excerpt || trim( $excerpt ) !== trim( $post->post_excerpt ) ) {
			return $excerpt;
		}
		$translated = $this->preloader->get( TextStore::OBJ_POST, $post->ID, 'post_excerpt', $lang->id );
		return null === $translated ? $excerpt : Kses::html( $translated, $excerpt );
	}

	public function filter_short_description( mixed $text ): mixed {
		return $this->filter_excerpt( $text, get_post() );
	}

	/**
	 * @param mixed $pages
	 * @param mixed $post
	 */
	public function filter_pages( mixed $pages, mixed $post = null ): mixed {
		$lang = $this->lang();
		if ( ! $lang || ! is_array( $pages ) || ! $post instanceof \WP_Post ) {
			return $pages;
		}
		$text = $this->preloader->get( TextStore::OBJ_POST, $post->ID, 'post_content', $lang->id );
		if ( ! is_string( $text ) || '' === $text ) {
			return $pages;
		}
		if ( str_contains( $text, 'href' ) ) {
			$links = \TarkvaAit\Plugin::instance()->get( 'link_translator' );
			$text  = \TarkvaAit\Routing\UrlRules::rewrite_hrefs( $text, static fn( string $url ): ?string => $links->translate( $url, $lang ) );
		}
		$text = Kses::html( $text, (string) $post->post_content );
		return explode( '<!--nextpage-->', str_replace( array( "\n<!--nextpage-->\n", "\n<!--nextpage-->", "<!--nextpage-->\n" ), '<!--nextpage-->', $text ) );
	}

	/** @param mixed ...$rest */
	public function filter_post_meta( mixed $value, mixed $object_id = 0, mixed $key = '', mixed $single = false, mixed ...$rest ): mixed {
		if ( null !== $value || ! is_string( $key ) || '' === $key || ! $this->lang() ) {
			return $value;
		}
		$this->meta_keys ??= $this->load_meta_keys( TextStore::OBJ_POST );
		if ( ! isset( $this->meta_keys[ $key ] ) ) {
			return $value;
		}
		$lang = $this->lang();
		if ( ! $lang ) {
			return $value;
		}
		$text = $this->preloader->get( TextStore::OBJ_POST, (int) $object_id, 'meta:' . $key, $lang->id );
		return null === $text ? $value : array( Kses::html( $text, self::raw_meta( 'post', (int) $object_id, $key ) ) );
	}

	/** @param mixed ...$rest */
	public function filter_term_meta( mixed $value, mixed $object_id = 0, mixed $key = '', mixed $single = false, mixed ...$rest ): mixed {
		if ( null !== $value || ! is_string( $key ) || '' === $key ) {
			return $value;
		}
		$this->term_meta_keys ??= $this->load_meta_keys( TextStore::OBJ_TERM );
		$lang                   = isset( $this->term_meta_keys[ $key ] ) ? $this->lang() : null;
		if ( ! $lang ) {
			return $value;
		}
		$text = $this->preloader->get( TextStore::OBJ_TERM, (int) $object_id, 'meta:' . $key, $lang->id );
		return null === $text ? $value : array( Kses::html( $text, self::raw_meta( 'term', (int) $object_id, $key ) ) );
	}

	private static function raw_meta( string $type, int $id, string $key ): string {
		$cache = wp_cache_get( $id, $type . '_meta' );
		if ( ! is_array( $cache ) ) {
			$loaded = update_meta_cache( $type, array( $id ) );
			$cache  = is_array( $loaded ) ? (array) ( $loaded[ $id ] ?? array() ) : array();
		}
		$raw = isset( $cache[ $key ][0] ) ? maybe_unserialize( $cache[ $key ][0] ) : '';
		return is_string( $raw ) ? $raw : '';
	}

	public function filter_nav_item( mixed $item ): mixed {
		$lang = $this->lang();
		if ( ! $lang || ! is_object( $item ) || empty( $item->ID ) || empty( $item->post_title ) ) {
			return $item;
		}
		$text = $this->preloader->get( TextStore::OBJ_POST, (int) $item->ID, 'post_title', $lang->id );
		if ( null !== $text ) {
			$item->title = Kses::text( $text, (string) $item->post_title );
		}
		return $item;
	}

	public function filter_wc_name( mixed $value, mixed $product = null ): mixed {
		return $this->wc_field( $value, $product, 'post_title' );
	}

	public function filter_wc_description( mixed $value, mixed $product = null ): mixed {
		return $this->wc_field( $value, $product, $product instanceof \WC_Product_Variation ? 'meta:_variation_description' : 'post_content' );
	}

	public function filter_wc_short_description( mixed $value, mixed $product = null ): mixed {
		return $this->wc_field( $value, $product, 'post_excerpt' );
	}

	private function wc_field( mixed $value, mixed $product, string $field ): mixed {
		$lang = $this->lang();
		if ( ! $lang || ! is_string( $value ) || ! is_object( $product ) || ! method_exists( $product, 'get_id' ) ) {
			return $value;
		}
		$whole = $this->preloader->get( TextStore::OBJ_POST, (int) $product->get_id(), $field, $lang->id );
		if ( null !== $whole ) {
			return 'post_title' === $field ? Kses::text( $whole, $value ) : Kses::html( $whole, $value );
		}
		if ( 'post_title' === $field ) {
			return $value;
		}
		$out = (string) \TarkvaAit\Plugin::instance()->get( 'html_fallback' )->translate_raw( $value, 'product' );
		return $out === $value ? $value : Kses::html( $out, $value );
	}

	/** @return array<string, true> */
	private function load_meta_keys( int $object_type ): array {
		$keys = array();
		foreach ( \TarkvaAit\Plugin::instance()->get( 'fields' )->all() as $row ) {
			if ( $object_type === (int) $row->object_type && str_starts_with( (string) $row->name, 'meta:' ) ) {
				$keys[ substr( (string) $row->name, 5 ) ] = true;
			}
		}
		unset( $keys['_variation_description'] );
		return $keys;
	}
}
