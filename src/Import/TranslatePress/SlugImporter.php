<?php

namespace TarkvaAit\Import\TranslatePress;

use TarkvaAit\Import\ImportMap;
use TarkvaAit\Import\ImportOptions;
use TarkvaAit\Import\ImportReport;
use TarkvaAit\Import\JunkFilter;
use TarkvaAit\Slug\Slug;
use TarkvaAit\Slug\SlugStore;
use TarkvaAit\Store\Schema;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- the importer reads the source plugin's tables (no API exists for them) and writes plugin-owned tables (Schema::table()); values always go through $wpdb->prepare().

final class SlugImporter {
	private const P_TABLE  = 3;
	private const P_META   = 2;
	private const P_OPTION = 1;

	/** @var array<string, string> */
	private array $claimed = array();

	public function __construct(
		private readonly TrpData $data,
		private readonly Writer $writer,
		private readonly ImportReport $report,
		private readonly ImportOptions $o,
		private readonly SlugStore $slugs,
	) {}

	/** @param array<string, array{id:int, alphabet:string}> $langs */
	public function import( array $langs ): void {
		$items = array_merge( $this->from_tables(), $this->from_meta(), $this->from_options() );
		$this->report->set(
			'slug_sources',
			array(
				'table'  => count( array_filter( $items, static fn( $i ) => self::P_TABLE === $i['p'] ) ),
				'meta'   => count( array_filter( $items, static fn( $i ) => self::P_META === $i['p'] ) ),
				'option' => count( array_filter( $items, static fn( $i ) => self::P_OPTION === $i['p'] ) ),
			)
		);

		$desired = array();
		foreach ( $this->resolve( $items ) as $t ) {
			if ( ! isset( $langs[ $t['locale'] ] ) ) {
				$this->report->skip( (string) $t['locale'], 'slug_language_not_configured' );
				continue;
			}
			if ( ! $this->o->wants_lang( $t['locale'] ) ) {
				continue;
			}
			$k   = $t['otype'] . ':' . $t['oid'] . ':' . $t['locale'] . ':' . $t['ns'];
			$cur = $desired[ $k ] ?? null;
			if ( null === $cur || array( $t['p'], $t['status'] ) > array( $cur['p'], $cur['status'] ) ) {
				$desired[ $k ] = $t;
			}
		}

		$this->writer->map()->load( 'slug:' );
		foreach ( $desired as $t ) {
			$this->save( $t, $langs[ $t['locale'] ]['id'] );
		}
		$this->writer->flush();
	}

	/** @param array<string, mixed> $t */
	private function save( array $t, int $lang_id ): void {
		$locale = (string) $t['locale'];
		$slug   = Slug::from_input( (string) $t['translated'] );
		$label  = $t['ns'] . ' ' . $t['source'] . ' → ' . $slug->value;
		if ( $slug->is_empty() ) {
			$this->report->skip( $locale, 'slug_empty' );
			return;
		}
		if ( preg_match( '/__[a-z]+_failed__/i', rawurldecode( (string) $t['translated'] ) ) ) {
			$this->report->reject( $locale, JunkFilter::REASON_FAILED_MT, $label );
			return;
		}
		if ( $slug->has_leftover_codes( Slug::from_input( (string) $t['source'] ) ) ) {
			$this->report->reject( $locale, JunkFilter::REASON_FAILED_MT, $label );
			return;
		}
		if ( Slug::from_input( (string) $t['source'] )->value === $slug->value ) {
			$this->report->skip( $locale, 'slug_same_as_source' );
			return;
		}
		$status  = TrpData::HUMAN_REVIEWED === (int) $t['status'] ? SlugStore::STATUS_LOCKED : SlugStore::STATUS_IMPORTED;
		$map_key = 'slug:' . $t['otype'] . ':' . $t['oid'] . ':' . $locale . ':' . $t['ns'];
		$ck      = ImportMap::checksum( $slug->value, $status );
		$map     = $this->writer->map();

		$cur = $lang_id ? $this->current( (int) $t['otype'], (int) $t['oid'], $lang_id, (string) $t['ns'] ) : null;
		if ( $cur && (string) $cur->slug === $slug->value && (int) $cur->status === $status ) {
			$this->report->add( $locale, ImportReport::SLUGS, 1, $label );
			$this->report->add( $locale, ImportReport::UNCHANGED );
			$map->put( $map_key, $ck, ImportMap::T_SLUG, $t['otype'] . ':' . $t['oid'] );
			return;
		}
		if ( $cur ) {
			$rec     = $map->get( $map_key );
			$ours    = null !== $rec && $rec[0] === ImportMap::checksum( (string) $cur->slug, (int) $cur->status );
			$machine = in_array( (int) $cur->status, array( SlugStore::STATUS_AUTO, SlugStore::STATUS_REVIEW, SlugStore::STATUS_IMPORTED ), true );
			if ( ! $this->o->force && ! $ours && ! ( null === $rec && $machine ) ) {
				$this->report->add( $locale, ImportReport::KEPT_LOCAL_EDIT, 1, $t['ns'] . ' ' . $cur->slug );
				return;
			}
		}

		$route = $lang_id . '|' . $t['ns'] . '|' . $t['parent'] . '|' . $slug->value;
		$me    = $t['otype'] . ':' . $t['oid'];
		if ( isset( $this->claimed[ $route ] ) && $this->claimed[ $route ] !== $me ) {
			$this->conflict( $locale, $label, $this->claimed[ $route ] );
			return;
		}
		if ( $this->writer->dry_run ) {
			$other = $lang_id ? $this->taken_by( $lang_id, (string) $t['ns'], (int) $t['parent'], $slug->value ) : null;
			if ( null !== $other && $other !== $me ) {
				$this->conflict( $locale, $label, $other );
				return;
			}
			$this->claimed[ $route ] = $me;
			$this->report->add( $locale, ImportReport::SLUGS, 1, $label );
			return;
		}
		$this->slugs->release_auto( (int) $t['otype'], (int) $t['oid'], $lang_id, (string) $t['ns'], $slug, (int) $t['parent'] );
		$ok = $this->slugs->save( (int) $t['otype'], (int) $t['oid'], $lang_id, (string) $t['ns'], $slug, $status, (int) $t['parent'] );
		if ( ! $ok ) {
			$this->conflict( $locale, $label, (string) ( $this->taken_by( $lang_id, (string) $t['ns'], (int) $t['parent'], $slug->value ) ?? '?' ) );
			return;
		}
		$this->claimed[ $route ] = $me;
		$this->report->add( $locale, ImportReport::SLUGS, 1, $label );
		$this->report->add( $locale, ImportReport::WRITTEN );
		$map->put( $map_key, $ck, ImportMap::T_SLUG, $me );
	}

