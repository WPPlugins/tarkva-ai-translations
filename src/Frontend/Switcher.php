<?php

namespace TarkvaAit\Frontend;

use TarkvaAit\Core\Module;
use TarkvaAit\Language\Language;
use TarkvaAit\Plugin;

defined( 'ABSPATH' ) || exit;

final class Switcher implements Module {

	public const BLOCK = 'tarkva-ait/language-switcher';

	public const MENU_ITEM_CLASS = 'tarkva-ait-lang';

	private Plugin $plugin;

	private int $instance = 0;

	public function register( Plugin $plugin ): void {
		$this->plugin = $plugin;
		add_shortcode( 'tarkva_ait_switcher', array( $this, 'shortcode' ) );
		add_action( 'init', array( $this, 'register_block' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'assets' ) );
		if ( $plugin->registry()->is_configured() ) {
			add_filter( 'wp_nav_menu_objects', array( $this, 'menu_items' ), 20, 1 );
			add_filter( 'language_attributes', array( $this, 'direction' ), 20, 1 );
			add_action( 'wp_footer', array( $this, 'floating' ), 20 );
		}
	}

	/** @return array<string, array<string, bool>> */
	public static function allowed_html(): array {
		return array(
			'div'    => array( 'class' => true, 'data-tarkva-ait-ls' => true ),
			'button' => array( 'type' => true, 'class' => true, 'aria-expanded' => true, 'aria-controls' => true, 'aria-label' => true ),
			'ul'     => array( 'class' => true, 'id' => true, 'aria-label' => true ),
			'li'     => array( 'class' => true ),
			'a'      => array( 'class' => true, 'href' => true, 'hreflang' => true, 'lang' => true, 'aria-current' => true ),
			'span'   => array( 'class' => true, 'aria-hidden' => true ),
			'img'    => array( 'class' => true, 'src' => true, 'alt' => true, 'width' => true, 'height' => true, 'loading' => true, 'decoding' => true ),
		);
	}

	public function register_preview( Plugin $plugin ): void {
		$this->plugin = $plugin;
	}

	public function assets(): void {
		if ( ! $this->plugin->registry()->is_configured() ) {
			return;
		}
		self::register_assets();
		wp_enqueue_style( 'tarkva-ait-switcher' );
		$o = SwitcherSettings::get();
		if ( $o['floating'] || $o['floating_mobile'] ) {
			wp_enqueue_script( 'tarkva-ait-switcher' );
		}
	}

	public static function register_assets(): void {
		if ( wp_style_is( 'tarkva-ait-switcher', 'registered' ) ) {
			return;
		}
		wp_register_style( 'tarkva-ait-switcher', plugins_url( 'assets/switcher.css', TARKVA_AIT_FILE ), array(), TARKVA_AIT_VERSION );
		wp_add_inline_style( 'tarkva-ait-switcher', self::inline_css( SwitcherSettings::get() ) );
		wp_register_script( 'tarkva-ait-switcher', plugins_url( 'assets/switcher.js', TARKVA_AIT_FILE ), array(), TARKVA_AIT_VERSION, array( 'in_footer' => true, 'strategy' => 'defer' ) );
	}

	/** @param array<string, mixed> $o */
	public static function inline_css( array $o ): string {
		$base  = SwitcherSettings::defaults();
		$color = static fn( string $key ): string => (string) ( sanitize_hex_color( (string) ( $o[ $key ] ?? '' ) ) ?: $base[ $key ] );
		return sprintf(
			'.tarkva-ait-ls{--tarkva-ait-ls-bg:%s;--tarkva-ait-ls-text:%s;--tarkva-ait-ls-border:%s;--tarkva-ait-ls-hover:%s;--tarkva-ait-ls-radius:%dpx}',
			$color( 'bg' ),
			$color( 'text' ),
			$color( 'border' ),
			$color( 'hover_bg' ),
			max( 0, min( 30, (int) ( $o['radius'] ?? $base['radius'] ) ) )
		);
	}

