<?php

namespace TarkvaAit\Compat\ProductFeeds;

use TarkvaAit\Language\Language;
use TarkvaAit\Plugin;
use TarkvaAit\Queue\QueueStore;
use TarkvaAit\Store\Schema;
use TarkvaAit\Store\TextStore;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- plugin-owned tables; values go through $wpdb->prepare().

final class FeedQueue {

	private const LIMIT = 5000;

	private const WAIT = 'tarkva_ait_feed_queue_';

	public static function missing( Plugin $plugin, Language $lang ): int {
		$source = $plugin->registry()->source();
		if ( $lang->is_source() || ! $source || get_transient( self::WAIT . $lang->id ) ) {
			return 0;
		}
		set_transient( self::WAIT . $lang->id, 1, HOUR_IN_SECONDS );
		return (int) $plugin->context()->with( $source, static fn(): int => self::add( $plugin, $lang ) );
	}

	private static function add( Plugin $plugin, Language $lang ): int {
		global $wpdb;
		$queue  = $plugin->get( 'queue' );
		$fields = $plugin->get( 'fields' );
		$count  = 0;
		foreach ( self::rows( $plugin, $lang ) as $row ) {
			$type  = TextStore::OBJ_POST === (int) $row->object_type ? 'post' : 'term';
			$field = $fields->by_id( (int) $row->field_id );
			$queue->enqueue(
				(int) $row->source_id,
				$lang->id,
				QueueStore::KIND_TEXT,
				QueueStore::PRIO_SHORT,
				array( 'type' => $type, 'id' => (int) $row->object_id, 'field' => $field ? (string) $field->name : '' )
			);
			++$count;
		}
		return $count;
	}

	/** @return object[] */
	private static function rows( Plugin $plugin, Language $lang ): array {
		global $wpdb;
		$fields = $plugin->get( 'fields' );
		$posts  = array_filter( array_map( static fn( string $n ): ?object => $fields->find( TextStore::OBJ_POST, $n ), array( 'post_title', 'post_content', 'post_excerpt' ) ) );
		$terms  = array_filter( array_map( static fn( string $n ): ?object => $fields->find( TextStore::OBJ_TERM, $n ), array( 'name', 'description' ) ) );
		$out    = array();
		$t      = static fn( string $n ): string => Schema::table( $n );
		if ( $posts ) {
			$ids = array_values( array_map( static fn( object $f ): int => (int) $f->id, $posts ) );
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- a list of %d placeholders
			$out = (array) $wpdb->get_results( $wpdb->prepare( "SELECT f.source_id, f.object_type, f.object_id, f.field_id FROM %i f JOIN %i p ON p.ID = f.object_id AND p.post_type IN ('product', 'product_variation') AND p.post_status = 'publish' LEFT JOIN %i x ON x.source_id = f.source_id AND x.lang_id = %d AND x.context_id = 0 AND x.form = 0 LEFT JOIN %i q ON q.source_id = f.source_id AND q.lang_id = %d WHERE f.object_type = %d AND f.field_id IN (" . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') AND x.source_id IS NULL AND q.id IS NULL LIMIT %d', array_merge( array( $t( 'object_fields' ), $wpdb->posts, $t( 'translations' ), $lang->id, $t( 'queue' ), $lang->id, TextStore::OBJ_POST ), $ids, array( self::LIMIT ) ) ) );
		}
		$taxonomies = function_exists( 'wc_get_product' ) ? array_values( array_diff( get_object_taxonomies( 'product' ), array( 'product_type', 'product_visibility', 'product_shipping_class' ) ) ) : array();
		if ( $terms && $taxonomies ) {
			$ids = array_values( array_map( static fn( object $f ): int => (int) $f->id, $terms ) );
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- lists of %s and %d placeholders
			$more = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT f.source_id, f.object_type, f.object_id, f.field_id FROM %i f JOIN %i tt ON tt.term_id = f.object_id AND tt.taxonomy IN (' . implode( ',', array_fill( 0, count( $taxonomies ), '%s' ) ) . ') LEFT JOIN %i x ON x.source_id = f.source_id AND x.lang_id = %d AND x.context_id = 0 AND x.form = 0 LEFT JOIN %i q ON q.source_id = f.source_id AND q.lang_id = %d WHERE f.object_type = %d AND f.field_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') AND x.source_id IS NULL AND q.id IS NULL LIMIT %d', array_merge( array( $t( 'object_fields' ), $wpdb->term_taxonomy ), $taxonomies, array( $t( 'translations' ), $lang->id, $t( 'queue' ), $lang->id, TextStore::OBJ_TERM ), $ids, array( self::LIMIT ) ) ) );
			$out  = array_merge( $out, $more );
		}
		return $out;
	}
}
