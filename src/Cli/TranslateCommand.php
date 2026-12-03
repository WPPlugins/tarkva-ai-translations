<?php

namespace TarkvaAit\Cli;

use WP_CLI;
use TarkvaAit\Plugin;
use TarkvaAit\Store\Status;
use TarkvaAit\Store\TextStore;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- plugin-owned tables (Schema::table()); values always go through $wpdb->prepare().

final class TranslateCommand {

	public function __construct( private readonly Plugin $plugin ) {}

	public function sync( array $args, array $assoc ): void {
		/** @var \TarkvaAit\Data\ChangeDetector $cd */
		$cd     = $this->plugin->get( 'change_detector' );
		$batch  = max( 1, (int) ( $assoc['batch'] ?? 200 ) );
		$queued = 0;
		$posts  = 0;
		$types  = \TarkvaAit\Store\FieldRegistry::post_types();
		$page   = 1;
		do {
			$ids = get_posts( array( 'post_type' => $types, 'post_status' => array( 'publish', 'future', 'private', 'inherit' ), 'fields' => 'ids', 'posts_per_page' => $batch, 'paged' => $page, 'orderby' => 'ID', 'order' => 'ASC' ) );
			foreach ( $ids as $id ) {
				$queued += $cd->sync_post( get_post( $id ) );
				++$posts;
			}
			++$page;
			wp_cache_flush_runtime();
		} while ( count( $ids ) === $batch );

		$terms = 0;
		foreach ( \TarkvaAit\Store\FieldRegistry::taxonomies() as $tax ) {
			foreach ( get_terms( array( 'taxonomy' => $tax, 'hide_empty' => false ) ) as $term ) {
				$queued += $cd->sync_term( $term );
				++$terms;
			}
		}
		do_action( 'tarkva_ait_sync_finished' );
		update_option( 'tarkva_ait_term_link_count', $terms, true );
		WP_CLI::success( "Synced $posts posts and $terms terms; $queued jobs queued." );
	}

	public function prune( array $args, array $assoc ): void {
		$stats = ( new \TarkvaAit\Data\Maintenance() )->run( isset( $assoc['dry-run'] ) );
		foreach ( $stats as $k => $n ) {
			WP_CLI::log( sprintf( '%-18s %d', $k, $n ) );
		}
		WP_CLI::success( isset( $assoc['dry-run'] ) ? 'Dry run: nothing removed.' : 'Done.' );
	}

	public function set( array $args, array $assoc ): void {
		[ $type, $id, $field, $locale, $text ] = $args;
		$lang   = $this->plugin->registry()->by_locale( $locale ) ?? WP_CLI::error( "Not configured: $locale" );
		$otype  = 'term' === $type ? TextStore::OBJ_TERM : TextStore::OBJ_POST;
		$row    = $this->plugin->get( 'fields' )->find( $otype, $field ) ?? WP_CLI::error( "Unknown field $field (run wp tarkva-ait sync first)." );
		$source = $this->linked_source( $otype, (int) $id, (int) $row->id ) ?: WP_CLI::error( 'This field has no source text (empty or not synced).' );
		$status = array( 'human' => Status::HUMAN, 'locked' => Status::LOCKED, 'machine' => Status::MACHINE )[ $assoc['status'] ?? 'human' ] ?? Status::HUMAN;
		$this->plugin->get( 'text_store' )->save_translation( $source, $lang->id, $text, $status, 'manual' );
		WP_CLI::success( "Saved $type $id $field [$locale]." );
	}

	public function get( array $args ): void {
		global $wpdb;
		[ $type, $id ] = $args;
		$otype = 'term' === $type ? TextStore::OBJ_TERM : TextStore::OBJ_POST;
		$t     = fn( $n ) => \TarkvaAit\Store\Schema::table( $n );
		$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT fl.name field, l.locale, LEFT(s.text, 60) source, LEFT(tr.text, 60) translation, tr.status FROM %i f JOIN %i fl ON fl.id = f.field_id JOIN %i s ON s.id = f.source_id LEFT JOIN %i tr ON tr.source_id = s.id LEFT JOIN %i l ON l.id = tr.lang_id WHERE f.object_type = %d AND f.object_id = %d ORDER BY fl.name, l.locale', $t( 'object_fields' ), $t( 'fields' ), $t( 'sources' ), $t( 'translations' ), $t( 'languages' ), $otype, (int) $id ), ARRAY_A );
		WP_CLI\Utils\format_items( 'table', $rows, array( 'field', 'locale', 'source', 'translation', 'status' ) );
	}

	private function linked_source( int $type, int $id, int $field_id ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT source_id FROM %i WHERE object_type = %d AND object_id = %d AND field_id = %d', \TarkvaAit\Store\Schema::table( 'object_fields' ), $type, $id, $field_id ) );
	}
}
