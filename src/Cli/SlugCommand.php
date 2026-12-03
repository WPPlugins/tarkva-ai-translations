<?php

namespace TarkvaAit\Cli;

use WP_CLI;
use TarkvaAit\Plugin;
use TarkvaAit\Slug\Slug;
use TarkvaAit\Slug\SlugStore;

defined( 'ABSPATH' ) || exit;

final class SlugCommand {

	public function __construct( private readonly Plugin $plugin ) {}

	/**
	 * @param array<int, string> $args
	 * @param array<string, string> $assoc
	 */
	public function regenerate( array $args, array $assoc ): void {
		$type = SlugStore::TYPE_POST;
		if ( 'term' === ( $args[0] ?? '' ) ) {
			$type = SlugStore::TYPE_TERM;
		} elseif ( 'post' !== ( $args[0] ?? '' ) ) {
			WP_CLI::error( 'Type must be post or term.' );
		}
		$ids   = array_filter( array_map( 'intval', explode( ',', (string) ( $args[1] ?? '' ) ) ) );
		$only  = array_filter( array_map( 'trim', explode( ',', (string) ( $assoc['lang'] ?? '' ) ) ) );
		$langs = array_filter( $this->plugin->registry()->targets(), static fn( $l ) => ! $only || in_array( $l->locale, $only, true ) || in_array( (string) $l->url_slug, $only, true ) );
		$gen   = $this->plugin->get( 'slug_generator' );
		$n     = 0;
		foreach ( $ids as $id ) {
			foreach ( $langs as $lang ) {
				if ( ! $gen->mark( $type, $id, $lang->id ) ) {
					WP_CLI::warning( ( SlugStore::TYPE_POST === $type ? 'post ' : 'term ' ) . "$id has no title to translate." );
					continue 2;
				}
				++$n;
			}
		}
		WP_CLI::success( "$n titles queued for a new translation. Each address is rebuilt from its new title as soon as it is translated; the old address keeps redirecting." );
	}

	/**
	 * @param array<int, string> $args
	 * @param array<string, string> $assoc
	 */
	public function repair( array $args, array $assoc ): void {
		global $wpdb;
		$dry   = isset( $assoc['dry-run'] );
		$only  = (string) ( $assoc['lang'] ?? '' );
		$slugs = $this->plugin->get( 'slugs' );
		$gen   = $this->plugin->get( 'slug_generator' );
		$rows  = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT object_type, object_id, lang_id, namespace, parent_id, slug FROM %i WHERE is_current = 1 AND object_type IN (%d, %d) AND slug REGEXP %s ORDER BY lang_id, object_type, object_id', \TarkvaAit\Store\Schema::table( 'slugs' ), SlugStore::TYPE_POST, SlugStore::TYPE_TERM, 'tp[0-9]' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-off repair read of the plugin's own table
		$out   = array();
		foreach ( $rows as $row ) {
			$lang = $this->plugin->registry()->by_id( (int) $row->lang_id );
			if ( ! $lang || ( '' !== $only && $only !== (string) $lang->url_slug && $only !== $lang->locale ) ) {
				continue;
			}
			$type   = (int) $row->object_type;
			$id     = (int) $row->object_id;
			$object = SlugStore::TYPE_POST === $type ? get_post( $id ) : get_term( $id );
			$source = $object instanceof \WP_Post ? $object->post_name : ( $object instanceof \WP_Term ? $object->slug : null );
			if ( null === $source ) {
				continue;
			}
			$source = Slug::from_input( (string) $source );
			$old    = Slug::from_canonical( (string) $row->slug );
			if ( ! $old->has_leftover_codes( $source ) ) {
				continue;
			}
			$new = $gen->rebuilt( $type, $id, $lang->id );
			if ( ! $new || $new->is_empty() || $new->has_leftover_codes( $source ) || $new->equals( $source ) ) {
				$new = $old->without_leftover_codes( $source );
			}
			$saved = 'no';
			if ( $new->is_empty() || $new->equals( $old ) ) {
				$saved = 'skipped';
			} elseif ( ! $dry ) {
				foreach ( array( '', '-2', '-3', '-4', '-5' ) as $suffix ) {
					$try = '' === $suffix ? $new : Slug::from_input( $new->value . $suffix );
					if ( $slugs->save( $type, $id, $lang->id, (string) $row->namespace, $try, SlugStore::STATUS_AUTO, (int) $row->parent_id ) ) {
						$new   = $try;
						$saved = 'yes';
						break;
					}
				}
			}
			$out[] = array( 'language' => $lang->locale, 'object' => ( SlugStore::TYPE_POST === $type ? 'post ' : 'term ' ) . $id, 'old' => $old->value, 'new' => $new->value, 'saved' => $dry ? 'dry run' : $saved );
		}
		if ( $out ) {
			WP_CLI\Utils\format_items( 'table', $out, array( 'language', 'object', 'old', 'new', 'saved' ) );
		}
		WP_CLI::success( count( $out ) . ( $dry ? ' addresses would be repaired. Run again without --dry-run to save them; the old addresses keep redirecting.' : ' addresses checked; the old ones redirect to the new ones.' ) );
	}

