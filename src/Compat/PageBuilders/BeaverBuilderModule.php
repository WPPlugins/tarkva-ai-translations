<?php

namespace TarkvaAit\Compat\PageBuilders;

use TarkvaAit\Core\Module;
use TarkvaAit\Plugin;
use TarkvaAit\Routing\UrlRules;

defined( 'ABSPATH' ) || exit;

final class BeaverBuilderModule implements Module {

	private Plugin $plugin;

	public function register( Plugin $plugin ): void {
		$this->plugin = $plugin;
		if ( $plugin->registry()->is_configured() ) {
			add_action( 'plugins_loaded', array( $this, 'init' ), 20 );
		}
	}

	public function init(): void {
		if ( class_exists( 'FLBuilder' ) ) {
			add_filter( 'fl_builder_render_module_content', array( $this, 'module_html' ), 20, 1 );
		}
	}

	public function module_html( mixed $html ): mixed {
		$lang = $this->plugin->context()->current();
		if ( ! is_string( $html ) || '' === trim( $html ) || ! $lang || $lang->is_source() || is_admin() ) {
			return $html;
		}
		if ( class_exists( 'FLBuilderModel' ) && \FLBuilderModel::is_builder_active() ) {
			return $html;
		}
		$html  = $this->plugin->get( 'html_fallback' )->translate( $html, 'builder:beaver' );
		$links = $this->plugin->get( 'link_translator' );
		return UrlRules::rewrite_hrefs( $html, static fn( string $url ): ?string => $links->translate( $url, $lang ) );
	}
}