	private function conflict( string $locale, string $label, string $other ): void {
		$this->report->add( $locale, ImportReport::SLUG_CONFLICTS, 1, $label . ' (taken by ' . $other . ')' );
	}

	private function current( int $otype, int $oid, int $lang_id, string $ns ): ?object {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT slug, status FROM %i WHERE object_type = %d AND object_id = %d AND lang_id = %d AND namespace = %s AND is_current = 1 LIMIT 1', Schema::table( 'slugs' ), $otype, $oid, $lang_id, $ns ) ) ?: null;
	}

	private function taken_by( int $lang_id, string $ns, int $parent, string $slug ): ?string {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT object_type, object_id FROM %i WHERE lang_id = %d AND namespace = %s AND parent_type = 0 AND parent_id = %d AND slug = %s AND status <> %d LIMIT 1', Schema::table( 'slugs' ), $lang_id, $ns, $parent, $slug, SlugStore::STATUS_AUTO ) );
		return $row ? $row->object_type . ':' . $row->object_id : null;
	}

	/** @return array<int, array<string, mixed>> */
	private function from_tables(): array {
		global $wpdb;
		$tr = $this->data->prefix() . 'slug_translations';
		$or = $this->data->prefix() . 'slug_originals';
		if ( ! $this->data->has_table( $tr ) ) {
			return array();
		}
		$c = array(
			'id'          => $this->data->find_column( $tr, array( 'id' ) ),
			'original_id' => $this->data->find_column( $tr, array( 'original_id', 'slug_original_id', 'orig_id' ) ),
			'translated'  => $this->data->find_column( $tr, array( 'translated', 'translated_slug', 'translation' ) ),
			'language'    => $this->data->find_column( $tr, array( 'language', 'language_code', 'lang', 'locale' ) ),
			'status'      => $this->data->find_column( $tr, array( 'status' ) ),
			't_original'  => $this->data->find_column( $tr, array( 'original', 'original_slug' ) ),
			't_type'      => $this->data->find_column( $tr, array( 'type', 'slug_type' ) ),
		);
		$oc = array(
			'id'       => $this->data->find_column( $or, array( 'id' ) ),
			'original' => $this->data->find_column( $or, array( 'original', 'original_slug', 'slug' ) ),
			'type'     => $this->data->find_column( $or, array( 'type', 'slug_type' ) ),
		);
		$this->report->set(
			'slug_tables',
			array(
				$tr => array_keys( $this->data->columns( $tr ) ),
				$or => array_keys( $this->data->columns( $or ) ),
			)
		);
		$limit = $this->o->limit > 0 ? (int) $this->o->limit : PHP_INT_MAX;
		if ( $c['id'] && $c['translated'] && $c['language'] && $c['original_id'] && $oc['id'] && $oc['original'] && $oc['type'] && $this->data->has_table( $or ) ) {
			$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT t.*, o.%i AS tarkva_original, o.%i AS tarkva_type FROM %i t JOIN %i o ON o.%i = t.%i ORDER BY t.%i LIMIT %d', $oc['original'], $oc['type'], $tr, $or, $oc['id'], $c['original_id'], $c['id'], $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- read-only import query
		} elseif ( $c['id'] && $c['translated'] && $c['language'] && $c['t_original'] && $c['t_type'] ) {
			$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT t.*, t.%i AS tarkva_original, t.%i AS tarkva_type FROM %i t ORDER BY t.%i LIMIT %d', $c['t_original'], $c['t_type'], $tr, $c['id'], $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- read-only import query
		} else {
			$this->report->error( sprintf( 'Slug tables found but their layout is not recognised (%s: %s). Slug translations were not imported from them.', $tr, implode( ', ', array_keys( $this->data->columns( $tr ) ) ) ) );
			return array();
		}
		$items = array();
		foreach ( $rows as $r ) {
			$status     = $c['status'] ? (int) ( $r[ $c['status'] ] ?? 0 ) : 1;
			$translated = (string) ( $r[ $c['translated'] ] ?? '' );
			$language   = (string) ( $r[ $c['language'] ] ?? '' );
			if ( TrpData::NOT_TRANSLATED === $status || '' === trim( $translated ) ) {
				$this->report->skip( $language, 'slug_untranslated' );
				continue;
			}
			$items[] = array(
				'p'          => self::P_TABLE,
				'type'       => strtolower( (string) ( $r['tarkva_type'] ?? '' ) ),
				'original'   => (string) ( $r['tarkva_original'] ?? '' ),
				'object'     => null,
				'locale'     => $language,
				'translated' => $translated,
				'status'     => $status,
			);
		}
		return $items;
	}