	public function set( array $args ): void {
		[ $type, $id, $locale, $raw ] = $args;
		$lang = $this->plugin->registry()->by_locale( $locale ) ?? WP_CLI::error( "Not configured: $locale" );
		$slug = Slug::from_input( $raw );
		$ok   = false;
		if ( 'post' === $type ) {
			$post = get_post( (int) $id ) ?? WP_CLI::error( 'No such post.' );
			$ok   = $this->plugin->get( 'slugs' )->save( SlugStore::TYPE_POST, $post->ID, $lang->id, SlugStore::post_namespace( $post->post_type ), $slug, SlugStore::STATUS_HUMAN, (int) $post->post_parent );
		} elseif ( 'term' === $type ) {
			$term = get_term( (int) $id );
			if ( ! $term instanceof \WP_Term ) {
				WP_CLI::error( 'No such term.' );
			}
			$ok = $this->plugin->get( 'slugs' )->save( SlugStore::TYPE_TERM, $term->term_id, $lang->id, SlugStore::term_namespace( $term->taxonomy ), $slug, SlugStore::STATUS_HUMAN, (int) $term->parent );
		} else {
			WP_CLI::error( 'Type must be post or term.' );
		}
		$ok ? WP_CLI::success( "Saved /{$lang->url_slug}/ … {$slug->to_url_segment()}" ) : WP_CLI::error( "Slug \"{$slug}\" is already taken in that namespace." );
	}

	/**
	 * @param array<int, string> $args
	 * @param array<string, string> $assoc
	 */
	public function transfer( array $args, array $assoc = array() ): void {
		[ $action, $locale ] = $args;
		$lang = $this->plugin->registry()->by_locale( $locale ) ?? WP_CLI::error( "Not configured: $locale" );
		$io   = new \TarkvaAit\Export\UrlTransfer( $this->plugin );
		if ( 'export' === $action ) {
			$io->export( $lang, static function ( string $csv ): void { fwrite( STDOUT, $csv ); } ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- CLI standard output
			return;
		}
		$file = (string) ( $args[2] ?? '' );
		if ( 'import' !== $action || ! is_readable( $file ) ) {
			WP_CLI::error( 'Use: wp tarkva-ait slug transfer export <locale> | import <locale> <file>' );
		}
		$stats = $io->import( $lang, (string) file_get_contents( $file ), isset( $assoc['dry-run'] ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- WP-CLI reads a local file given by the administrator
		WP_CLI::success( sprintf( '%d saved, %d not found, %d already in use%s.', $stats['saved'], $stats['not_found'], $stats['taken'], isset( $assoc['dry-run'] ) ? ' (dry run)' : '' ) );
	}

	public function base( array $args ): void {
		[ $locale, $source, $translated ] = $args;
		$lang = $this->plugin->registry()->by_locale( $locale ) ?? WP_CLI::error( "Not configured: $locale" );
		$src  = Slug::from_input( $source );
		$ok   = $this->plugin->get( 'slugs' )->save( SlugStore::TYPE_BASE, 0, $lang->id, 'base:' . $src->value, Slug::from_input( $translated ), SlugStore::STATUS_HUMAN );
		$ok ? WP_CLI::success( "Base {$src} → {$translated} for {$locale}" ) : WP_CLI::error( 'Collision.' );
	}
}
