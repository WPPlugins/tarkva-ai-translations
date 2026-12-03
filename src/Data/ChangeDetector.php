<?php

namespace TarkvaAit\Data;

use TarkvaAit\Language\Registry;
use TarkvaAit\Queue\QueueStore;
use TarkvaAit\Store\FieldRegistry;
use TarkvaAit\Store\Text;
use TarkvaAit\Store\TextStore;

defined( 'ABSPATH' ) || exit;

final class ChangeDetector {

	public function __construct(
		private readonly Registry $registry,
		private readonly FieldRegistry $fields,
		private readonly TextStore $store,
		private readonly QueueStore $queue,
	) {}

	public bool $paused = false;

	public function register(): void {
		add_action( 'save_post', array( $this, 'on_save_post' ), 20, 2 );
		add_action( 'attachment_updated', array( $this, 'on_save_post' ), 20, 2 );
		add_action( 'add_attachment', array( $this, 'on_save_post' ), 20, 1 );
		add_action( 'updated_post_meta', array( $this, 'on_meta' ), 20, 3 );
		add_action( 'added_post_meta', array( $this, 'on_meta' ), 20, 3 );
		add_action( 'deleted_post', array( $this, 'on_delete_post' ), 20, 1 );
		add_action( 'created_term', array( $this, 'on_save_term' ), 20, 3 );
		add_action( 'edited_term', array( $this, 'on_save_term' ), 20, 3 );
		add_action( 'delete_term', array( $this, 'on_delete_term' ), 20, 1 );
	}

	/** @param mixed ...$rest */
	public function on_save_post( mixed $post_id, mixed ...$rest ): void {
		if ( $this->paused ) {
			return;
		}
		$post = get_post( (int) $post_id );
		if ( $post && ! wp_is_post_revision( $post ) && ! wp_is_post_autosave( $post ) ) {
			$this->sync_post( $post );
		}
	}

	/** @param mixed ...$rest */
	public function on_meta( mixed $meta_id, mixed $post_id = 0, mixed $key = '', mixed ...$rest ): void {
		if ( ! is_string( $key ) || ( '_wp_attachment_image_alt' !== $key && ! $this->is_registered_meta( $key ) ) ) {
			return;
		}
		$post = get_post( (int) $post_id );
		if ( $post ) {
			$this->sync_post( $post );
		}
	}

	public function on_delete_post( mixed $post_id ): void {
		$this->store->unlink_object( TextStore::OBJ_POST, (int) $post_id );
	}

	/** @param mixed ...$rest */
	public function on_save_term( mixed $term_id, mixed $tt_id = 0, mixed $taxonomy = '', mixed ...$rest ): void {
		if ( $this->paused ) {
			return;
		}
		$term = get_term( (int) $term_id );
		if ( $term instanceof \WP_Term ) {
			$this->sync_term( $term );
		}
	}

	public function on_delete_term( mixed $term_id ): void {
		$this->store->unlink_object( TextStore::OBJ_TERM, (int) $term_id );
	}

	/** @return int */
	public function sync_post( \WP_Post $post ): int {
		$source = $this->registry->source();
		if ( $source && \TarkvaAit\Plugin::instance()->context()->is_translating() ) {
			return \TarkvaAit\Plugin::instance()->context()->with_data_language( $source, fn() => $this->sync_post( $post ) );
		}
		$source = $this->registry->source();
		if ( ! $source || ! in_array( $post->post_type, FieldRegistry::post_types(), true ) || in_array( $post->post_status, array( 'auto-draft', 'trash', 'inherit' ), true ) && 'attachment' !== $post->post_type ) {
			return 0;
		}
		$queue  = ( 'publish' === $post->post_status || 'attachment' === $post->post_type ) && '' === $post->post_password && ! FieldRegistry::waits_for_page( $post->post_type );
		$queued = 0;
		$fields = (array) apply_filters( 'tarkva_ait_post_fields_for_post', FieldRegistry::post_fields( $post->post_type ), $post );
		$held = (array) apply_filters( 'tarkva_ait_fields_held', array(), $post );
		foreach ( FieldRegistry::post_fields( $post->post_type ) as $name => $format ) {
			if ( ! isset( $fields[ $name ] ) ) {
				$this->store->unlink( TextStore::OBJ_POST, $post->ID, $this->fields->id( TextStore::OBJ_POST, $name, $format ) );
			}
		}
		foreach ( $fields as $name => $format ) {
			$value = str_starts_with( $name, 'meta:' ) ? get_post_meta( $post->ID, substr( $name, 5 ), true ) : ( $post->$name ?? '' );
			$prio  = 'post_title' === $name ? QueueStore::PRIO_TITLE : ( 'post_content' === $name ? QueueStore::PRIO_LONG : QueueStore::PRIO_SHORT );
			$queued += $this->sync_field(
				TextStore::OBJ_POST,
				$post->ID,
				$name,
				$format,
				is_string( $value ) ? $value : '',
				$queue && ! in_array( $name, $held, true ),
				$prio,
				array( 'type' => 'post', 'id' => $post->ID, 'post_type' => $post->post_type, 'field' => $name )
			);
		}
		return $queued;
	}

