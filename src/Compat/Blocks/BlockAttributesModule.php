<?php

namespace TarkvaAit\Compat\Blocks;

use TarkvaAit\Core\Module;
use TarkvaAit\Plugin;

defined( 'ABSPATH' ) || exit;

final class BlockAttributesModule implements Module {
	private const ATTRIBUTES = array(
		'core/navigation-link'          => array( 'label', 'title' ),
		'core/navigation-submenu'       => array( 'label', 'title' ),
		'core/home-link'                => array( 'label' ),
		'core/search'                   => array( 'label', 'placeholder', 'buttonText' ),
		'core/read-more'                => array( 'content' ),
		'core/post-excerpt'             => array( 'moreText' ),
		'core/query-pagination-next'    => array( 'label' ),
		'core/query-pagination-previous' => array( 'label' ),
		'core/post-navigation-link'     => array( 'label' ),
		'core/comments-pagination-next' => array( 'label' ),
		'core/comments-pagination-previous' => array( 'label' ),
	);

	private const TEXT_BLOCKS = array( 'core/paragraph', 'core/heading', 'core/button', 'core/list-item', 'core/verse', 'core/preformatted', 'core/pullquote', 'core/image', 'core/details' );

	private Plugin $plugin;

	private int $in_part = 0;

	private int $translated = 0;

	/** @var array<string, string[]>|null */
	private ?array $attributes = null;

	public function register( Plugin $plugin ): void {
		$this->plugin = $plugin;
		if ( $plugin->registry()->is_configured() ) {
			add_filter( 'render_block_data', array( $this, 'translate' ), 10, 1 );
			add_filter( 'block_core_navigation_render_inner_blocks', array( $this, 'navigation' ) );
			add_filter( 'nav_menu_link_attributes', array( $this, 'menu_link' ), 10, 2 );
			add_filter( 'pre_render_block', array( $this, 'pre_render' ), 10, 2 );
			add_filter( 'render_block', array( $this, 'rendered' ), 10, 2 );
		}
	}

	/** @param mixed $blocks */
	public function navigation( mixed $blocks ): mixed {
		if ( ! is_iterable( $blocks ) ) {
			return $blocks;
		}
		foreach ( $blocks as $block ) {
			if ( $block instanceof \WP_Block ) {
				$data              = $this->translate( array( 'blockName' => $block->name, 'attrs' => $block->attributes ) );
				$block->attributes = (array) $data['attrs'];
				if ( $block->inner_blocks ) {
					$this->navigation( $block->inner_blocks );
				}
			}
		}
		return $blocks;
	}

	/**
	 * @param mixed $pre
	 * @param mixed $block
	 */
	public function pre_render( mixed $pre, mixed $block ): mixed {
		if ( null !== $pre || ! is_array( $block ) || is_admin() ) {
			return $pre;
		}
		$name = (string) ( $block['blockName'] ?? '' );
		if ( 'core/template-part' === $name ) {
			++$this->in_part;
			return $pre;
		}
		if ( 'core/post-content' === $name ) {
			++$this->translated;
			return $pre;
		}
		if ( 'core/block' !== $name || empty( $block['attrs']['ref'] ) || ! empty( $block['attrs']['content'] ) ) {
			return $pre;
		}
		$lang = $this->plugin->context()->current();
		if ( ! $lang || $lang->is_source() || 'publish' !== get_post_status( (int) $block['attrs']['ref'] ) ) {
			return $pre;
		}
		static $rendering = array();
		$ref  = (int) $block['attrs']['ref'];
		$text = isset( $rendering[ $ref ] ) ? null : $this->plugin->get( 'preloader' )->get( \TarkvaAit\Store\TextStore::OBJ_POST, $ref, 'post_content', $lang->id );
		if ( ! is_string( $text ) || '' === trim( $text ) ) {
			return $pre;
		}
		$rendering[ $ref ] = true;
		++$this->translated;
		try {
			return do_blocks( \TarkvaAit\Store\Kses::html( $text, (string) get_post_field( 'post_content', $ref, 'raw' ) ) );
		} finally {
			--$this->translated;
			unset( $rendering[ $ref ] );
		}
	}

	/**
	 * @param mixed $html
	 * @param mixed $block
	 */
	public function rendered( mixed $html, mixed $block = array() ): mixed {
		$name = is_array( $block ) ? (string) ( $block['blockName'] ?? '' ) : '';
		if ( 'core/template-part' === $name ) {
			$this->in_part = max( 0, $this->in_part - 1 );
			return $html;
		}
		if ( 'core/post-content' === $name ) {
			$this->translated = max( 0, $this->translated - 1 );
			return $html;
		}
		if ( ! $this->in_part || $this->translated || ! is_string( $html ) || '' === trim( $html ) || ! in_array( $name, self::TEXT_BLOCKS, true ) ) {
			return $html;
		}
		$lang = $this->plugin->context()->current();
		if ( ! $lang || $lang->is_source() ) {
			return $html;
		}
		$html  = \TarkvaAit\Store\Kses::html( $this->plugin->get( 'html_fallback' )->translate( $html, 'template-part' ), $html );
		$links = $this->plugin->get( 'link_translator' );
		return \TarkvaAit\Routing\UrlRules::rewrite_hrefs( $html, static fn( string $url ): ?string => $links->translate( $url, $lang ) );
	}

	/**
	 * @param mixed $atts
	 * @param mixed $item
	 */
	public function menu_link( mixed $atts, mixed $item = null ): mixed {
		$lang = $this->plugin->context()->current();
		if ( ! is_array( $atts ) || empty( $atts['href'] ) || ! is_object( $item ) || 'custom' !== ( $item->type ?? '' ) || ! $lang || $lang->is_source() ) {
			return $atts;
		}
		if ( in_array( \TarkvaAit\Frontend\Switcher::MENU_ITEM_CLASS, (array) ( $item->classes ?? array() ), true ) ) {
			return $atts;
		}
		$atts['href'] = esc_url_raw( $this->plugin->get( 'link_translator' )->translate( (string) $atts['href'], $lang ) ?? $atts['href'] );
		return $atts;
	}

	/** @param mixed $block */
	public function translate( mixed $block ): mixed {
		if ( ! is_array( $block ) || empty( $block['blockName'] ) || empty( $block['attrs'] ) || is_admin() ) {
			return $block;
		}
		$this->attributes ??= (array) apply_filters( 'tarkva_ait_block_text_attributes', self::ATTRIBUTES );
		$names = $this->attributes[ (string) $block['blockName'] ] ?? array();
		if ( ! $names ) {
			return $block;
		}
		$lang = $this->plugin->context()->current();
		if ( ! $lang || $lang->is_source() ) {
			return $block;
		}
		$fallback = $this->plugin->get( 'html_fallback' );
		if ( isset( $block['attrs']['url'] ) && is_string( $block['attrs']['url'] ) && str_starts_with( (string) $block['blockName'], 'core/navigation-' ) ) {
			$url                   = $this->plugin->get( 'link_translator' )->translate( $block['attrs']['url'], $lang );
			$block['attrs']['url'] = null === $url ? $block['attrs']['url'] : esc_url_raw( $url );
		}
		foreach ( (array) $names as $name ) {
			if ( isset( $block['attrs'][ $name ] ) && is_string( $block['attrs'][ $name ] ) && '' !== trim( $block['attrs'][ $name ] ) ) {
				$block['attrs'][ $name ] = $fallback->translate( $block['attrs'][ $name ], 'block:' . $block['blockName'] );
			}
		}
		return $block;
	}
}
