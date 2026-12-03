<?php

namespace TarkvaAit\Tools;

use TarkvaAit\Language\Language;
use TarkvaAit\Plugin;
use TarkvaAit\Slug\Slug;
use TarkvaAit\Slug\SlugStore;
use TarkvaAit\Store\Schema;
use TarkvaAit\Store\Status;
use TarkvaAit\Store\TextStore;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- plugin-owned tables (Schema::table()); values always go through $wpdb->prepare().

final class SourceMigration {

	public function __construct( private readonly Plugin $plugin ) {}

	/** @return array<string, int|string> */
	public function run( Language $new, string $old_slug, bool $dry_run ): array {
		global $wpdb;
		$reg   = $this->plugin->registry();
		$old   = $reg->source();
		$store = $this->plugin->get( 'text_store' );
		if ( ! $old || $new->is_source() ) {
			throw new \InvalidArgumentException( esc_html__( 'The new source must be a configured target language.', 'tarkva-ai-translations' ) );
		}
		$t     = static fn( string $n ) => Schema::table( $n );
		$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT f.object_type, f.object_id, f.field_id, fl.name AS field, s.id AS source_id, s.text, s.format FROM %i f JOIN %i fl ON fl.id = f.field_id JOIN %i s ON s.id = f.source_id WHERE f.object_type IN (%d, %d)', $t( 'object_fields' ), $t( 'fields' ), $t( 'sources' ), TextStore::OBJ_POST, TextStore::OBJ_TERM ) );
		$plan  = array();
		$stats = array( 'fields' => 0, 'untranslated' => 0, 'slugs' => 0, 'options_not_migrated' => 0, 'builder_objects_not_migrated' => 0, 'site_language' => $new->locale );
		foreach ( (array) $rows as $r ) {
			$tr = $store->translation( (int) $r->source_id, $new->id );
			if ( ! $tr || ! Status::is_publishable( (int) $tr->status ) ) {
				++$stats['untranslated'];
				continue;
			}
			$plan[] = array( 'row' => $r, 'new_text' => (string) $tr->text );
			++$stats['fields'];
		}
		$stats['slugs']                        = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE lang_id = %d AND is_current = 1 AND object_type IN (%d, %d)', $t( 'slugs' ), $new->id, SlugStore::TYPE_POST, SlugStore::TYPE_TERM ) );
		$stats['options_not_migrated']         = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE object_type = %d', $t( 'object_fields' ), TextStore::OBJ_OPTION ) );
		$stats['builder_objects_not_migrated'] = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(DISTINCT object_id) FROM %i WHERE object_type = %d AND kind = 1', $t( 'object_strings' ), TextStore::OBJ_POST ) );
		if ( $dry_run ) {
			return $stats;
		}

		$cd         = $this->plugin->get( 'change_detector' );
		$cd->paused = true;
		try {
			$others = array_filter( $reg->targets(), static fn( Language $l ) => $l->id !== $new->id );
			$carry = array();
			foreach ( $plan as $i => $p ) {
				foreach ( $others as $l ) {
					$tr = $store->translation( (int) $p['row']->source_id, $l->id );
					if ( $tr ) {
						$carry[ $i ][ $l->id ] = array( (string) $tr->text, (int) $tr->status );
					}
				}
			}
			$this->write_content( $plan );
			$slug_plan = $this->slug_plan( $new );
			$reg->change_source( $new->id, $old_slug );
			$new = $reg->by_id( $new->id );
			$old = $reg->by_id( $old->id );
			foreach ( $plan as $i => $p ) {
				$r   = $p['row'];
				$sid = $store->source_id( $p['new_text'], (int) $r->format, $new->id );
				$store->link( (int) $r->object_type, (int) $r->object_id, (int) $r->field_id, $sid );
				$store->save_translation( $sid, $old->id, (string) $r->text, Status::HUMAN, 'migrated' );
				foreach ( $carry[ $i ] ?? array() as $lang_id => [ $text, $status ] ) {
					$store->save_translation( $sid, (int) $lang_id, $text, $status, 'migrated' );
				}
			}
			$this->swap_slugs( $slug_plan, $new, $old );
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE state IN (0,3,4)', $t( 'queue' ) ) );
		} finally {
			$cd->paused = false;
		}
		update_option( 'WPLANG', 'en_US' === $new->locale ? '' : $new->locale );
		$site = (string) get_option( 'WPLANG' ) ?: 'en_US';
		$stats['site_language'] = $site === $new->locale ? $site : sprintf( '%s (unchanged: install the %s language pack, then select it under Settings > General)', $site, $new->locale );
		\TarkvaAit\Store\Cache::bump();
		flush_rewrite_rules( false );
		do_action( 'tarkva_ait_source_migrated', $new, $old );
		return $stats;
	}

