<?php

namespace TarkvaAit\Import\TranslatePress;

use TarkvaAit\Store\FieldRegistry;
use TarkvaAit\Store\Schema;
use TarkvaAit\Store\Text;
use TarkvaAit\Store\TextStore;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- the importer reads the source plugin's tables (no API exists for them) and writes plugin-owned tables (Schema::table()); values always go through $wpdb->prepare().

final class FieldIndex {

	/** @var array<string, array<string, true>> */
	private array $whole = array();

	/** @var array<string, array{0:int,1:string}> */
	private array $entries = array();

	/** @var array<string, array{segments: array<int, array{0:int,1:int,2:string,3:string}>, blocks: array<int, array{0:int,1:int,2:string,3:string}>}> */
	private array $html = array();

	/** @var array<string, true> */
	private array $segment_keys = array();

	/** @var array<string, string[]> */
	private array $objects = array();

	public bool $from_db = false;

	public static function from_db( int $source_lang ): self {
		global $wpdb;
		$idx          = new self();
		$idx->from_db = true;
		$of           = Schema::table( 'object_fields' );
		$src          = Schema::table( 'sources' );

		$k = array( 0, 0, 0 );
		do {
			$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT object_type, object_id, field_id, source_id FROM %i WHERE (object_type, object_id, field_id) > (%d, %d, %d) ORDER BY object_type, object_id, field_id LIMIT 20000', $of, $k[0], $k[1], $k[2] ) );
			foreach ( $rows as $r ) {
				$idx->objects[ (string) $r->source_id ][] = $r->object_type . ':' . $r->object_id;
				$k = array( (int) $r->object_type, (int) $r->object_id, (int) $r->field_id );
			}
		} while ( count( $rows ) === 20000 );

		$last = 0;
		do {
			$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT s.id, s.format, s.text FROM %i s WHERE s.lang_id = %d AND s.id > %d AND EXISTS (SELECT 1 FROM %i f WHERE f.source_id = s.id) ORDER BY s.id LIMIT 2000', $src, $source_lang, $last, $of ) );
			foreach ( $rows as $r ) {
				$idx->add( (string) $r->id, (int) $r->format, (string) $r->text );
				$last = (int) $r->id;
			}
		} while ( count( $rows ) === 2000 );
		return $idx;
	}

	public static function from_content( int $source_lang ): self {
		$idx   = new self();
		$types = FieldRegistry::post_types( true );
		$page  = 1;
		do {
			$ids = get_posts( array( 'post_type' => $types, 'post_status' => array( 'publish', 'future', 'private', 'inherit' ), 'fields' => 'ids', 'posts_per_page' => 500, 'paged' => $page, 'orderby' => 'ID', 'order' => 'ASC' ) );
			foreach ( $ids as $id ) {
				$post = get_post( (int) $id );
				if ( ! $post ) {
					continue;
				}
				foreach ( FieldRegistry::post_fields( $post->post_type ) as $name => $format ) {
					$value = str_starts_with( $name, 'meta:' ) ? get_post_meta( $post->ID, substr( $name, 5 ), true ) : ( $post->$name ?? '' );
					$idx->add_content( TextStore::OBJ_POST, $post->ID, (int) $format, is_string( $value ) ? $value : '', $source_lang );
				}
			}
			++$page;
			wp_cache_flush_runtime();
		} while ( count( $ids ) === 500 );

		foreach ( FieldRegistry::taxonomies() as $tax ) {
			$terms = get_terms( array( 'taxonomy' => $tax, 'hide_empty' => false ) );
			foreach ( is_array( $terms ) ? $terms : array() as $term ) {
				foreach ( FieldRegistry::term_fields( $term->taxonomy ) as $name => $format ) {
					$value = str_starts_with( $name, 'meta:' ) ? get_term_meta( $term->term_id, substr( $name, 5 ), true ) : ( $term->$name ?? '' );
					$idx->add_content( TextStore::OBJ_TERM, $term->term_id, (int) $format, is_string( $value ) ? $value : '', $source_lang );
				}
			}
		}
		return $idx;
	}

	private function add_content( int $type, int $id, int $format, string $value, int $source_lang ): void {
		$norm = Text::normalize( $value, $format );
		if ( ! Text::is_translatable( $norm ) ) {
			return;
		}
		$eid                     = 'h:' . bin2hex( Text::hash( $norm, $format, $source_lang ) );
		$this->objects[ $eid ][] = $type . ':' . $id;
		if ( ! isset( $this->entries[ $eid ] ) ) {
			$this->add( $eid, $format, $norm );
		}
	}

	private function add( string $eid, int $format, string $text ): void {
		$this->entries[ $eid ] = array( $format, $text );
		if ( Text::FORMAT_HTML === $format && str_contains( $text, '<' ) ) {
			$parsed = HtmlSegments::parse( $text );
			if ( $parsed['segments'] || $parsed['blocks'] ) {
				$this->html[ $eid ] = $parsed;
				foreach ( $parsed['segments'] as $s ) {
					$this->segment_keys[ $s[3] ] = true;
				}
				foreach ( $parsed['blocks'] as $b ) {
					$this->segment_keys[ $b[3] ] = true;
				}
			}
			return;
		}
		$key = HtmlSegments::key( $text );
		if ( '' !== $key ) {
			$this->whole[ $key ][ $eid ] = true;
		}
	}

	/** @return string[] */
	public function whole( string $key ): array {
		return array_keys( $this->whole[ $key ] ?? array() );
	}

	public function is_segment( string $key ): bool {
		return isset( $this->segment_keys[ $key ] );
	}

	/** @return array<string, array{segments: array<int, array{0:int,1:int,2:string,3:string}>, blocks: array<int, array{0:int,1:int,2:string,3:string}>}> */
	public function html_entries(): array {
		return $this->html;
	}

	/** @return array{0:int,1:string} */
	public function entry( string $eid ): array {
		return $this->entries[ $eid ];
	}

	/** @return string[] */
	public function objects( string $eid ): array {
		return $this->objects[ $eid ] ?? array();
	}

	public static function source_id( string $eid ): int {
		return ctype_digit( $eid ) ? (int) $eid : 0;
	}

	/** @return array{entries:int, html:int, segments:int} */
	public function stats(): array {
		return array(
			'entries'  => count( $this->entries ),
			'html'     => count( $this->html ),
			'segments' => count( $this->segment_keys ),
		);
	}
}
