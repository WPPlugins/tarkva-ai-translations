<?php

namespace TarkvaAit\Import\Linked;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- reads another plugin's data in core tables (taxonomies it may no longer register); values always go through $wpdb->prepare().

final class PolylangData implements LinkedData {

	/** @var array<string, array{locale:string, name:string, term_id:int, tt_id:int}>|null */
	private ?array $langs = null;

	public function id(): string {
		return 'polylang';
	}

	public function label(): string {
		return 'Polylang';
	}

	public function detect(): bool {
		return '' !== $this->default_code() && count( $this->languages() ) > 1;
	}

	public function is_active(): bool {
		return defined( 'POLYLANG_VERSION' );
	}

	/** @return array<string, mixed> */
	private function options(): array {
		$o = get_option( 'polylang' );
		return is_array( $o ) ? $o : array();
	}

	public function kept(): array {
		$o     = $this->options();
		$types = array_keys( get_post_types( array( 'public' => true, '_builtin' => false ) ) );
		$taxes = array_keys( get_taxonomies( array( 'public' => true, '_builtin' => false ) ) );
		if ( function_exists( 'PLL' ) && isset( PLL()->model ) ) {
			$on_types = array_keys( (array) PLL()->model->get_translated_post_types() );
			$on_taxes = array_keys( (array) PLL()->model->get_translated_taxonomies() );
		} else {
			$on_types = (array) ( $o['post_types'] ?? array() );
			$on_taxes = (array) ( $o['taxonomies'] ?? array() );
		}
		return array(
			'post_types' => array_map( 'strval', array_values( array_diff( $types, $on_types ) ) ),
			'taxonomies' => array_map( 'strval', array_values( array_diff( $taxes, $on_taxes ) ) ),
		);
	}

	public function default_code(): string {
		return (string) ( $this->options()['default_lang'] ?? '' );
	}

	public function languages(): array {
		return array_map( static fn( array $l ) => array( 'locale' => $l['locale'], 'name' => $l['name'] ), $this->all_languages() );
	}

	/** @return array<string, array{locale:string, name:string, term_id:int, tt_id:int}> */
	private function all_languages(): array {
		global $wpdb;
		if ( null !== $this->langs ) {
			return $this->langs;
		}
		$this->langs = array();
		$rows        = $wpdb->get_results( $wpdb->prepare( 'SELECT t.term_id, t.name, t.slug, tt.term_taxonomy_id, tt.description FROM %i t JOIN %i tt ON tt.term_id = t.term_id AND tt.taxonomy = %s ORDER BY t.term_group, t.term_id', $wpdb->terms, $wpdb->term_taxonomy, 'language' ) );
		foreach ( (array) $rows as $r ) {
			$d      = self::unserialize( (string) $r->description );
			$locale = (string) ( $d['locale'] ?? '' );
			if ( '' === $locale || '' === (string) $r->slug ) {
				continue;
			}
			$this->langs[ (string) $r->slug ] = array(
				'locale'  => $locale,
				'name'    => (string) $r->name,
				'term_id' => (int) $r->term_id,
				'tt_id'   => (int) $r->term_taxonomy_id,
			);
		}
		return $this->langs;
	}

	public function url_mode(): array {
		$o = $this->options();
		return array(
			'directory'            => 1 === (int) ( $o['force_lang'] ?? 1 ) && ! empty( $o['rewrite'] ?? 1 ),
			'default_in_directory' => 1 === (int) ( $o['force_lang'] ?? 1 ) && empty( $o['hide_default'] ?? 1 ),
		);
	}

	public function post_groups( int $after, int $limit ): array {
		return $this->groups( 'post_translations', $after, $limit );
	}

	public function term_groups(): array {
		return $this->groups( 'term_translations', 0, PHP_INT_MAX );
	}

