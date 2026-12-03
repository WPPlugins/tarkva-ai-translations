<?php

namespace TarkvaAit\Compat\Links;

use TarkvaAit\Core\Module;
use TarkvaAit\Plugin;
use TarkvaAit\Routing\UrlRules;

defined( 'ABSPATH' ) || exit;

final class OutputLinksModule implements Module {

	private Plugin $plugin;

	public function register( Plugin $plugin ): void {
		$this->plugin = $plugin;
		if ( ! $plugin->registry()->is_configured() ) {
			return;
		}
		add_filter( 'do_shortcode_tag', array( $this, 'links' ), 99, 1 );
		foreach ( array( 'widget_text_content', 'widget_block_content', 'widget_custom_html_content' ) as $hook ) {
			add_filter( $hook, array( $this, 'links' ), 99, 1 );
		}
	}

	public function links( mixed $html ): mixed {
		if ( ! is_string( $html ) || false === stripos( $html, 'href' ) || is_admin() ) {
			return $html;
		}
		$lang = $this->plugin->context()->current();
		if ( ! $lang || $lang->is_source() ) {
			return $html;
		}
		$links = $this->plugin->get( 'link_translator' );
		return UrlRules::rewrite_hrefs( $html, static fn( string $url ): ?string => $links->translate( $url, $lang ) );
	}
}
