<?php

namespace TarkvaAit\Import\Linked;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- reads another plugin's tables (no API exists when it is inactive); values always go through $wpdb->prepare().

final class WpmlData implements LinkedData {
	private const STRING_COMPLETE = 10;

	/** @var array<string, array{locale:string, name:string}>|null */
	private ?array $langs = null;

	public function id(): string {
		return 'wpml';
	}

	public function label(): string {
		return 'WPML';
	}

	private function table( string $name ): string {
		global $wpdb;
		return $wpdb->prefix . 'icl_' . $name;
	}

	private function has_table( string $name ): bool {
		global $wpdb;
		$t = $this->table( $name );
		return $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $t ) ) ) === $t;
	}

	public function detect(): bool {
		return '' !== $this->default_code() && $this->has_table( 'translations' ) && count( $this->languages() ) > 1;
	}

	public function is_active(): bool {
		return defined( 'ICL_SITEPRESS_VERSION' );
	}

	/** @return array<string, mixed> */
	private function settings(): array {
		$s = get_option( 'icl_sitepress_settings' );
		return is_array( $s ) ? $s : array();
	}

	public function kept(): array {
		$s    = $this->settings();
		$none = static fn( mixed $list ): array => array_map( 'strval', array_keys( array_filter( (array) $list, static fn( $mode ): bool => 0 === (int) $mode ) ) );
		return array(
			'post_types' => $none( $s['custom_posts_sync_option'] ?? array() ),
			'taxonomies' => $none( $s['taxonomies_sync_option'] ?? array() ),
		);
	}

	public function default_code(): string {
		return (string) ( $this->settings()['default_language'] ?? '' );
	}

	public function languages(): array {
		global $wpdb;
		if ( null !== $this->langs ) {
			return $this->langs;
		}
		$this->langs = array();
		if ( ! $this->has_table( 'languages' ) ) {
			return $this->langs;
		}
		$rows  = $this->has_table( 'locale_map' )
			? $wpdb->get_results( $wpdb->prepare( 'SELECT l.code, l.english_name, COALESCE(m.locale, l.default_locale) AS locale FROM %i l LEFT JOIN %i m ON m.code = l.code WHERE l.active = 1 ORDER BY l.id', $this->table( 'languages' ), $this->table( 'locale_map' ) ) )
			: $wpdb->get_results( $wpdb->prepare( 'SELECT code, english_name, default_locale AS locale FROM %i WHERE active = 1 ORDER BY id', $this->table( 'languages' ) ) );
		$order = array_map( 'strval', (array) ( $this->settings()['languages_order'] ?? array() ) );
		$found = array();
		foreach ( (array) $rows as $r ) {
			if ( '' !== (string) $r->locale ) {
				$found[ (string) $r->code ] = array( 'locale' => (string) $r->locale, 'name' => (string) $r->english_name );
			}
		}
		foreach ( $order as $code ) {
			if ( isset( $found[ $code ] ) ) {
				$this->langs[ $code ] = $found[ $code ];
			}
		}
		$this->langs += $found;
		return $this->langs;
	}

	public function url_mode(): array {
		$s = $this->settings();
		return array(
			'directory'            => 1 === (int) ( $s['language_negotiation_type'] ?? 1 ),
			'default_in_directory' => 1 === (int) ( $s['language_negotiation_type'] ?? 1 ) && ! empty( $s['urls']['directory_for_default_language'] ),
		);
	}

	public function post_groups( int $after, int $limit ): array {
		global $wpdb;
		$posts = $wpdb->esc_like( 'post_' ) . '%';
		$trids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT trid FROM %i WHERE element_type LIKE %s AND trid > %d ORDER BY trid LIMIT %d', $this->table( 'translations' ), $posts, $after, $limit ) ) );
		if ( ! $trids ) {
			return array();
		}
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT trid, language_code, element_id FROM %i WHERE element_type LIKE %s AND element_id IS NOT NULL AND trid IN (' . implode( ',', array_fill( 0, count( $trids ), '%d' ) ) . ')', array_merge( array( $this->table( 'translations' ), $posts ), $trids ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- a list of %d placeholders
		return $this->collect( (array) $rows, $trids );
	}

	public function term_groups(): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT t.trid, t.language_code, tt.term_id AS element_id FROM %i t JOIN %i tt ON tt.term_taxonomy_id = t.element_id WHERE t.element_type LIKE %s', $this->table( 'translations' ), $wpdb->term_taxonomy, $wpdb->esc_like( 'tax_' ) . '%' ) );
		return $this->collect( (array) $rows, null );
	}

	/**
	 * @param object[] $rows
	 * @param int[]|null $order
	 * @return array<int, array<string, int>>
	 */
	private function collect( array $rows, ?array $order ): array {
		$langs  = $this->languages();
		$groups = array();
		foreach ( $order ?? array() as $trid ) {
			$groups[ $trid ] = array();
		}
		foreach ( $rows as $r ) {
			if ( isset( $langs[ (string) $r->language_code ] ) && (int) $r->element_id > 0 ) {
				$groups[ (int) $r->trid ][ (string) $r->language_code ] = (int) $r->element_id;
			}
		}
		return $groups;
	}

	public function strings(): array {
		global $wpdb;
		if ( ! $this->has_table( 'strings' ) || ! $this->has_table( 'string_translations' ) ) {
			return array();
		}
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT s.value AS original, st.language, st.value AS translation FROM %i s JOIN %i st ON st.string_id = s.id AND st.status = %d WHERE s.language = %s AND st.value IS NOT NULL', $this->table( 'strings' ), $this->table( 'string_translations' ), self::STRING_COMPLETE, $this->default_code() ) );
		$out  = array();
		foreach ( (array) $rows as $r ) {
			if ( '' !== (string) $r->original && '' !== (string) $r->translation ) {
				$out[ (string) $r->language ][] = array( (string) $r->original, (string) $r->translation );
			}
		}
		return $out;
	}

	public function menus(): array {
		return array();
	}

	public function other_language_posts(): array {
		global $wpdb;
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT t.element_id FROM %i t JOIN %i p ON p.ID = t.element_id AND p.post_status = 'publish' WHERE t.element_type LIKE %s AND t.language_code <> %s", $this->table( 'translations' ), $wpdb->posts, $wpdb->esc_like( 'post_' ) . '%', $this->default_code() ) ) );
	}

	public function describe(): array {
		global $wpdb;
		$t     = $this->table( 'translations' );
		$count = static fn( string $like ) => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(DISTINCT trid) FROM %i WHERE element_type LIKE %s', $t, $like ) );
		return array(
			'active'           => $this->is_active(),
			'default_language' => $this->default_code(),
			'languages'        => array_map( static fn( array $l ) => $l['locale'], $this->languages() ),
			'target_languages' => array_values( array_map( static fn( array $l ) => $l['locale'], array_diff_key( $this->languages(), array( $this->default_code() => true ) ) ) ),
			'post_groups'      => $count( 'post\_%' ),
			'term_groups'      => $count( 'tax\_%' ),
			'strings'          => array_sum( array_map( 'count', $this->strings() ) ),
			'url_mode'         => $this->url_mode(),
		);
	}
}
