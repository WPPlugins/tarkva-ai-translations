<?php

namespace TarkvaAit\Import\TranslatePress;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- the importer reads the source plugin's tables (no API exists for them) and writes plugin-owned tables (Schema::table()); values always go through $wpdb->prepare().

final class MarkerScan {

	/** @return array<int, array{table:string, column:string, rows:int, examples:string[]}> */
	public static function scan( int $examples = 5 ): array {
		global $wpdb;
		$p       = $wpdb->prefix;
		$targets = array(
			array( $wpdb->posts, 'post_content', 'ID' ),
			array( $wpdb->posts, 'post_title', 'ID' ),
			array( $wpdb->posts, 'post_excerpt', 'ID' ),
			array( $wpdb->postmeta, 'meta_value', 'meta_id' ),
			array( $wpdb->options, 'option_value', 'option_name' ),
			array( $wpdb->comments, 'comment_content', 'comment_ID' ),
			array( $wpdb->termmeta, 'meta_value', 'meta_id' ),
			array( $wpdb->usermeta, 'meta_value', 'umeta_id' ),
			array( $p . 'woocommerce_order_items', 'order_item_name', 'order_item_id' ),
			array( $p . 'woocommerce_order_itemmeta', 'meta_value', 'meta_id' ),
			array( $p . 'wc_orders_meta', 'meta_value', 'id' ),
			array( $p . 'wc_orders', 'customer_note', 'id' ),
		);
		$like1 = '%' . $wpdb->esc_like( '#!trpst#' ) . '%';
		$like2 = '%' . $wpdb->esc_like( '#!trpen#' ) . '%';
		$out   = array();
		foreach ( $targets as [ $table, $column, $id ] ) {
			if ( ! $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) {
				continue;
			}
			$n = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE %i LIKE %s OR %i LIKE %s', $table, $column, $like1, $column, $like2 ) );
			if ( ! $n ) {
				continue;
			}
			$ids   = (array) $wpdb->get_col( $wpdb->prepare( 'SELECT %i FROM %i WHERE %i LIKE %s OR %i LIKE %s LIMIT %d', $id, $table, $column, $like1, $column, $like2, $examples ) );
			$out[] = array(
				'table'    => $table,
				'column'   => $column,
				'rows'     => $n,
				'examples' => array_map( 'strval', $ids ),
			);
		}
		return $out;
	}
}