	public function register_block(): void {
		wp_register_script( 'tarkva-ait-switcher-block', plugins_url( 'assets/switcher-block.js', TARKVA_AIT_FILE ), array( 'wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components', 'wp-server-side-render', 'wp-i18n' ), TARKVA_AIT_VERSION, true );
		wp_set_script_translations( 'tarkva-ait-switcher-block', 'tarkva-ai-translations' );
		self::register_assets();
		register_block_type(
			self::BLOCK,
			array(
				'api_version'     => '3',
				'title'           => __( 'Language switcher', 'tarkva-ai-translations' ),
				'category'        => 'widgets',
				'icon'            => 'translation',
				'attributes'      => array(
					'style'   => array( 'type' => 'string', 'default' => '' ),
					'display' => array( 'type' => 'string', 'default' => '' ),
				),
				'editor_script'   => 'tarkva-ait-switcher-block',
				'style'           => 'tarkva-ait-switcher',
				'render_callback' => fn( array $attrs ) => wp_kses( $this->render( array_filter( $attrs ) ), self::allowed_html(), array_merge( wp_allowed_protocols(), array( 'data' ) ) ),
			)
		);
	}

	/** @param array|string $atts */
	public function shortcode( mixed $atts = array() ): string {
		$atts = is_array( $atts ) ? $atts : array();
		$legacy = array(
			'native' => array( 'display' => 'name', 'names' => 'native' ),
			'name'   => array( 'display' => 'name', 'names' => 'english' ),
		);
		if ( isset( $atts['display'] ) && isset( $legacy[ $atts['display'] ] ) ) {
			$atts = array_merge( $atts, $legacy[ $atts['display'] ] );
		}
		return wp_kses( $this->render( $atts ), self::allowed_html(), array_merge( wp_allowed_protocols(), array( 'data' ) ) );
	}

	public function floating(): void {
		$o = SwitcherSettings::get();
		if ( ( ! $o['floating'] && ! $o['floating_mobile'] ) || is_admin() || is_embed() || is_feed() ) {
			return;
		}
		$html = $this->render( array( 'style' => 'dropdown' ), 'floating' );
		if ( '' === $html ) {
			return;
		}
		printf( '<div class="%s">', esc_attr( 'tarkva-ait-ls-float tarkva-ait-ls-float--' . $o['floating_pos'] . ' tarkva-ait-ls-float--m-' . $o['floating_pos_mobile'] . ( $o['floating'] ? '' : ' tarkva-ait-ls-float--no-desktop' ) . ( $o['floating_mobile'] ? '' : ' tarkva-ait-ls-float--no-mobile' ) ) );
		echo wp_kses( $html, self::allowed_html(), array_merge( wp_allowed_protocols(), array( 'data' ) ) );
		echo '</div>';
	}

	/** @param array<string, mixed> $overrides */
	public function render( array $overrides = array(), string $where = 'inline' ): string {
		$reg = $this->plugin->registry();
		if ( ! $reg->is_configured() ) {
			return '';
		}
		self::register_assets();
		wp_enqueue_script( 'tarkva-ait-switcher' );
		$o     = SwitcherSettings::sanitize( $overrides );
		$items = $this->items();
		if ( count( $items ) < 2 ) {
			return '';
		}
		$current = $this->plugin->context()->current() ?? $reg->source();
		$size    = 'normal' === $o['size'] ? '' : ' tarkva-ait-ls--' . $o['size'];
		++$this->instance;

		if ( 'list' === $o['style'] ) {
			$out = '';
			foreach ( $items as [ $lang, $url ] ) {
				$is = $current && $current->id === $lang->id;
				if ( $is && $o['hide_current'] ) {
					continue;
				}
				$out .= '<li class="tarkva-ait-ls__item' . ( $is ? ' tarkva-ait-ls__item--current' : '' ) . '">' . $this->link( $lang, $url, $o, $is ) . '</li>';
			}
			return '<ul class="tarkva-ait-ls tarkva-ait-ls--list' . $size . '" aria-label="' . esc_attr__( 'Language', 'tarkva-ai-translations' ) . '">' . $out . '</ul>';
		}

		$id    = 'tarkva-ait-ls-' . $this->instance;
		$links = '';
		$label = '';
		foreach ( $items as [ $lang, $url ] ) {
			if ( $current && $current->id === $lang->id ) {
				$label = $this->label( $lang, (string) $o['display'], $o );
				continue;
			}
			$links .= '<li>' . $this->link( $lang, $url, $o, false ) . '</li>';
		}
		$name = $current ? $this->name_of( $current, $o ) : '';
		return sprintf(
			'<div class="tarkva-ait-ls tarkva-ait-ls--dropdown%1$s%2$s" data-tarkva-ait-ls="%3$s"><button type="button" class="tarkva-ait-ls__toggle" aria-expanded="false" aria-controls="%4$s" aria-label="%5$s">%6$s<span class="tarkva-ait-ls__caret" aria-hidden="true"></span></button><ul class="tarkva-ait-ls__menu" id="%4$s">%7$s</ul></div>',
			$size,
			( 'hover' === $o['open_on'] ? ' tarkva-ait-ls--hover' : '' ) . ( $o['bg_transparent'] ? ' tarkva-ait-ls--clear' : '' ),
			esc_attr( (string) $o['open_on'] ),
			esc_attr( $id ),
			/* translators: %s: current language name */
			esc_attr( sprintf( __( 'Language: %s', 'tarkva-ai-translations' ), $name ) ),
			$label,
			$links
		);
	}

