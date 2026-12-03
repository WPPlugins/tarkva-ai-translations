<?php

namespace TarkvaAit\Store;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- plugin-owned tables (Schema::table()); values always go through $wpdb->prepare().

final class FieldRegistry {

	public const MODE_TRANSLATE = 1;

	/** @var array<string, object>|null */
	private ?array $rows = null;

	public function id( int $object_type, string $name, int $format = Text::FORMAT_PLAIN, string $provider = 'core' ): int {
		$key = $object_type . ':' . $name;
		$all = $this->all();
		if ( isset( $all[ $key ] ) ) {
			return (int) $all[ $key ]->id;
		}
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (object_type, name, format, mode, provider) VALUES (%d, %s, %d, %d, %s)', Schema::table( 'fields' ), $object_type, $name, $format, self::MODE_TRANSLATE, $provider ) );
		$this->flush();
		return (int) ( $this->all()[ $key ]->id ?? 0 );
	}

	public function find( int $object_type, string $name ): ?object {
		return $this->all()[ $object_type . ':' . $name ] ?? null;
	}

	public function by_id( int $id ): ?object {
		foreach ( $this->all() as $row ) {
			if ( (int) $row->id === $id ) {
				return $row;
			}
		}
		return null;
	}

	/** @return array<string, object> */
	public function all(): array {
		if ( null === $this->rows ) {
			$cached = wp_cache_get( 'fields', 'tarkva_ait' );
			if ( ! is_array( $cached ) ) {
				global $wpdb;
				$cached = array();
				foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i', Schema::table( 'fields' ) ) ) as $r ) {
					$cached[ $r->object_type . ':' . $r->name ] = $r;
				}
				wp_cache_set( 'fields', $cached, 'tarkva_ait' );
			}
			$this->rows = $cached;
		}
		return $this->rows;
	}

	public function flush(): void {
		$this->rows = null;
		wp_cache_delete( 'fields', 'tarkva_ait' );
	}

	public const OPTION_MEDIA = 'tarkva_ait_translate_media';

	public static function media_enabled(): bool {
		return '1' === (string) get_option( self::OPTION_MEDIA, '0' );
	}

	public static function drop_media_jobs(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE state IN (0,4) AND context LIKE %s', Schema::table( 'queue' ), '%' . $wpdb->esc_like( '"post_type":"attachment"' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- plugin-owned table, fixed pattern
	}

	/**
	 * @param bool $with_media
	 * @return string[]
	 */
	public static function post_types( bool $with_media = false ): array {
		$types = array_values( array_filter( get_post_types( array( 'public' => true ) ), 'is_post_type_viewable' ) );
		$types = array_merge( $types, array( 'nav_menu_item', 'wp_block' ) );
		if ( ! $with_media && ! self::media_enabled() ) {
			$types = array_values( array_diff( $types, array( 'attachment' ) ) );
		}
		if ( ! $with_media ) {
			$types = array_values( array_diff( $types, Exclusions::list( Exclusions::POST_TYPES ) ) );
		}
		return array_values( array_unique( (array) apply_filters( 'tarkva_ait_translatable_post_types', $types ) ) );
	}

	private const PAGE_FIRST_TYPES = array( 'elementor_library', 'elementskit_template', 'elementskit_content', 'elementskit_widget', 'et_pb_layout', 'fl-builder-template', 'bricks_template', 'ct_template', 'wp_block', 'nav_menu_item' );

	public static function waits_for_page( string $post_type ): bool {
		return in_array( $post_type, self::page_first_types(), true );
	}

	/** @return string[] */
	public static function page_first_types(): array {
		return array_values( (array) apply_filters( 'tarkva_ait_page_first_post_types', self::PAGE_FIRST_TYPES ) );
	}

	/** @return string[] */
	public static function taxonomies(): array {
		return array_values( (array) apply_filters( 'tarkva_ait_translatable_taxonomies', array_values( get_taxonomies( array( 'public' => true ) ) ) ) );
	}

	/** @return array<string, int> */
	public static function post_fields( string $post_type ): array {
		$fields = array( 'post_title' => Text::FORMAT_PLAIN );
		if ( 'nav_menu_item' !== $post_type ) {
			$fields['post_content'] = Text::FORMAT_HTML;
			$fields['post_excerpt'] = Text::FORMAT_HTML;
		}
		if ( 'attachment' === $post_type ) {
			$fields = array(
				'post_excerpt'                   => Text::FORMAT_HTML,
				'meta:_wp_attachment_image_alt' => Text::FORMAT_PLAIN,
			);
		} elseif ( 'wp_block' === $post_type ) {
			unset( $fields['post_title'] );
		}
		return (array) apply_filters( 'tarkva_ait_post_fields', $fields, $post_type );
	}

	/** @return array<string, int> */
	public static function term_fields( string $taxonomy ): array {
		$fields = (array) apply_filters( 'tarkva_ait_term_fields', array( 'name' => Text::FORMAT_PLAIN, 'description' => Text::FORMAT_HTML ), $taxonomy );
		if ( in_array( $taxonomy, Exclusions::list( Exclusions::TAXONOMIES ), true ) ) {
			unset( $fields['name'] );
		}
		return $fields;
	}
}
