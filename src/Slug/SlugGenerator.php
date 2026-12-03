<?php

namespace TarkvaAit\Slug;

use TarkvaAit\Language\Registry;
use TarkvaAit\Queue\QueueStore;
use TarkvaAit\Store\FieldRegistry;
use TarkvaAit\Store\Schema;
use TarkvaAit\Store\Status;
use TarkvaAit\Store\TextStore;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- plugin-owned tables (Schema::table()); values always go through $wpdb->prepare().

final class SlugGenerator {

	private const MARKED = 'tarkva_ait_slug_regenerate';

	/** @var array<string, true>|null */
	private ?array $marked = null;

	public function __construct(
		private readonly Registry $registry,
		private readonly SlugStore $slugs,
		private readonly FieldRegistry $fields,
		private readonly QueueStore $queue,
	) {}

	public function register(): void {
		add_action( 'tarkva_ait_translation_saved', array( $this, 'on_translation_saved' ), 10, 5 );
		add_action( 'tarkva_ait_object_linked', array( $this, 'fill_missing' ), 20, 2 );
		add_action( 'tarkva_ait_sync_finished', array( $this, 'fill_missing' ), 25, 0 );
		add_action( 'tarkva_ait_capture_seed', array( $this, 'fill_missing' ), 5, 0 );
		add_action( 'tarkva_ait_import_finished', array( $this, 'fill_missing' ), 30, 0 );
	}

	/** @param mixed ...$rest */
	public function on_translation_saved( mixed $source_id, mixed $lang_id, mixed $status = 0, mixed $context_id = 0, mixed $form = 0, mixed ...$rest ): void {
		if ( (int) $context_id || (int) $form || \TarkvaAit\Import\ImportManager::running() ) {
			return;
		}
		$lang = $this->registry->by_id( (int) $lang_id );
		if ( ! $lang || $lang->is_source() || 'keep' === $lang->setting( 'slug_policy' ) ) {
			return;
		}
		$title_field = $this->fields->find( TextStore::OBJ_POST, 'post_title' );
		$name_field  = $this->fields->find( TextStore::OBJ_TERM, 'name' );
		foreach ( $this->objects_with_title_source( (int) $source_id ) as [ $type, $id, $field_id ] ) {
			if ( isset( $this->marked()[ "$type:$id:{$lang->id}" ] ) && Status::IMPORTED !== (int) $status ) {
				$this->regenerate( $type, $id, (int) $source_id, $lang->id );
				continue;
			}
			if ( TextStore::OBJ_POST === $type && $title_field && (int) $title_field->id === $field_id ) {
				$this->for_post( $id, (int) $source_id, $lang->id );
			} elseif ( TextStore::OBJ_TERM === $type && $name_field && (int) $name_field->id === $field_id ) {
				$this->for_term( $id, (int) $source_id, $lang->id );
			}
		}
	}

	public function fill_missing( mixed $type = 0, mixed $id = 0 ): void {
		global $wpdb;
		$title = $this->fields->find( TextStore::OBJ_POST, 'post_title' );
		$name  = $this->fields->find( TextStore::OBJ_TERM, 'name' );
		if ( ! $title || ! $name ) {
			return;
		}
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT f.object_type, f.object_id, f.source_id, t.lang_id FROM %i f JOIN %i t ON t.source_id = f.source_id AND t.context_id = 0 AND t.form = 0 LEFT JOIN %i s ON s.object_type = f.object_type AND s.object_id = f.object_id AND s.lang_id = t.lang_id WHERE s.id IS NULL AND f.field_id IN (%d, %d) AND ( %d = 0 OR ( f.object_type = %d AND f.object_id = %d ) ) LIMIT 5000', Schema::table( 'object_fields' ), Schema::table( 'translations' ), Schema::table( 'slugs' ), (int) $title->id, (int) $name->id, (int) $id, (int) $type, (int) $id ) );
		foreach ( (array) $rows as $row ) {
			$lang = $this->registry->by_id( (int) $row->lang_id );
			if ( ! $lang || $lang->is_source() || 'keep' === $lang->setting( 'slug_policy' ) ) {
				continue;
			}
			if ( TextStore::OBJ_POST === (int) $row->object_type ) {
				$this->for_post( (int) $row->object_id, (int) $row->source_id, $lang->id );
			} else {
				$this->for_term( (int) $row->object_id, (int) $row->source_id, $lang->id );
			}
		}
	}

	public function for_post( int $post_id, int $source_id, int $lang_id ): void {
		$post = get_post( $post_id );
		if ( ! $post || in_array( $post->post_type, array( 'nav_menu_item', 'wp_block', 'attachment' ), true ) || ! is_post_type_viewable( $post->post_type ) ) {
			return;
		}
		if ( $this->slugs->get( SlugStore::TYPE_POST, $post_id, $lang_id ) ) {
			return;
		}
		$slug = $this->make( (int) $source_id, $lang_id );
		if ( $slug && ! $this->slugs->save( SlugStore::TYPE_POST, $post_id, $lang_id, SlugStore::post_namespace( $post->post_type ), $slug, SlugStore::STATUS_AUTO, (int) $post->post_parent ) ) {
			$this->report_collision( $source_id, $lang_id, "Slug \"{$slug}\" already used in post:{$post->post_type}" );
		}
	}