	/** @return array<int, array<string, int>> */
	private function groups( string $taxonomy, int $after, int $limit ): array {
		global $wpdb;
		$codes = $this->all_languages();
		$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT term_taxonomy_id, description FROM %i WHERE taxonomy = %s AND term_taxonomy_id > %d ORDER BY term_taxonomy_id LIMIT %d', $wpdb->term_taxonomy, $taxonomy, $after, min( $limit, 1000000 ) ) );
		$out   = array();
		foreach ( (array) $rows as $r ) {
			$group = array();
			foreach ( self::unserialize( (string) $r->description ) as $code => $id ) {
				if ( isset( $codes[ $code ] ) && is_numeric( $id ) && (int) $id > 0 ) {
					$group[ (string) $code ] = (int) $id;
				}
			}
			$out[ (int) $r->term_taxonomy_id ] = $group;
		}
		return $out;
	}

	public function strings(): array {
		global $wpdb;
		$out = array();
		foreach ( $this->all_languages() as $code => $l ) {
			if ( $code === $this->default_code() ) {
				continue;
			}
			$list = get_term_meta( $l['term_id'], '_pll_strings_translations', true );
			if ( ! is_array( $list ) || ! $list ) {
				$post_id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM %i WHERE post_type = 'polylang_mo' AND post_title = %s LIMIT 1", $wpdb->posts, 'polylang_mo_' . $l['term_id'] ) );
				$list    = $post_id ? get_post_meta( $post_id, '_pll_strings_translations', true ) : array();
			}
			foreach ( is_array( $list ) ? $list : array() as $pair ) {
				if ( is_array( $pair ) && isset( $pair[0], $pair[1] ) && is_string( $pair[0] ) && is_string( $pair[1] ) && '' !== $pair[0] && '' !== $pair[1] ) {
					$out[ $code ][] = array( $pair[0], $pair[1] );
				}
			}
		}
		return $out;
	}

	public function menus(): array {
		$theme = (string) get_option( 'stylesheet' );
		$out   = array();
		foreach ( (array) ( $this->options()['nav_menus'][ $theme ] ?? array() ) as $per_lang ) {
			$menus = array_filter( array_map( 'intval', (array) $per_lang ) );
			if ( count( $menus ) > 1 ) {
				$out[] = $menus;
			}
		}
		return $out;
	}

	public function other_language_posts(): array {
		global $wpdb;
		$tt = array();
		foreach ( $this->all_languages() as $code => $l ) {
			if ( $code !== $this->default_code() ) {
				$tt[] = $l['tt_id'];
			}
		}
		if ( ! $tt ) {
			return array();
		}
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT tr.object_id FROM %i tr JOIN %i p ON p.ID = tr.object_id AND p.post_status = 'publish' WHERE tr.term_taxonomy_id IN (" . implode( ',', array_fill( 0, count( $tt ), '%d' ) ) . ')', array_merge( array( $wpdb->term_relationships, $wpdb->posts ), $tt ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- a list of %d placeholders
	}

	public function describe(): array {
		global $wpdb;
		$count = static fn( string $tax ) => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE taxonomy = %s', $wpdb->term_taxonomy, $tax ) );
		return array(
			'active'           => $this->is_active(),
			'default_language' => $this->default_code(),
			'languages'        => array_map( static fn( array $l ) => $l['locale'], $this->languages() ),
			'target_languages' => array_values( array_map( static fn( array $l ) => $l['locale'], array_diff_key( $this->languages(), array( $this->default_code() => true ) ) ) ),
			'post_groups'      => $count( 'post_translations' ),
			'term_groups'      => $count( 'term_translations' ),
			'strings'          => array_sum( array_map( 'count', $this->strings() ) ),
			'url_mode'         => $this->url_mode(),
		);
	}

	/** @return array<mixed> */
	private static function unserialize( string $value ): array {
		if ( ! is_serialized( $value ) ) {
			return array();
		}
		$v = @unserialize( trim( $value ), array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize, WordPress.PHP.NoSilencedErrors.Discouraged -- its data is stored serialized; objects are never created
		return is_array( $v ) ? $v : array();
	}
}
