<?php

namespace TarkvaAit\Core;

use TarkvaAit\Store\Schema;

defined( 'ABSPATH' ) || exit;

final class Lifecycle {

	public const OPTION_DELETE_DATA = 'tarkva_ait_delete_data_on_uninstall';

	public static function activate(): void {
		Schema::install();
	}

	public static function deactivate(): void {
		foreach ( array( 'weekly_maintenance', 'sync_all', 'sync_changed', 'drop_junk_jobs', 'elementor_sync_all', 'capture', 'capture_seed', 'capture_second', 'capture_walk', 'cache_warm', 'feed_copies', 'importance_boost', 'glossary_keep', 'glossary_keep_all', 'import_background', 'export_background', 'export_background_end', 'package_background', 'aioseo_walk' ) as $hook ) {
			wp_unschedule_hook( 'tarkva_ait_' . $hook );
		}
		flush_rewrite_rules( false );
	}

	public static function uninstall(): void {
		if ( is_multisite() ) {
			foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $site_id ) {
				switch_to_blog( (int) $site_id );
				self::uninstall_site();
				restore_current_blog();
			}
			return;
		}
		self::uninstall_site();
	}

	private static function uninstall_site(): void {
		delete_option( \TarkvaAit\Pipeline\Engine\EngineSettings::OPTION );
		if ( ! get_option( self::OPTION_DELETE_DATA ) ) {
			return;
		}
		global $wpdb;
		Schema::drop_all();
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE ( option_name LIKE %s AND option_name NOT LIKE %s ) OR option_name LIKE %s OR option_name LIKE %s', $wpdb->options, $wpdb->esc_like( 'tarkva_ait_' ) . '%', $wpdb->esc_like( 'tarkva_ait_pro_' ) . '%', $wpdb->esc_like( '_transient_tarkva_ait_' ) . '%', $wpdb->esc_like( '_transient_timeout_tarkva_ait_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- uninstall: removes this plugin's own options
		foreach ( array( '_tarkva_ait_feed_language', '_tarkva_ait_feed_stamp', '_tarkva_ait_elementor_sync', '_tarkva_ait_lang' ) as $key ) {
			delete_post_meta_by_key( $key );
		}
		delete_metadata( 'user', 0, '_tarkva_ait_lang', '', true );
		$uploads = wp_upload_dir( null, false )['basedir'];
		foreach ( array( 'tarkva-ai-translations', 'tarkva-ait-flags', 'tarkva-ait-exports', 'tarkva-ait-feeds' ) as $folder ) {
			if ( is_dir( $uploads . '/' . $folder ) ) {
				require_once ABSPATH . 'wp-admin/includes/file.php';
				global $wp_filesystem;
				if ( WP_Filesystem() && $wp_filesystem ) {
					$wp_filesystem->delete( $uploads . '/' . $folder, true );
				}
			}
		}
		$orders_meta = $wpdb->prefix . 'wc_orders_meta';
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $orders_meta ) ) ) === $orders_meta ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- uninstall: checks whether the WooCommerce order meta table exists
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE meta_key = %s', $orders_meta, '_tarkva_ait_lang' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- WooCommerce HPOS order meta; no API deletes a key across all orders.
		}
		if ( function_exists( 'wp_cache_supports' ) && wp_cache_supports( 'flush_group' ) ) {
			wp_cache_flush_group( 'tarkva_ait' );
			wp_cache_flush_group( \TarkvaAit\Store\Cache::GROUP );
		}
	}
}
