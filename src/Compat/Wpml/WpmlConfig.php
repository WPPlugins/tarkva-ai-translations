<?php

namespace TarkvaAit\Compat\Wpml;

use TarkvaAit\Core\Module;
use TarkvaAit\Plugin;
use TarkvaAit\Store\Text;

defined( 'ABSPATH' ) || exit;

final class WpmlConfig implements Module {

	private const CACHE = 'tarkva_ait_wpml_config';

	/** @var array{meta:array<string,int>, term_meta:array<string,int>, options:array<string,array>, skip_types:string[], skip_taxonomies:string[], files:string[]}|null */
	private ?array $config = null;

	public function register( Plugin $plugin ): void {
		add_filter( 'tarkva_ait_post_fields', array( $this, 'post_fields' ), 10, 2 );
		add_filter( 'tarkva_ait_term_fields', array( $this, 'term_fields' ), 10, 2 );
		add_filter( 'tarkva_ait_translatable_post_types', array( $this, 'post_types' ) );
		add_filter( 'tarkva_ait_translatable_taxonomies', array( $this, 'taxonomies' ) );
		add_filter( 'tarkva_ait_registered_options', array( $this, 'options' ) );
		foreach ( array( 'activated_plugin', 'deactivated_plugin', 'switch_theme', 'upgrader_process_complete' ) as $hook ) {
			add_action(
				$hook,
				static function (): void {
					delete_option( self::CACHE );
				}
			);
		}
	}

	/** @return array{meta:array<string,int>, term_meta:array<string,int>, options:array<string,array>, skip_types:string[], skip_taxonomies:string[], files:string[]} */
	public function config(): array {
		if ( null !== $this->config ) {
			return $this->config;
		}
		$files = $this->files();
		$sig   = md5( implode( '|', array_map( static fn( $f ) => $f . ':' . (int) @filemtime( $f ), $files ) ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- a missing file only changes the cache signature
		$cache = get_option( self::CACHE );
		if ( is_array( $cache ) && ( $cache['sig'] ?? '' ) === $sig ) {
			return $this->config = $cache['config'];
		}
		$config = array( 'meta' => array(), 'term_meta' => array(), 'options' => array(), 'skip_types' => array(), 'skip_taxonomies' => array(), 'files' => $files );
		foreach ( $files as $file ) {
			$this->parse( $file, $config );
		}
		update_option( self::CACHE, array( 'sig' => $sig, 'config' => $config ), false );
		return $this->config = $config;
	}

	/** @return string[] */
	private function files(): array {
		return self::config_files();
	}

	/** @return string[] */
	public static function config_files(): array {
		$plugins = wp_get_active_and_valid_plugins();
		if ( is_multisite() && function_exists( 'wp_get_active_network_plugins' ) ) {
			$plugins = array_merge( $plugins, wp_get_active_network_plugins() );
		}
		$root = untrailingslashit( wp_normalize_path( \TarkvaAit\Core\Locations::plugins_dir() ) );
		$out  = array();
		foreach ( array_unique( array_map( 'strval', $plugins ) ) as $file ) {
			if ( untrailingslashit( wp_normalize_path( dirname( $file ) ) ) !== $root ) {
				$out[] = plugin_dir_path( $file ) . 'wpml-config.xml';
			}
		}
		$out[] = trailingslashit( get_template_directory() ) . 'wpml-config.xml';
		$out[] = trailingslashit( get_stylesheet_directory() ) . 'wpml-config.xml';
		foreach ( (array) glob( \TarkvaAit\Core\Locations::mu_plugins_dir() . '*/wpml-config.xml' ) as $f ) {
			$out[] = (string) $f;
		}
		$out[] = trailingslashit( (string) wp_upload_dir( null, false )['basedir'] ) . 'tarkva-ai-translations/tarkva-ait-config.xml';
		$out = (array) apply_filters( 'tarkva_ait_wpml_config_files', array_values( array_unique( $out ) ) );
		return array_values( array_filter( $out, 'is_readable' ) );
	}

	private function parse( string $file, array &$c ): void {
		$prev = libxml_use_internal_errors( true );
		$xml  = simplexml_load_file( $file );
		libxml_use_internal_errors( $prev );
		if ( ! $xml ) {
			return;
		}
		foreach ( $xml->xpath( '//custom-fields/custom-field' ) ?: array() as $f ) {
			$key = trim( (string) $f );
			if ( '' !== $key ) {
				$c['meta'][ $key ] = 'translate' === (string) $f['action'] ? $this->format( $f ) : 0;
			}
		}
		foreach ( $xml->xpath( '//custom-term-fields/custom-term-field' ) ?: array() as $f ) {
			$key = trim( (string) $f );
			if ( '' !== $key ) {
				$c['term_meta'][ $key ] = 'translate' === (string) $f['action'] ? $this->format( $f ) : 0;
			}
		}
		foreach ( $xml->xpath( '//custom-types/custom-type' ) ?: array() as $t ) {
			if ( '0' === (string) $t['translate'] ) {
				$c['skip_types'][] = trim( (string) $t );
			}
		}
		foreach ( $xml->xpath( '//taxonomies/taxonomy' ) ?: array() as $t ) {
			if ( '0' === (string) $t['translate'] ) {
				$c['skip_taxonomies'][] = trim( (string) $t );
			}
		}
		foreach ( $xml->xpath( '/wpml-config/admin-texts/key' ) ?: array() as $k ) {
			$name = (string) $k['name'];
			if ( '' !== $name ) {
				$c['options'][ $name ] = $this->keys( $k );
			}
		}
	}

	private function keys( \SimpleXMLElement $node ): array|bool {
		$children = $node->xpath( 'key' ) ?: array();
		if ( ! $children ) {
			return true;
		}
		$tree = array();
		foreach ( $children as $child ) {
			$tree[ (string) $child['name'] ] = $this->keys( $child );
		}
		return $tree;
	}

	private function format( \SimpleXMLElement $f ): int {
		$style = strtolower( (string) ( $f['style'] ?? '' ) );
		return in_array( $style, array( 'visual', 'textarea' ), true ) ? Text::FORMAT_HTML : Text::FORMAT_PLAIN;
	}

	/**
	 * @param mixed $fields
	 * @param mixed $post_type
	 */
	public function post_fields( mixed $fields, mixed $post_type = '' ): mixed {
		if ( ! is_array( $fields ) ) {
			return $fields;
		}
		foreach ( $this->config()['meta'] as $key => $format ) {
			if ( $format ) {
				$fields[ 'meta:' . $key ] = $format;
			}
		}
		return $fields;
	}

	/**
	 * @param mixed $fields
	 * @param mixed $taxonomy
	 */
	public function term_fields( mixed $fields, mixed $taxonomy = '' ): mixed {
		if ( ! is_array( $fields ) ) {
			return $fields;
		}
		foreach ( $this->config()['term_meta'] as $key => $format ) {
			if ( $format ) {
				$fields[ 'meta:' . $key ] = $format;
			}
		}
		return $fields;
	}

	public function post_types( mixed $types ): mixed {
		return is_array( $types ) ? array_values( array_diff( $types, $this->config()['skip_types'] ) ) : $types;
	}

	public function taxonomies( mixed $taxes ): mixed {
		return is_array( $taxes ) ? array_values( array_diff( $taxes, $this->config()['skip_taxonomies'] ) ) : $taxes;
	}

	/** @param mixed $options */
	public function options( mixed $options ): mixed {
		if ( ! is_array( $options ) ) {
			return $options;
		}
		return array_merge( $this->config()['options'], $options );
	}
}
