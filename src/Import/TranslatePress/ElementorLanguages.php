<?php

namespace TarkvaAit\Import\TranslatePress;

use TarkvaAit\Compat\Elementor\LanguageVisibility;

defined( 'ABSPATH' ) || exit;

final class ElementorLanguages {

	private const FIELDS = array(
		'trp_exclude_handler'                            => LanguageVisibility::HIDE,
		'trp_excluded_languages'                         => LanguageVisibility::HIDE_IN,
		'trp_language_restriction'                       => LanguageVisibility::ONLY,
		'trp_restricted_languages'                       => LanguageVisibility::ONLY_IN,
		'trp_language_restriction_automatic_translation' => LanguageVisibility::TRANSLATE,
	);

	/**
	 * @param array<int|string, mixed> $elements
	 * @return array<int|string, mixed>
	 */
	public static function convert( array $elements, int &$copied ): array {
		foreach ( $elements as $i => $element ) {
			if ( ! is_array( $element ) ) {
				continue;
			}
			foreach ( self::FIELDS as $theirs => $ours ) {
				if ( isset( $element['settings'][ $theirs ] ) && ! isset( $element['settings'][ $ours ] ) ) {
					$elements[ $i ]['settings'][ $ours ] = $element['settings'][ $theirs ];
					++$copied;
				}
			}
			if ( ! empty( $element['elements'] ) && is_array( $element['elements'] ) ) {
				$elements[ $i ]['elements'] = self::convert( $element['elements'], $copied );
			}
		}
		return $elements;
	}

	/** @return array{pages:int, fields:int} */
	public static function run( bool $dry_run ): array {
		global $wpdb;
		$ids   = $wpdb->get_col( $wpdb->prepare( 'SELECT m.post_id FROM %i m JOIN %i p ON p.ID = m.post_id WHERE m.meta_key = %s AND m.meta_value LIKE %s AND p.post_type <> %s', $wpdb->postmeta, $wpdb->posts, '_elementor_data', '%' . $wpdb->esc_like( 'trp_' ) . '%', 'revision' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.SlowDBQuery.slow_db_query_meta_key,WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- one run of an import; core tables
		$stats = array( 'pages' => 0, 'fields' => 0 );
		foreach ( array_map( 'intval', $ids ) as $id ) {
			$data = json_decode( (string) get_post_meta( $id, '_elementor_data', true ), true );
			if ( ! is_array( $data ) ) {
				continue;
			}
			$copied = 0;
			$data   = self::convert( $data, $copied );
			if ( ! $copied ) {
				continue;
			}
			++$stats['pages'];
			$stats['fields'] += $copied;
			if ( ! $dry_run ) {
				update_post_meta( $id, '_elementor_data', wp_slash( (string) wp_json_encode( $data ) ) );
				delete_post_meta( $id, '_elementor_element_cache' );
			}
		}
		return $stats;
	}
}