	/** @return array<int, array<string, mixed>> */
	private function from_meta(): array {
		global $wpdb;
		$items = array();
		$like1 = '%' . $wpdb->esc_like( 'trp_translated_slug_' ) . '%';
		$like2 = '%' . $wpdb->esc_like( 'trp_automatically_translated_slug_' ) . '%';
		$limit = $this->o->limit > 0 ? (int) $this->o->limit : PHP_INT_MAX;
		foreach ( array( 'post' => array( $wpdb->postmeta, 'post_id' ), 'term' => array( $wpdb->termmeta, 'term_id' ) ) as $type => [ $table, $col ] ) {
			$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT %i AS oid, meta_key, meta_value FROM %i WHERE meta_key LIKE %s OR meta_key LIKE %s ORDER BY meta_id LIMIT %d', $col, $table, $like1, $like2, $limit ) );
			foreach ( $rows as $r ) {
				if ( ! preg_match( '/trp_(automatically_)?translated_slug_(.+)$/', (string) $r->meta_key, $m ) || '' === trim( (string) $r->meta_value ) ) {
					continue;
				}
				$items[] = array(
					'p'          => self::P_META,
					'type'       => $type,
					'original'   => '',
					'object'     => (int) $r->oid,
					'locale'     => $m[2],
					'translated' => (string) $r->meta_value,
					'status'     => '' === $m[1] ? TrpData::HUMAN_REVIEWED : TrpData::MACHINE_TRANSLATED,
				);
			}
		}
		return $items;
	}

	/** @return array<int, array<string, mixed>> */
	private function from_options(): array {
		$items = array();
		foreach ( array( 'trp_post_type_base_slug_translation', 'trp_taxonomy_slug_translation' ) as $option ) {
			foreach ( (array) get_option( $option, array() ) as $entry ) {
				if ( ! is_array( $entry ) || empty( $entry['original'] ) ) {
					continue;
				}
				$type = in_array( $entry['type'] ?? '', array( 'post-type-base', 'post-type-base-slug' ), true ) ? 'post-type-base' : 'taxonomy';
				foreach ( (array) ( $entry['translationsArray'] ?? array() ) as $lang => $tr ) {
					if ( ! is_array( $tr ) || empty( $tr['status'] ) || '' === trim( (string) ( $tr['translated'] ?? '' ) ) ) {
						continue;
					}
					$items[] = array(
						'p'          => self::P_OPTION,
						'type'       => $type,
						'original'   => trim( (string) $entry['original'], '/' ),
						'object'     => null,
						'locale'     => (string) $lang,
						'translated' => trim( (string) $tr['translated'], '/' ),
						'status'     => (int) $tr['status'],
					);
				}
			}
		}
		return $items;
	}