	/** @param array<string, mixed> $o */
	private function name_of( Language $lang, array $o ): string {
		if ( 'english' === $o['names'] ) {
			return $lang->name;
		}
		$page = $this->plugin->context()->current() ?? $this->plugin->registry()->source();
		if ( 'site' !== $o['names'] || ! $page || ! class_exists( \Locale::class ) ) {
			return $lang->native_name;
		}
		$primary = static fn( string $l ): string => strtolower( (string) strtok( $l, '_-' ) );
		$shared  = count( array_filter( $this->plugin->registry()->public_languages(), static fn( Language $l ) => $primary( $l->locale ) === $primary( $lang->locale ) ) ) > 1;
		$name    = $shared ? \Locale::getDisplayName( $lang->locale, $page->locale ) : \Locale::getDisplayLanguage( $lang->locale, $page->locale );
		if ( ! is_string( $name ) || '' === $name || strtolower( $name ) === strtolower( $lang->locale ) ) {
			return $lang->native_name;
		}
		return mb_strtoupper( mb_substr( $name, 0, 1 ) ) . mb_substr( $name, 1 );
	}

	/** @param array<string, mixed> $o */
	private function link( Language $lang, string $url, array $o, bool $current ): string {
		return sprintf(
			'<a class="tarkva-ait-ls__link" href="%1$s" hreflang="%2$s" lang="%2$s"%3$s>%4$s</a>',
			esc_url( $url ),
			esc_attr( $lang->hreflang ),
			$current ? ' aria-current="true"' : '',
			$this->label( $lang, (string) $o['display'], $o )
		);
	}

	/** @param array<string, mixed> $o */
	public function label( Language $lang, string $display, array $o ): string {
		$name = $this->name_of( $lang, $o );
		$code = strtoupper( (string) ( $lang->url_slug ?? strtok( $lang->locale, '_' ) ) );
		$flag = '';
		if ( str_starts_with( $display, 'flag' ) ) {
			$src = Flags::url( $lang, (string) $o['flag_shape'] );
			if ( $src ) {
				$flag = sprintf(
					'<img class="tarkva-ait-ls__flag tarkva-ait-ls__flag--%1$s" src="%2$s" alt="%3$s" width="%4$d" height="%5$d" loading="lazy" decoding="async">',
					esc_attr( (string) $o['flag_shape'] ),
					esc_url( $src, array( 'http', 'https', 'data' ) ),
					'flag' === $display ? esc_attr( $name ) : '',
					20,
					'rect' === $o['flag_shape'] ? 15 : 20
				);
			}
		}
		$text = match ( $display ) {
			'flag_code', 'code' => $code,
			'flag'              => '' === $flag ? $code : '',
			default             => $name,
		};
		return $flag . ( '' !== $text ? '<span class="tarkva-ait-ls__label">' . esc_html( $text ) . '</span>' : '' );
	}

	/** @return array<int, array{0: Language, 1: string}> */
	private function items(): array {
		$reg     = $this->plugin->registry();
		$preview = is_admin() || wp_is_json_request();
		$urls    = $preview ? array() : $this->plugin->get( 'alternates' )->for_request();
		$tail = $preview ? '' : (string) $this->plugin->get( 'router' )->tail();
		if ( '' !== $tail ) {
			$urls = array_map( static fn( string $url ): string => trailingslashit( $url ) . $tail, $urls );
		}
		$urls = $this->with_query( $urls );
		if ( ! $urls ) {
			$links = $this->plugin->get( 'links' );
			foreach ( $reg->all() as $l ) {
				if ( $l->is_source() || Language::STATUS_ACTIVE === $l->status ) {
					$urls[ $l->id ] = $preview ? '#' : (string) $links->in_language( $l, static fn() => home_url( '/' ) );
				}
			}
		}
		$out = array();
		foreach ( $urls as $id => $url ) {
			$lang = $reg->by_id( (int) $id );
			if ( $lang ) {
				$out[] = array( $lang, $url );
			}
		}
		return $out;
	}