	public function for_term( int $term_id, int $source_id, int $lang_id ): void {
		$term = get_term( $term_id );
		if ( ! $term instanceof \WP_Term || ! is_taxonomy_viewable( $term->taxonomy ) ) {
			return;
		}
		if ( $this->slugs->get( SlugStore::TYPE_TERM, $term_id, $lang_id ) ) {
			return;
		}
		$slug = $this->make( $source_id, $lang_id );
		if ( $slug && ! $this->slugs->save( SlugStore::TYPE_TERM, $term_id, $lang_id, SlugStore::term_namespace( $term->taxonomy ), $slug, SlugStore::STATUS_AUTO, (int) $term->parent ) ) {
			$this->report_collision( $source_id, $lang_id, "Slug \"{$slug}\" already used in term:{$term->taxonomy}" );
		}
	}

	private function make( int $source_id, int $lang_id ): ?Slug {
		global $wpdb;
		$text = $wpdb->get_var( $wpdb->prepare( 'SELECT text FROM %i WHERE source_id = %d AND lang_id = %d AND context_id = 0 AND form = 0', Schema::table( 'translations' ), $source_id, $lang_id ) );
		if ( ! is_string( $text ) || '' === trim( $text ) ) {
			return null;
		}
		$slug = Slug::from_input( self::whole_words( wp_strip_all_tags( $text ) ) )->without_leftover_codes()->truncate();
		return $slug->is_empty() ? null : $slug;
	}

	public static function whole_words( string $text ): string {
		$text = trim( $text );
		$slug = sanitize_title( $text );
		while ( strlen( $slug ) >= 190 && preg_match( '/\s/u', $text ) ) {
			$text = trim( (string) preg_replace( '/\s+\S+$/u', '', $text ) );
			$slug = sanitize_title( $text );
		}
		return $slug;
	}

	public function mark( int $object_type, int $object_id, int $lang_id ): bool {
		$source_id = $this->title_source( $object_type, $object_id );
		if ( ! $source_id ) {
			return false;
		}
		$marked = $this->marked();
		$marked[ "$object_type:$object_id:$lang_id" ] = true;
		$this->marked = $marked;
		update_option( self::MARKED, $marked, false );
		$this->queue->retranslate( $source_id, $lang_id );
		return true;
	}

	/** @return array<string, true> */
	private function marked(): array {
		return $this->marked ??= (array) get_option( self::MARKED, array() );
	}

	private function regenerate( int $type, int $id, int $source_id, int $lang_id ): void {
		$marked = $this->marked();
		unset( $marked[ "$type:$id:$lang_id" ] );
		$this->marked = $marked;
		update_option( self::MARKED, $marked, false );
		$slug   = $this->make( $source_id, $lang_id );
		$object = TextStore::OBJ_POST === $type ? get_post( $id ) : get_term( $id );
		if ( ! $slug || ( ! $object instanceof \WP_Post && ! $object instanceof \WP_Term ) ) {
			return;
		}
		$namespace = $object instanceof \WP_Post ? SlugStore::post_namespace( $object->post_type ) : SlugStore::term_namespace( $object->taxonomy );
		$parent    = $object instanceof \WP_Post ? (int) $object->post_parent : (int) $object->parent;
		foreach ( array( '', '-2', '-3', '-4', '-5' ) as $suffix ) {
			if ( $this->slugs->save( $type, $id, $lang_id, $namespace, '' === $suffix ? $slug : Slug::from_input( $slug->value . $suffix ), SlugStore::STATUS_AUTO, $parent ) ) {
				return;
			}
		}
	}

	private function title_source( int $object_type, int $object_id ): int {
		global $wpdb;
		$field = $this->fields->find( $object_type, TextStore::OBJ_POST === $object_type ? 'post_title' : 'name' );
		return $field ? (int) $wpdb->get_var( $wpdb->prepare( 'SELECT source_id FROM %i WHERE object_type = %d AND object_id = %d AND field_id = %d', Schema::table( 'object_fields' ), $object_type, $object_id, (int) $field->id ) ) : 0;
	}

	public function rebuilt( int $object_type, int $object_id, int $lang_id ): ?Slug {
		$source_id = $this->title_source( $object_type, $object_id );
		return $source_id ? $this->make( $source_id, $lang_id ) : null;
	}

	private function report_collision( int $source_id, int $lang_id, string $message ): void {
		$this->queue->enqueue( $source_id, $lang_id, QueueStore::KIND_SLUG, QueueStore::PRIO_SLUG, array( 'collision' => $message ) );
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET state = 3, last_error = %s WHERE source_id = %d AND lang_id = %d AND kind = %d', Schema::table( 'queue' ), mb_substr( $message, 0, 250 ), $source_id, $lang_id, QueueStore::KIND_SLUG ) );
	}

	/** @return array<int, array{0:int,1:int,2:int}> */
	private function objects_with_title_source( int $source_id ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT object_type, object_id, field_id FROM %i WHERE source_id = %d', Schema::table( 'object_fields' ), $source_id ) );
		return array_map( static fn( $r ) => array( (int) $r->object_type, (int) $r->object_id, (int) $r->field_id ), $rows );
	}
}
