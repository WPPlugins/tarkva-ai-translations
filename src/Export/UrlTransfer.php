<?php

namespace TarkvaAit\Export;

use TarkvaAit\Language\Language;
use TarkvaAit\Plugin;
use TarkvaAit\Slug\Slug;
use TarkvaAit\Slug\SlugStore;
use TarkvaAit\Store\Schema;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- plugin-owned tables (Schema::table()); values always go through $wpdb->prepare().

final class UrlTransfer {

	public const HEADER = array( 'type', 'object', 'source_path', 'source_slug', 'slug', 'current' );

	public function __construct( private readonly Plugin $plugin ) {}

	public static function is_url_file( string $first_line ): bool {
		return str_starts_with( strtolower( trim( $first_line, "\xEF\xBB\xBF \r\n" ) ), implode( ',', self::HEADER ) );
	}

	/** @param callable(string):void $out */
	public function export( Language $lang, callable $out ): int {
		global $wpdb;
		$source = $this->plugin->registry()->source();
		$links  = $this->plugin->get( 'links' );
		$rows   = $wpdb->get_results( $wpdb->prepare( 'SELECT object_type, object_id, namespace, slug, is_current FROM %i WHERE lang_id = %d ORDER BY object_type, object_id, is_current, id', Schema::table( 'slugs' ), $lang->id ) );
		$fh     = fopen( 'php://temp', 'r+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- in-memory CSV encoding
		fputcsv( $fh, self::HEADER, ',', '"', '' );
		$n    = 0;
		$home = untrailingslashit( (string) get_option( 'home' ) );
		foreach ( (array) $rows as $r ) {
			$type = (int) $r->object_type;
			$id   = (int) $r->object_id;
			if ( SlugStore::TYPE_BASE === $type ) {
				$line = array( 'base', (string) $r->namespace, '', '', (string) $r->slug, (string) $r->is_current );
			} elseif ( SlugStore::TYPE_POST === $type && ( $post = get_post( $id ) ) ) {
				$url  = $source ? (string) $links->in_language( $source, static fn() => get_permalink( $post ) ) : '';
				$line = array( 'post', $post->post_type, self::path( $url, $home ), $post->post_name, (string) $r->slug, (string) $r->is_current );
			} elseif ( SlugStore::TYPE_TERM === $type && ( $term = get_term( $id ) ) instanceof \WP_Term ) {
				$url  = $source ? $links->in_language( $source, static fn() => get_term_link( $term ) ) : '';
				$line = array( 'term', $term->taxonomy, self::path( is_string( $url ) ? $url : '', $home ), $term->slug, (string) $r->slug, (string) $r->is_current );
			} else {
				continue;
			}
			fputcsv( $fh, $line, ',', '"', '' );
			++$n;
		}
		rewind( $fh );
		$out( (string) stream_get_contents( $fh ) );
		fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- in-memory CSV buffer (php://temp)
		return $n;
	}

	/** @return array{saved: int, not_found: int, taken: int} */
	public function import( Language $lang, string $csv, bool $dry = false ): array {
		$stats = array( 'saved' => 0, 'not_found' => 0, 'taken' => 0 );
		$fh    = fopen( 'php://temp', 'r+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- in-memory CSV buffer (php://temp)
		fwrite( $fh, $csv ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- in-memory CSV buffer (php://temp)
		rewind( $fh );
		fgetcsv( $fh, 0, ',', '"', '' );
		$slugs = $this->plugin->get( 'slugs' );
		while ( false !== ( $row = fgetcsv( $fh, 0, ',', '"', '' ) ) ) {
			[ $type, $object, $path, $source_slug, $slug ] = array_pad( array_map( 'strval', $row ), 5, '' );
			if ( '' === $slug ) {
				continue;
			}
			$saved = null;
			if ( 'base' === $type && str_starts_with( $object, 'base:' ) ) {
				$saved = $dry ? true : $slugs->save( SlugStore::TYPE_BASE, 0, $lang->id, $object, Slug::from_input( $slug ), SlugStore::STATUS_IMPORTED );
			} elseif ( 'post' === $type ) {
				$post = $this->find_post( $object, $path, $source_slug );
				$saved = $post ? ( $dry ? true : $slugs->save( SlugStore::TYPE_POST, $post->ID, $lang->id, SlugStore::post_namespace( $post->post_type ), Slug::from_input( $slug ), SlugStore::STATUS_IMPORTED, (int) $post->post_parent ) ) : null;
			} elseif ( 'term' === $type && taxonomy_exists( $object ) ) {
				$term  = get_term_by( 'slug', $source_slug, $object );
				$saved = $term instanceof \WP_Term ? ( $dry ? true : $slugs->save( SlugStore::TYPE_TERM, $term->term_id, $lang->id, SlugStore::term_namespace( $term->taxonomy ), Slug::from_input( $slug ), SlugStore::STATUS_IMPORTED, (int) $term->parent ) ) : null;
			}
			if ( null === $saved ) {
				++$stats['not_found'];
			} elseif ( $saved ) {
				++$stats['saved'];
			} else {
				++$stats['taken'];
			}
		}
		fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- in-memory CSV buffer (php://temp)
		if ( ! $dry ) {
			$slugs->flush();
			do_action( 'tarkva_ait_import_finished', 'urls' );
		}
		return $stats;
	}

	private function find_post( string $post_type, string $path, string $source_slug ): ?\WP_Post {
		if ( '' !== $path ) {
			$id = url_to_postid( home_url( '/' . ltrim( $path, '/' ) ) );
			if ( $id && get_post_type( $id ) === $post_type ) {
				return get_post( $id );
			}
		}
		if ( '' === $source_slug || ! post_type_exists( $post_type ) ) {
			return null;
		}
		$found = get_posts( array( 'name' => $source_slug, 'post_type' => $post_type, 'post_status' => 'any', 'numberposts' => 1 ) );
		return $found ? $found[0] : null;
	}

	private static function path( string $url, string $home ): string {
		return str_starts_with( $url, $home ) ? ltrim( substr( $url, strlen( $home ) ), '/' ) : '';
	}
}
