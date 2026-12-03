<?php

namespace TarkvaAit\Compat\Acf;

use TarkvaAit\Core\Module;
use TarkvaAit\Plugin;
use TarkvaAit\Store\Text;

defined( 'ABSPATH' ) || exit;

final class AcfModule implements Module {

	private const TYPES = array(
		'text'     => Text::FORMAT_PLAIN,
		'textarea' => Text::FORMAT_PLAIN,
		'wysiwyg'  => Text::FORMAT_HTML,
	);

	private const OPTIONS = 'tarkva_ait_acf_options';

	public function register( Plugin $plugin ): void {
		if ( $plugin->registry()->is_configured() ) {
			add_action( 'plugins_loaded', array( $this, 'init' ), 20 );
		}
	}

	public function init(): void {
		if ( ! class_exists( 'ACF' ) ) {
			return;
		}
		add_filter( 'tarkva_ait_post_fields_for_post', array( $this, 'post_fields' ), 10, 2 );
		add_filter( 'tarkva_ait_term_fields_for_term', array( $this, 'term_fields' ), 10, 2 );
		add_filter( 'tarkva_ait_fields_held', array( $this, 'held' ), 10, 2 );
		add_filter( 'tarkva_ait_options_held', array( $this, 'held_options' ), 10, 1 );
		add_filter( 'tarkva_ait_registered_options', array( $this, 'options' ) );
		add_action( 'acf/save_post', array( $this, 'save_options' ), 20, 1 );
		add_action( 'tarkva_ait_sync_finished', array( $this, 'find_options' ), 5, 0 );
	}

	/**
	 * @param mixed $fields
	 * @param mixed $post
	 */
	public function post_fields( mixed $fields, mixed $post = null ): mixed {
		return is_array( $fields ) && $post instanceof \WP_Post ? $fields + self::text_fields( (array) get_post_meta( $post->ID ) ) : $fields;
	}

	/**
	 * @param mixed $fields
	 * @param mixed $term
	 */
	public function term_fields( mixed $fields, mixed $term = null ): mixed {
		return is_array( $fields ) && $term instanceof \WP_Term ? $fields + self::text_fields( (array) get_term_meta( $term->term_id ) ) : $fields;
	}

	/**
	 * @param mixed $names
	 * @param mixed $object
	 */
	public function held( mixed $names, mixed $object = null ): mixed {
		$meta = $object instanceof \WP_Post ? get_post_meta( $object->ID ) : ( $object instanceof \WP_Term ? get_term_meta( $object->term_id ) : array() );
		return array_merge( (array) $names, array_keys( self::text_fields( (array) $meta ) ) );
	}

	/** @param mixed $names */
	public function held_options( mixed $names ): mixed {
		return array_merge( (array) $names, (array) get_option( self::OPTIONS, array() ) );
	}

	/**
	 * @param array<string, mixed> $meta
	 * @return array<string, int>
	 */
	private static function text_fields( array $meta ): array {
		$out = array();
		foreach ( $meta as $name => $values ) {
			$format = str_starts_with( (string) $name, '_' ) ? null : self::format( (string) ( ( (array) ( $meta[ '_' . $name ] ?? array() ) )[0] ?? '' ) );
			if ( null !== $format && is_string( ( (array) $values )[0] ?? null ) ) {
				$out[ 'meta:' . $name ] = $format;
			}
		}
		return $out;
	}

	private static function format( string $key ): ?int {
		if ( ! str_starts_with( $key, 'field_' ) || ! function_exists( 'acf_get_field' ) ) {
			return null;
		}
		$field = acf_get_field( $key );
		return is_array( $field ) ? ( self::TYPES[ (string) ( $field['type'] ?? '' ) ] ?? null ) : null;
	}

	/** @param mixed $options */
	public function options( mixed $options ): mixed {
		if ( is_array( $options ) ) {
			foreach ( (array) get_option( self::OPTIONS, array() ) as $name ) {
				$options[ (string) $name ] = true;
			}
		}
		return $options;
	}

	/** @param mixed $post_id */
	public function save_options( mixed $post_id ): void {
		if ( 'options' === $post_id || ( is_string( $post_id ) && str_starts_with( $post_id, 'options' ) ) ) {
			$this->find_options();
		}
	}

	public function find_options(): void {
		global $wpdb;
		$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT option_name, option_value FROM %i WHERE option_name LIKE %s AND option_value LIKE %s', $wpdb->options, $wpdb->esc_like( '_options_' ) . '%', $wpdb->esc_like( 'field_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- WordPress has no search over option names; run after a scan or a save only
		$names = array();
		foreach ( (array) $rows as $row ) {
			if ( null !== self::format( (string) $row->option_value ) ) {
				$names[] = substr( (string) $row->option_name, 1 );
			}
		}
		update_option( self::OPTIONS, $names, true );
	}
}