	/**
	 * @param array<int, array<string, mixed>> $items
	 * @return array<int, array<string, mixed>>
	 */
	private function resolve( array $items ): array {
		global $wpdb;
		$by_post = array();
		$by_term = array();
		foreach ( $items as $it ) {
			if ( null === $it['object'] && 'post' === $it['type'] ) {
				$by_post[ Slug::from_input( (string) $it['original'] )->to_wp_storage() ] = true;
			} elseif ( null === $it['object'] && 'term' === $it['type'] ) {
				$by_term[ Slug::from_input( (string) $it['original'] )->to_wp_storage() ] = true;
			}
		}

		$posts = array();
		$types = array_values( array_diff( get_post_types( array( 'public' => true ) ), array( 'attachment' ) ) );
		foreach ( array_chunk( array_keys( $by_post ), 200 ) as $chunk ) {
			foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT ID, post_name, post_type, post_parent FROM %i WHERE post_name IN (' . implode( ',', array_fill( 0, count( $chunk ), '%s' ) ) . ') AND post_type IN (' . implode( ',', array_fill( 0, count( $types ), '%s' ) ) . ") AND post_status NOT IN ('auto-draft', 'trash', 'inherit')", array_merge( array( $wpdb->posts ), $chunk, $types ) ) ) as $p ) {
				$posts[ (string) $p->post_name ][] = $p;
			}
		}
		$terms = array();
		foreach ( array_chunk( array_keys( $by_term ), 200 ) as $chunk ) {
			foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT t.term_id, t.slug, tt.taxonomy, tt.parent FROM %i t JOIN %i tt ON tt.term_id = t.term_id WHERE t.slug IN (' . implode( ',', array_fill( 0, count( $chunk ), '%s' ) ) . ')', array_merge( array( $wpdb->terms, $wpdb->term_taxonomy ), $chunk ) ) ) as $t ) {
				$terms[ (string) $t->slug ][] = $t;
			}
		}

		$out = array();
		foreach ( $items as $it ) {
			$base = array(
				'locale'     => $it['locale'],
				'translated' => $it['translated'],
				'status'     => (int) $it['status'],
				'p'          => $it['p'],
			);
			$page_word = ! in_array( $it['type'], array( 'post', 'term' ), true ) && Slug::from_input( (string) $it['original'] )->value === $GLOBALS['wp_rewrite']->pagination_base;
			if ( 'post-type-base' === $it['type'] || 'taxonomy' === $it['type'] || $page_word ) {
				$src   = Slug::from_input( (string) $it['original'] )->value;
				$out[] = $base + array(
					'otype'  => SlugStore::TYPE_BASE,
					'oid'    => 0,
					'ns'     => 'base:' . $src,
					'parent' => 0,
					'source' => $src,
				);
				continue;
			}
			if ( 'post' === $it['type'] ) {
				$found = null !== $it['object'] ? array_filter( array( get_post( (int) $it['object'] ) ) ) : ( $posts[ Slug::from_input( (string) $it['original'] )->to_wp_storage() ] ?? array() );
				foreach ( $found as $p ) {
					$out[] = $base + array(
						'otype'  => SlugStore::TYPE_POST,
						'oid'    => (int) $p->ID,
						'ns'     => SlugStore::post_namespace( (string) $p->post_type ),
						'parent' => (int) $p->post_parent,
						'source' => (string) $p->post_name,
					);
				}
			} elseif ( 'term' === $it['type'] ) {
				if ( null !== $it['object'] ) {
					$term  = get_term( (int) $it['object'] );
					$found = $term instanceof \WP_Term ? array( (object) array( 'term_id' => $term->term_id, 'slug' => $term->slug, 'taxonomy' => $term->taxonomy, 'parent' => $term->parent ) ) : array();
				} else {
					$found = $terms[ Slug::from_input( (string) $it['original'] )->to_wp_storage() ] ?? array();
				}
				foreach ( $found as $t ) {
					$out[] = $base + array(
						'otype'  => SlugStore::TYPE_TERM,
						'oid'    => (int) $t->term_id,
						'ns'     => SlugStore::term_namespace( (string) $t->taxonomy ),
						'parent' => (int) $t->parent,
						'source' => (string) $t->slug,
					);
				}
			} else {
				$this->report->skip( (string) $it['locale'], 'slug_type_' . sanitize_key( (string) $it['type'] ) );
				continue;
			}
			if ( empty( $found ) ) {
				$this->report->skip( (string) $it['locale'], 'slug_no_object', 1, $it['type'] . ' ' . ( $it['original'] ?: '#' . $it['object'] ) );
			}
		}
		return $out;
	}
}