	/** @param mixed $items */
	public function menu_items( mixed $items ): mixed {
		if ( ! is_array( $items ) ) {
			return $items;
		}
		$o       = SwitcherSettings::get();
		$display = (string) $o['menu_display'];
		$out     = array();
		foreach ( $items as $item ) {
			if ( ! is_object( $item ) || '#tarkva-ait-switcher' !== ( $item->url ?? '' ) ) {
				$out[] = $item;
				continue;
			}
			$current = $this->plugin->context()->current();
			$langs   = $this->items();
			$parent  = null;
			if ( 'dropdown' === $o['menu_style'] && $current ) {
				foreach ( $langs as [ $lang, $url ] ) {
					if ( $lang->id === $current->id ) {
						$parent = $this->menu_clone( $item, $lang, $url, $display, $o, 0 );
						$parent->classes[] = 'menu-item-has-children';
						$parent->classes[] = 'current-menu-item';
						$parent->current   = true;
						$out[]             = $parent;
					}
				}
			}
			$order = 1;
			foreach ( $langs as [ $lang, $url ] ) {
				$is = $current && $current->id === $lang->id;
				if ( $parent && $is ) {
					continue;
				}
				$clone = $this->menu_clone( $item, $lang, $url, $display, $o, $order++ );
				if ( $parent ) {
					$clone->menu_item_parent = (string) $parent->db_id;
				} elseif ( $is ) {
					$clone->classes[] = 'current-menu-item';
					$clone->current   = true;
				}
				$out[] = $clone;
			}
		}
		return $out;
	}

	/** @param array<string, mixed> $o */
	private function menu_clone( object $item, Language $lang, string $url, string $display, array $o, int $order ): object {
		$clone             = clone $item;
		$clone->ID         = (int) $item->ID * 1000 + $lang->id;
		$clone->db_id      = $clone->ID;
		$clone->url        = esc_url_raw( (string) $url );
		$clone->title      = $this->label( $lang, $display, $o );
		$clone->attr_title = esc_attr( $lang->name );
		$clone->xfn        = '';
		$clone->classes    = array_merge( (array) $item->classes, array( self::MENU_ITEM_CLASS, self::MENU_ITEM_CLASS . '-' . $lang->hreflang ) );
		$clone->menu_order = (int) $item->menu_order + $order;
		$current           = $this->plugin->context()->current();
		if ( $current ) {
			$this->plugin->get( 'preloader' )->mark_empty( \TarkvaAit\Store\TextStore::OBJ_POST, array( $clone->ID ), $current->id );
		}
		return $clone;
	}

	private const DROP_QUERY = array( 'tarkva_ait_lang', 'lang', 'fbclid', 'gclid', 'msclkid', 'add-to-cart', 'remove_item', 'undo_item', 'order_again', 'removed_item', 'added-to-cart', 'quantity', 'variation_id', '_wpnonce', 'wc-ajax' );

	private function with_query( array $urls ): array {
		$drop  = (array) apply_filters( 'tarkva_ait_switcher_drop_query', self::DROP_QUERY );
		$query = array();
		foreach ( (array) $_GET as $k => $v ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only, values are encoded by add_query_arg() and escaped on output
			$k = sanitize_key( (string) $k );
			if ( '' === $k || in_array( $k, $drop, true ) || str_starts_with( $k, 'utm_' ) ) {
				continue;
			}
			$query[ $k ] = is_array( $v ) ? map_deep( wp_unslash( $v ), 'sanitize_text_field' ) : sanitize_text_field( wp_unslash( (string) $v ) );
		}
		if ( ! $query ) {
			return $urls;
		}
		$query = urlencode_deep( $query );
		return array_map( static fn( $u ) => add_query_arg( $query, $u ), $urls );
	}

	public function direction( mixed $output ): mixed {
		$lang = $this->plugin->context()->current();
		if ( ! is_string( $output ) || ! $lang ) {
			return $output;
		}
		if ( '' !== $lang->hreflang ) {
			$output = (string) preg_replace( '/\blang="[^"]*"/', 'lang="' . esc_attr( $lang->hreflang ) . '"', $output );
		}
		if ( ! $lang->rtl || is_rtl() || str_contains( $output, 'dir=' ) ) {
			return $output;
		}
		return trim( $output . ' dir="rtl"' );
	}
}
