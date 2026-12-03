<?php

namespace TarkvaAit\Seo;

use TarkvaAit\Core\Module;
use TarkvaAit\Plugin;

defined( 'ABSPATH' ) || exit;

final class Hreflang implements Module {

	private Plugin $plugin;

	public function register( Plugin $plugin ): void {
		$this->plugin = $plugin;
		if ( ! $plugin->registry()->is_configured() ) {
			return;
		}
		add_action( 'wp_head', array( $this, 'output' ), 1 );
	}

	public function output(): void {
		$urls = $this->plugin->get( 'alternates' )->for_request();
		if ( count( $urls ) < 2 ) {
			return;
		}
		$reg  = $this->plugin->registry();
		$tags = array();
		foreach ( $urls as $id => $url ) {
			$tags[ $reg->by_id( $id )->hreflang ] ??= $url;
		}
		foreach ( $urls as $id => $url ) {
			foreach ( $reg->by_id( $id )->hreflang_aliases as $alias ) {
				$tags[ $alias ] ??= $url;
			}
		}
		$source = $reg->source();
		if ( $source && isset( $urls[ $source->id ] ) ) {
			$tags['x-default'] ??= $urls[ $source->id ];
		}
		foreach ( $tags as $code => $url ) {
			printf( '<link rel="alternate" hreflang="%s" href="%s" />' . "\n", esc_attr( (string) $code ), esc_url( $url ) );
		}
	}
}