	/** @param array<int, array<string, mixed>> $plan */
	private function write_content( array $plan ): void {
		$posts = array();
		$terms = array();
		foreach ( $plan as $p ) {
			$r = $p['row'];
			if ( TextStore::OBJ_POST === (int) $r->object_type ) {
				$posts[ (int) $r->object_id ][ (string) $r->field ] = $p['new_text'];
			} else {
				$terms[ (int) $r->object_id ][ (string) $r->field ] = $p['new_text'];
			}
		}
		foreach ( $posts as $id => $fields ) {
			$update = array( 'ID' => $id );
			foreach ( $fields as $field => $text ) {
				if ( str_starts_with( $field, 'meta:' ) ) {
					update_post_meta( $id, substr( $field, 5 ), wp_slash( $text ) );
				} elseif ( in_array( $field, array( 'post_title', 'post_content', 'post_excerpt' ), true ) ) {
					$update[ $field ] = $text;
				}
			}
			if ( count( $update ) > 1 ) {
				wp_update_post( wp_slash( $update ) );
			}
		}
		foreach ( $terms as $id => $fields ) {
			$term = get_term( $id );
			if ( ! $term instanceof \WP_Term ) {
				continue;
			}
			$update = array();
			foreach ( $fields as $field => $text ) {
				if ( str_starts_with( $field, 'meta:' ) ) {
					update_term_meta( $id, substr( $field, 5 ), wp_slash( $text ) );
				} elseif ( in_array( $field, array( 'name', 'description' ), true ) ) {
					$update[ $field ] = $text;
				}
			}
			if ( $update ) {
				wp_update_term( $id, $term->taxonomy, wp_slash( $update ) );
			}
		}
	}

	/** @return object[] */
	private function slug_plan( Language $new ): array {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT id, object_type, object_id, namespace, parent_id, slug FROM %i WHERE lang_id = %d AND is_current = 1 AND object_type IN (%d, %d)', Schema::table( 'slugs' ), $new->id, SlugStore::TYPE_POST, SlugStore::TYPE_TERM ) );
	}

	/** @param object[] $plan */
	private function swap_slugs( array $plan, Language $new, Language $old ): void {
		global $wpdb;
		$slugs = $this->plugin->get( 'slugs' );
		foreach ( $plan as $s ) {
			$id = (int) $s->object_id;
			if ( SlugStore::TYPE_POST === (int) $s->object_type ) {
				$post = get_post( $id );
				if ( ! $post ) {
					continue;
				}
				$slugs->save( SlugStore::TYPE_POST, $id, $old->id, (string) $s->namespace, Slug::from_input( $post->post_name ), SlugStore::STATUS_IMPORTED, (int) $s->parent_id );
				wp_update_post( array( 'ID' => $id, 'post_name' => Slug::from_canonical( (string) $s->slug )->to_wp_storage() ) );
			} else {
				$term = get_term( $id );
				if ( ! $term instanceof \WP_Term ) {
					continue;
				}
				$slugs->save( SlugStore::TYPE_TERM, $id, $old->id, (string) $s->namespace, Slug::from_input( $term->slug ), SlugStore::STATUS_IMPORTED, (int) $s->parent_id );
				wp_update_term( $id, $term->taxonomy, array( 'slug' => Slug::from_canonical( (string) $s->slug )->to_wp_storage() ) );
			}
		}
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE lang_id = %d AND object_type IN (%d, %d)', Schema::table( 'slugs' ), $new->id, SlugStore::TYPE_POST, SlugStore::TYPE_TERM ) );
		$slugs->flush();
	}
}
