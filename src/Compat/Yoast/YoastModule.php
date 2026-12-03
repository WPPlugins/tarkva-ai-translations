<?php

namespace TarkvaAit\Compat\Yoast;

use TarkvaAit\Core\Module;
use TarkvaAit\Plugin;
use TarkvaAit\Store\Kses;
use TarkvaAit\Store\Text;

defined( 'ABSPATH' ) || exit;

final class YoastModule implements Module {

	private const POST_FIELDS = array(
		'title'                  => '_yoast_wpseo_title',
		'description'            => '_yoast_wpseo_metadesc',
		'open_graph_title'       => '_yoast_wpseo_opengraph-title',
		'open_graph_description' => '_yoast_wpseo_opengraph-description',
		'twitter_title'          => '_yoast_wpseo_twitter-title',
		'twitter_description'    => '_yoast_wpseo_twitter-description',
		'breadcrumb_title'       => '_yoast_wpseo_bctitle',
	);

	private Plugin $plugin;

	public function register( Plugin $plugin ): void {
		$this->plugin = $plugin;
		if ( $plugin->registry()->is_configured() ) {
			add_action( 'plugins_loaded', array( $this, 'init' ), 20 );
		}
	}

	public function init(): void {
		if ( ! defined( 'WPSEO_VERSION' ) ) {
			return;
		}
		add_filter( 'tarkva_ait_post_fields', array( $this, 'post_fields' ), 10, 1 );
		add_filter( 'wpseo_dynamic_permalinks_enabled', array( $this, 'dynamic_permalinks' ) );
		add_filter( 'wpseo_breadcrumb_links', array( $this, 'breadcrumbs' ) );
		add_filter( 'wpseo_frontend_presentation', array( $this, 'presentation' ), 10, 1 );
	}

	private function translating(): bool {
		$lang = $this->plugin->context()->current();
		return $lang && ! $lang->is_source() && ! is_admin();
	}

	/** @param mixed $fields */
	public function post_fields( mixed $fields ): mixed {
		if ( is_array( $fields ) ) {
			foreach ( self::POST_FIELDS as $meta ) {
				$fields[ 'meta:' . $meta ] ??= Text::FORMAT_PLAIN;
			}
		}
		return $fields;
	}

	/** @param mixed $presentation */
	public function presentation( mixed $presentation ): mixed {
		if ( ! $this->translating() || ! is_object( $presentation ) || ! isset( $presentation->model ) || ! is_object( $presentation->model ) ) {
			return $presentation;
		}
		$model = $presentation->model;
		$id    = (int) ( $model->object_id ?? 0 );
		if ( ! $id || 'post' !== (string) ( $model->object_type ?? '' ) ) {
			return $presentation;
		}
		foreach ( self::POST_FIELDS as $field => $key ) {
			if ( empty( $model->{$field} ) ) {
				continue;
			}
			$text = (string) get_post_meta( $id, $key, true );
			if ( '' !== $text ) {
				$model->{$field} = Kses::text( $text );
			}
		}
		return $presentation;
	}

	public function dynamic_permalinks( mixed $enabled ): mixed {
		return $this->translating() ? true : $enabled;
	}

	/** @param mixed $crumbs */
	public function breadcrumbs( mixed $crumbs ): mixed {
		if ( ! $this->translating() || ! is_array( $crumbs ) ) {
			return $crumbs;
		}
		foreach ( $crumbs as $i => $crumb ) {
			if ( ! is_array( $crumb ) ) {
				continue;
			}
			if ( ! empty( $crumb['id'] ) && get_post( (int) $crumb['id'] ) ) {
				$id                   = (int) $crumb['id'];
				$crumbs[ $i ]['url']  = esc_url_raw( (string) get_permalink( $id ) );
				$label                = (string) get_post_meta( $id, '_yoast_wpseo_bctitle', true );
				$crumbs[ $i ]['text'] = Kses::text( '' !== $label ? $label : get_the_title( $id ) );
			} elseif ( ! empty( $crumb['term_id'] ) ) {
				$term = get_term( (int) $crumb['term_id'] );
				if ( $term instanceof \WP_Term ) {
					$link                 = get_term_link( $term );
					$crumbs[ $i ]['url']  = esc_url_raw( is_string( $link ) ? $link : (string) ( $crumb['url'] ?? '' ) );
					$crumbs[ $i ]['text'] = Kses::text( $term->name );
				}
			} elseif ( isset( $crumb['url'] ) && untrailingslashit( (string) $crumb['url'] ) === untrailingslashit( (string) get_option( 'home' ) ) ) {
				$crumbs[ $i ]['url'] = esc_url_raw( home_url( '/' ) );
			}
		}
		return $crumbs;
	}
}
