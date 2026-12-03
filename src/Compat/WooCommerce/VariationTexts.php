<?php

namespace TarkvaAit\Compat\WooCommerce;

use TarkvaAit\Plugin;
use TarkvaAit\Queue\QueueStore;
use TarkvaAit\Store\Schema;
use TarkvaAit\Store\TextStore;

defined( 'ABSPATH' ) || exit;

final class VariationTexts {

	public const FIELD = 'meta:_variation_description';

	/** @var array<int, int> */
	private array $shown = array();

	public function __construct( private readonly Plugin $plugin ) {}

	public function register(): void {
		add_filter( 'tarkva_ait_fields_held', array( $this, 'held' ), 10, 2 );
		add_filter( 'woocommerce_available_variation', array( $this, 'seen' ), PHP_INT_MAX, 3 );
		add_filter( 'woocommerce_product_variation_get_description', array( $this, 'in_feed' ), PHP_INT_MAX, 2 );
		add_action( 'shutdown', array( $this, 'queue_seen' ), 5 );
	}

	/**
	 * @param mixed $names
	 * @param mixed $object
	 */
	public function held( mixed $names, mixed $object = null ): mixed {
		if ( $object instanceof \WP_Post && 'product_variation' === $object->post_type ) {
			return array_merge( (array) $names, array( self::FIELD ) );
		}
		return $names;
	}

	public function seen( mixed $data, mixed $product = null, mixed $variation = null ): mixed {
		if ( ! is_array( $data ) || empty( $data['variation_id'] ) || ( is_admin() && ! wp_doing_ajax() ) || ! $variation instanceof \WC_Product ) {
			return $data;
		}
		$text = self::plain( (string) $variation->get_description() );
		if ( '' === $text ) {
			return $data;
		}
		$probe = mb_substr( $text, 0, 80 );
		foreach ( $data as $value ) {
			if ( is_string( $value ) && str_contains( self::plain( $value ), $probe ) ) {
				$this->shown[ (int) $data['variation_id'] ] = 0;
				break;
			}
		}
		return $data;
	}

	private static function plain( string $html ): string {
		return trim( (string) preg_replace( '/\s+/u', ' ', html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
	}

	public function in_feed( mixed $text, mixed $variation = null ): mixed {
		if ( \TarkvaAit\Compat\ProductFeeds\FeedTexts::building() && $variation instanceof \WC_Product && is_string( $text ) && '' !== trim( wp_strip_all_tags( $text ) ) ) {
			$lang = $this->plugin->context()->current();
			if ( $lang && ! $lang->is_source() && ! isset( $this->shown[ $variation->get_id() ] ) ) {
				$this->shown[ $variation->get_id() ] = $lang->id;
			}
		}
		return $text;
	}

	public function queue_seen(): void {
		$ids  = array();
		$only = $this->shown;
		foreach ( $this->shown as $id => $lang_id ) {
			if ( wp_cache_add( 'variation_seen:' . $id . ':' . $lang_id, 1, 'tarkva_ait', HOUR_IN_SECONDS ) ) {
				$ids[] = (int) $id;
			}
		}
		$this->shown = array();
		$field       = $this->plugin->get( 'fields' )->find( TextStore::OBJ_POST, self::FIELD );
		$langs       = $this->plugin->registry()->targets();
		if ( ! $ids || ! $field || ! $langs ) {
			return;
		}
		global $wpdb;
		$links = $wpdb->get_results( $wpdb->prepare( 'SELECT object_id, source_id FROM %i WHERE object_type = %d AND field_id = %d AND object_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( Schema::table( 'object_fields' ), TextStore::OBJ_POST, (int) $field->id ), $ids ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- a list of %d placeholders
		if ( ! $links ) {
			return;
		}
		$sources = array_map( static fn( $r ): int => (int) $r->source_id, $links );
		$have    = array();
		$rows    = $wpdb->get_results( $wpdb->prepare( 'SELECT source_id, lang_id FROM %i WHERE context_id = 0 AND form = 0 AND source_id IN (' . implode( ',', array_fill( 0, count( $sources ), '%d' ) ) . ') UNION SELECT source_id, lang_id FROM %i WHERE state IN (0, 1) AND source_id IN (' . implode( ',', array_fill( 0, count( $sources ), '%d' ) ) . ')', array_merge( array( Schema::table( 'translations' ) ), $sources, array( Schema::table( 'queue' ) ), $sources ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- lists of %d placeholders
		foreach ( $rows as $r ) {
			$have[ (int) $r->source_id . ':' . (int) $r->lang_id ] = true;
		}
		$queue = $this->plugin->get( 'queue' );
		foreach ( $links as $link ) {
			foreach ( $langs as $lang ) {
				$for = (int) ( $only[ (int) $link->object_id ] ?? 0 );
				if ( ( 0 === $for || $for === $lang->id ) && ! isset( $have[ (int) $link->source_id . ':' . $lang->id ] ) ) {
					$queue->enqueue( (int) $link->source_id, $lang->id, QueueStore::KIND_TEXT, QueueStore::PRIO_SHORT, array( 'type' => 'post', 'id' => (int) $link->object_id, 'post_type' => 'product_variation', 'field' => self::FIELD ) );
				}
			}
		}
	}
}
