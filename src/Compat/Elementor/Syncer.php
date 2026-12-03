<?php

namespace TarkvaAit\Compat\Elementor;

use TarkvaAit\Language\Registry;
use TarkvaAit\Queue\QueueStore;
use TarkvaAit\Store\FieldRegistry;
use TarkvaAit\Store\Schema;
use TarkvaAit\Store\Text;
use TarkvaAit\Store\TextStore;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- batched ID scans over core and plugin-owned tables (Schema::table()) in background jobs; caching would not help; values always go through $wpdb->prepare().

final class Syncer {
	public const KIND_ELEMENTOR = 1;

	public const SYNC_META = '_tarkva_ait_elementor_sync';

	public function __construct(
		private readonly Registry $registry,
		private readonly TextStore $store,
		private readonly QueueStore $queue,
		private readonly FieldMap $fields,
	) {}

	public function sync_post( int $post_id, bool $force = false ): int {
		$post   = get_post( $post_id );
		$source = $this->registry->source();
		if ( ! $post || ! $source || wp_is_post_revision( $post ) || wp_is_post_autosave( $post ) ) {
			return -1;
		}
		if ( in_array( $post->post_status, array( 'auto-draft', 'trash', 'inherit' ), true ) ) {
			return -1;
		}
		$raw = self::raw_data( $post->ID );
		if ( null === $raw ) {
			if ( '' !== (string) get_post_meta( $post->ID, self::SYNC_META, true ) ) {
				$this->store->set_object_strings( TextStore::OBJ_POST, $post->ID, self::KIND_ELEMENTOR, array() );
				delete_post_meta( $post->ID, self::SYNC_META );
			}
			return -1;
		}
		$queue   = 'publish' === $post->post_status && '' === $post->post_password && ! FieldRegistry::waits_for_page( $post->post_type ) && in_array( $post->post_type, FieldRegistry::post_types(), true );
		$targets = array_keys( $this->registry->targets() );
		$sig     = md5( $this->fields->hash() . '|' . ( $queue ? 1 : 0 ) . '|' . implode( ',', $targets ) . '|' . $source->id . '|' . md5( $raw ) );
		if ( ! $force && get_post_meta( $post->ID, self::SYNC_META, true ) === $sig ) {
			return -1;
		}
		$data = json_decode( $raw, true );
		if ( ! is_array( $data ) ) {
			return -1;
		}

		$walker  = new DataWalker( $this->fields->get() );
		$ids     = array();
		$context = array();
		foreach ( $walker->collect( $data ) as $unit ) {
			if ( DataWalker::KIND_LINK === $unit['kind'] || DataWalker::is_skippable( $unit['text'], $unit['kind'] ) ) {
				continue;
			}
			$format = DataWalker::format_for( $unit['kind'], $unit['text'] );
			$norm   = Text::normalize( $unit['text'], $format );
			if ( ! Text::is_translatable( $norm ) ) {
				continue;
			}
			$sid = $this->store->source_id( $norm, $format, $source->id );
			if ( ! isset( $context[ $sid ] ) ) {
				$ids[]           = $sid;
				$context[ $sid ] = self::job_context( $post, $unit, $format );
			}
		}
		$this->store->set_object_strings( TextStore::OBJ_POST, $post->ID, self::KIND_ELEMENTOR, $ids );

		$queued = 0;
		if ( $queue && $ids && $targets ) {
			$have = $this->existing_translations( $ids );
			foreach ( $ids as $sid ) {
				foreach ( $targets as $lang_id ) {
					if ( ! isset( $have[ $sid . ':' . $lang_id ] ) ) {
						$this->queue->enqueue( $sid, (int) $lang_id, QueueStore::KIND_TEXT, $context[ $sid ]['priority'], $context[ $sid ]['context'] );
						++$queued;
					}
				}
			}
		}
		update_post_meta( $post->ID, self::SYNC_META, $sig );
		return $queued;
	}

	public function forget_post( int $post_id ): void {
		$this->store->set_object_strings( TextStore::OBJ_POST, $post_id, self::KIND_ELEMENTOR, array() );
	}

	/** @return int[] */
	public function builder_post_ids(): array {
		global $wpdb;
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT p.ID FROM %i p JOIN %i m ON m.post_id = p.ID AND m.meta_key = '_elementor_edit_mode' AND m.meta_value = 'builder' WHERE p.post_type <> 'revision' AND p.post_status NOT IN ('auto-draft','trash','inherit') ORDER BY p.ID", $wpdb->posts, $wpdb->postmeta ) );
		return array_map( 'intval', (array) $ids );
	}

	public static function raw_data( int $post_id ): ?string {
		if ( 'builder' !== get_post_meta( $post_id, '_elementor_edit_mode', true ) ) {
			return null;
		}
		$raw = get_post_meta( $post_id, '_elementor_data', true );
		if ( is_array( $raw ) ) {
			$raw = (string) wp_json_encode( $raw );
		}
		return is_string( $raw ) && '' !== $raw && '[]' !== $raw ? $raw : null;
	}

	/**
	 * @param int[] $ids
	 * @return array<string, true>
	 */
	private function existing_translations( array $ids ): array {
		global $wpdb;
		$have = array();
		foreach ( array_chunk( $ids, 500 ) as $chunk ) {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT source_id, lang_id FROM %i WHERE context_id = 0 AND form = 0 AND source_id IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ')', array_merge( array( Schema::table( 'translations' ) ), array_map( 'intval', $chunk ) ) ) );
			foreach ( (array) $rows as $r ) {
				$have[ (int) $r->source_id . ':' . (int) $r->lang_id ] = true;
			}
		}
		return $have;
	}

	/**
	 * @param array{text: string, type: string, setting: string, kind: string, element: string} $unit
	 * @return array{priority: int, context: array<string, mixed>}
	 */
	private static function job_context( \WP_Post $post, array $unit, int $format ): array {
		$setting = (string) preg_replace( '/\.\d+\./', '.', $unit['setting'] );
		$leaf    = (string) preg_replace( '/^.*\./', '', $setting );
		$is_head = (bool) preg_match( '/title|heading|headline/', $leaf ) || 'heading' === $unit['type'];
		$is_btn  = 'button' === $unit['type'] || (bool) preg_match( '/button|cta|link_text/', $leaf );
		[ $item, $priority ] = match ( true ) {
			DataWalker::KIND_VISUAL === $unit['kind']                           => array( 'description', QueueStore::PRIO_LONG ),
			$is_head || $is_btn                                                => array( 'title', QueueStore::PRIO_TITLE ),
			DataWalker::KIND_AREA === $unit['kind'] || Text::FORMAT_HTML === $format => array( 'description', QueueStore::PRIO_SHORT ),
			default                                                            => array( 'ui', QueueStore::PRIO_SHORT ),
		};
		return array(
			'priority' => $priority,
			'context'  => array(
				'type'      => 'elementor',
				'id'        => $post->ID,
				'post_type' => $post->post_type,
				'widget'    => $unit['type'],
				'setting'   => $setting,
				'item'      => $item,
			),
		);
	}
}
