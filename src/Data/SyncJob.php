<?php

namespace TarkvaAit\Data;

use TarkvaAit\Core\Module;
use TarkvaAit\Plugin;
use TarkvaAit\Store\FieldRegistry;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- batched ID scans over core and plugin-owned tables (Schema::table()) in background jobs; caching would not help; values always go through $wpdb->prepare().

final class SyncJob implements Module {

	public const HOOK   = 'tarkva_ait_sync_all';

	public const CATCHUP = 'tarkva_ait_sync_changed';

	private const CATCHUP_MARK = 'tarkva_ait_sync_changed_mark';
	private const STATE = 'tarkva_ait_sync_state';
	private const BATCH = 200;

	private Plugin $plugin;

	public function register( Plugin $plugin ): void {
		$this->plugin = $plugin;
		add_action( self::HOOK, array( $this, 'run_batch' ) );
		add_action( 'tarkva_ait_language_added', array( $this, 'start' ) );
		add_action( self::CATCHUP, array( $this, 'catch_up' ) );
		\TarkvaAit\Queue\Importance::register();
		if ( $plugin->registry()->is_configured() && ! wp_next_scheduled( self::CATCHUP ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', self::CATCHUP );
		}
	}

	public function start(): void {
		update_option( self::STATE, array( 'phase' => 'posts', 'after' => 0 ), false );
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_single_event( time() + 5, self::HOOK );
		}
	}

	public function catch_up(): void {
		global $wpdb;
		if ( ! $this->plugin->registry()->is_configured() || get_option( self::STATE ) ) {
			return;
		}
		$stored = (string) get_option( self::CATCHUP_MARK, '' );
		if ( '' === $stored ) {
			update_option( self::CATCHUP_MARK, current_time( 'mysql', true ) . '|0', false );
			return;
		}
		[ $mark, $mark_id ] = array_pad( explode( '|', $stored ), 2, '0' );
		$types = FieldRegistry::post_types();
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_modified_gmt FROM %i WHERE ( post_modified_gmt > %s OR ( post_modified_gmt = %s AND ID > %d ) ) AND post_type IN (" . implode( ',', array_fill( 0, count( $types ), '%s' ) ) . ") AND post_status IN ('publish','future','private','inherit') ORDER BY post_modified_gmt, ID LIMIT 500", array_merge( array( $wpdb->posts, $mark, $mark, (int) $mark_id ), $types ) ) ); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- a list of %s placeholders
		$cd    = $this->plugin->get( 'change_detector' );
		foreach ( (array) $rows as $r ) {
			$post = get_post( (int) $r->ID );
			if ( $post ) {
				$cd->sync_post( $post );
				do_action( 'tarkva_ait_post_changed', (int) $post->ID );
			}
			$mark    = (string) $r->post_modified_gmt;
			$mark_id = (string) $r->ID;
		}
		update_option( self::CATCHUP_MARK, $mark . '|' . $mark_id, false );
	}

	public function run_batch(): void {
		if ( ! $this->plugin->registry()->is_configured() ) {
			return;
		}
		global $wpdb;
		$state = (array) get_option( self::STATE, array( 'phase' => 'posts', 'after' => 0 ) );
		$cd    = $this->plugin->get( 'change_detector' );
		if ( 'posts' === ( $state['phase'] ?? 'posts' ) ) {
			$types = FieldRegistry::post_types();
			$ids   = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM %i WHERE ID > %d AND post_type IN (" . implode( ',', array_fill( 0, count( $types ), '%s' ) ) . ") AND post_status IN ('publish','future','private','inherit') ORDER BY ID LIMIT %d", array_merge( array( $wpdb->posts, (int) $state['after'] ), $types, array( self::BATCH ) ) ) );
			foreach ( $ids as $id ) {
				$post = get_post( (int) $id );
				if ( $post ) {
					$cd->sync_post( $post );
				}
			}
			$state = $ids ? array( 'phase' => 'posts', 'after' => (int) end( $ids ) ) : array( 'phase' => 'terms', 'after' => 0 );
		} else {
			$taxes = FieldRegistry::taxonomies();
			$ids   = $wpdb->get_col( $wpdb->prepare( 'SELECT t.term_id FROM %i t JOIN %i tt ON tt.term_id = t.term_id WHERE t.term_id > %d AND tt.taxonomy IN (' . implode( ',', array_fill( 0, count( $taxes ), '%s' ) ) . ') ORDER BY t.term_id LIMIT %d', array_merge( array( $wpdb->terms, $wpdb->term_taxonomy, (int) $state['after'] ), $taxes, array( self::BATCH ) ) ) );
			foreach ( $ids as $id ) {
				$term = get_term( (int) $id );
				if ( $term instanceof \WP_Term ) {
					$cd->sync_term( $term );
				}
			}
			if ( ! $ids ) {
				update_option( 'tarkva_ait_term_link_count', (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(DISTINCT object_id) FROM %i WHERE object_type = %d', \TarkvaAit\Store\Schema::table( 'object_fields' ), \TarkvaAit\Store\TextStore::OBJ_TERM ) ), true );
				delete_option( self::STATE );
				do_action( 'tarkva_ait_sync_finished' );
				return;
			}
			$state = array( 'phase' => 'terms', 'after' => (int) end( $ids ) );
		}
		update_option( self::STATE, $state, false );
		wp_schedule_single_event( time() + 1, self::HOOK );
	}
}