	public function sync_term( \WP_Term $term ): int {
		$source = $this->registry->source();
		if ( $source && \TarkvaAit\Plugin::instance()->context()->is_translating() ) {
			return \TarkvaAit\Plugin::instance()->context()->with_data_language(
				$source,
				function () use ( $term ): int {
					$fresh = get_term( $term->term_id );
					return $fresh instanceof \WP_Term ? $this->sync_term( $fresh ) : 0;
				}
			);
		}
		if ( ! $this->registry->source() || ! in_array( $term->taxonomy, FieldRegistry::taxonomies(), true ) ) {
			return 0;
		}
		$queued = 0;
		if ( ! isset( FieldRegistry::term_fields( $term->taxonomy )['name'] ) ) {
			$this->store->unlink( TextStore::OBJ_TERM, $term->term_id, $this->fields->id( TextStore::OBJ_TERM, 'name', Text::FORMAT_PLAIN ) );
		}
		$fields = (array) apply_filters( 'tarkva_ait_term_fields_for_term', FieldRegistry::term_fields( $term->taxonomy ), $term );
		$held = (array) apply_filters( 'tarkva_ait_fields_held', array(), $term );
		foreach ( FieldRegistry::term_fields( $term->taxonomy ) as $name => $format ) {
			if ( ! isset( $fields[ $name ] ) ) {
				$this->store->unlink( TextStore::OBJ_TERM, $term->term_id, $this->fields->id( TextStore::OBJ_TERM, $name, $format ) );
			}
		}
		foreach ( $fields as $name => $format ) {
			$value   = str_starts_with( $name, 'meta:' ) ? get_term_meta( $term->term_id, substr( $name, 5 ), true ) : ( $term->$name ?? '' );
			$queued += $this->sync_field(
				TextStore::OBJ_TERM,
				$term->term_id,
				$name,
				$format,
				is_string( $value ) ? $value : '',
				$term->count > 0 && ! in_array( $name, $held, true ),
				'name' === $name ? QueueStore::PRIO_TITLE : QueueStore::PRIO_SHORT,
				array( 'type' => 'term', 'id' => $term->term_id, 'taxonomy' => $term->taxonomy, 'field' => $name )
			);
		}
		return $queued;
	}

	private function sync_field( int $object_type, int $object_id, string $name, int $format, string $value, bool $queue, int $priority, array $context ): int {
		$field_id = $this->fields->id( $object_type, $name, $format );
		$norm     = Text::normalize( $value, $format );
		$setting = str_starts_with( $name, 'meta:' ) && preg_match( '/^[a-z0-9_.#\-]*$/', $norm );
		if ( $setting || ! Text::is_translatable( $norm ) ) {
			$this->store->unlink( $object_type, $object_id, $field_id );
			return 0;
		}
		$source_id = $this->store->source_id( $norm, $format, $this->registry->source()->id );
		$previous  = $this->store->link( $object_type, $object_id, $field_id, $source_id );
		$retranslate = array();
		if ( $previous && $previous !== $source_id ) {
			foreach ( $this->registry->targets() as $lang ) {
				$old = $this->store->translation( $previous, $lang->id );
				if ( $old && ! $this->store->translation( $source_id, $lang->id ) ) {
					$this->store->save_translation( $source_id, $lang->id, (string) $old->text, \TarkvaAit\Store\Status::REVIEW, 'carried-over' );
					if ( \TarkvaAit\Store\Status::MACHINE === (int) $old->status ) {
						$retranslate[ $lang->id ] = true;
					}
				}
			}
		}
		if ( ! $queue ) {
			return 0;
		}
		$queued = 0;
		foreach ( $this->registry->targets() as $lang ) {
			if ( isset( $retranslate[ $lang->id ] ) || ! $this->store->translation( $source_id, $lang->id ) ) {
				$this->queue->enqueue( $source_id, $lang->id, QueueStore::KIND_TEXT, $priority, $context );
				++$queued;
			}
		}
		return $queued;
	}

	private function is_registered_meta( string $key ): bool {
		return null !== $this->fields->find( TextStore::OBJ_POST, 'meta:' . $key );
	}
}
