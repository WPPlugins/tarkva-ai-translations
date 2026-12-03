<?php

namespace TarkvaAit\Import\TranslatePress;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- the importer reads the source plugin's tables (no API exists for them) and writes plugin-owned tables (Schema::table()); values always go through $wpdb->prepare().

final class TrpData {
	public const NOT_TRANSLATED        = 0;
	public const MACHINE_TRANSLATED    = 1;
	public const HUMAN_REVIEWED        = 2;
	public const SIMILAR_TRANSLATED    = 3;
	public const FROM_LANGUAGE_FILE    = 4;
	public const BLOCK_TYPE_REGULAR    = 0;
	public const BLOCK_TYPE_ACTIVE     = 1;
	public const BLOCK_TYPE_DEPRECATED = 2;

	private const MIGRATION_OPTIONS = array( 'trp_updated_database_gettext_tables_optimization', 'trp_updated_database_gettext_runtime_status_update', 'trp_updated_database_gettext_original_lookup_hash' );

	/** @var string[]|null */
	private ?array $tables = null;

	/** @var array<string, array<string, object>> */
	private array $columns = array();

	public function prefix(): string {
		global $wpdb;
		return $wpdb->prefix . 'trp_';
	}

	/** @return array<string, mixed> */
	public function settings(): array {
		$s = get_option( 'trp_settings', array() );
		return is_array( $s ) ? $s : array();
	}

	/** @return array<string, mixed> */
	public function advanced(): array {
		$s = get_option( 'trp_advanced_settings', array() );
		return is_array( $s ) ? $s : array();
	}

	public function version(): string {
		return (string) get_option( 'trp_plugin_version', '' );
	}

	public function is_active(): bool {
		$active = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}
		foreach ( $active as $plugin ) {
			if ( str_starts_with( (string) $plugin, 'translatepress-multilingual/' ) ) {
				return true;
			}
		}
		return false;
	}

	public function default_language(): string {
		return (string) ( $this->settings()['default-language'] ?? '' );
	}

	/** @return string[] */
	public function target_languages(): array {
		$default = $this->default_language();
		$all     = array_map( 'strval', (array) ( $this->settings()['translation-languages'] ?? array() ) );
		return array_values( array_filter( $all, static fn( $l ) => '' !== $l && $l !== $default ) );
	}

	/** @return string[] */
	public function publish_languages(): array {
		$s = $this->settings();
		return array_map( 'strval', (array) ( $s['publish-languages'] ?? $s['translation-languages'] ?? array() ) );
	}

	/** @return array<string, string> */
	public function url_slugs(): array {
		return array_map( 'strval', (array) ( $this->settings()['url-slugs'] ?? array() ) );
	}

	/** @return string[] */
	public function tables(): array {
		if ( null === $this->tables ) {
			global $wpdb;
			$rows         = (array) $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $this->prefix() ) . '%' ) );
			$this->tables = array_values( array_filter( array_map( 'strval', $rows ), array( self::class, 'valid_table_name' ) ) );
		}
		return $this->tables;
	}

	public function has_table( string $table ): bool {
		return in_array( $table, $this->tables(), true );
	}

	/** @return array<string, string> */
	public function dictionary_tables(): array {
		$out    = array();
		$prefix = $this->prefix() . 'dictionary_' . strtolower( $this->default_language() ) . '_';
		foreach ( $this->target_languages() as $locale ) {
			$t = $prefix . strtolower( $locale );
			if ( $this->has_table( $t ) ) {
				$out[ $locale ] = $t;
			}
		}
		return $out;
	}

	/** @return array<string, string> */
	public function gettext_tables(): array {
		$out = array();
		foreach ( array_merge( array( $this->default_language() ), $this->target_languages() ) as $locale ) {
			$t = $this->prefix() . 'gettext_' . strtolower( $locale );
			if ( '' !== $locale && $this->has_table( $t ) ) {
				$out[ $locale ] = $t;
			}
		}
		return $out;
	}

	/** @return string[] */
	public function orphan_tables(): array {
		$known = array_merge( array_values( $this->dictionary_tables() ), array_values( $this->gettext_tables() ) );
		$out   = array();
		foreach ( $this->tables() as $t ) {
			if ( preg_match( '/^' . preg_quote( $this->prefix(), '/' ) . '(dictionary|gettext)_/', $t ) && ! in_array( $t, $known, true ) && ! preg_match( '/_original_(strings|meta)$|_originals_dedup_map$/', $t ) ) {
				$out[] = $t;
			}
		}
		return $out;
	}

	/** @return array<string, object> */
	public function columns( string $table ): array {
		if ( ! isset( $this->columns[ $table ] ) ) {
			global $wpdb;
			$this->columns[ $table ] = array();
			if ( $this->has_table( $table ) ) {
				foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $table ) ) as $c ) {
					$this->columns[ $table ][ (string) $c->Field ] = $c;
				}
			}
		}
		return $this->columns[ $table ];
	}

	public function has_column( string $table, string $column ): bool {
		return isset( $this->columns( $table )[ $column ] );
	}

	/** @param string[] $candidates */
	public function find_column( string $table, array $candidates ): ?string {
		foreach ( $candidates as $c ) {
			if ( $this->has_column( $table, $c ) ) {
				return $c;
			}
		}
		return null;
	}

	/** @return array<string, int> */
	public function status_counts( string $table ): array {
		global $wpdb;
		if ( ! $this->has_column( $table, 'status' ) ) {
			return array( 'rows' => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table ) ) );
		}
		$out = array( 'rows' => 0 );
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT status, COUNT(*) n FROM %i GROUP BY status', $table ) ) as $r ) {
			$out['status_' . (int) $r->status ] = (int) $r->n;
			$out['rows']                       += (int) $r->n;
		}
		return $out;
	}

	public function row_count( string $table ): int {
		global $wpdb;
		return $this->has_table( $table ) ? (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table ) ) : 0;
	}

	/** @return array<string, string> */
	public function pending_migrations(): array {
		$out = array();
		foreach ( self::MIGRATION_OPTIONS as $opt ) {
			$v = get_option( $opt, null );
			if ( 'no' === $v ) {
				$out[ $opt ] = 'no';
			}
		}
		foreach ( array( 'post_type_and_tax', 'post_meta', 'term_meta' ) as $part ) {
			$opt = 'trp_migrate_old_slug_to_new_parent_and_translate_slug_table_' . $part . '_284';
			if ( 'no' === get_option( $opt, null ) ) {
				$out[ $opt ] = 'no';
			}
		}
		return $out;
	}

	/** @return array<int, int> */
	public function post_parents(): array {
		global $wpdb;
		$table = $this->prefix() . 'original_meta';
		if ( ! $this->has_table( $table ) || ! $this->has_column( $table, 'meta_key' ) ) {
			return array();
		}
		$out = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT original_id, meta_value FROM %i WHERE meta_key = %s', $table, 'post_parent_id' ) ) as $r ) {
			$out[ (int) $r->original_id ] = (int) $r->meta_value;
		}
		return $out;
	}

	/**
	 * @param string[] $languages
	 * @return array<string, array{hreflang:string, aliases:string[]}>
	 */
	public static function hreflang_map( array $languages, string $remove = '' ): array {
		$iso_fix = static fn( string $code ): string => 'bel' === $code ? 'be' : $code;
		$country = array();
		$region  = array();
		$seen    = array();
		foreach ( $languages as $lang ) {
			if ( 'remove_country_locale' !== $remove ) {
				$country[ $lang ] = $iso_fix( str_replace( '_', '-', str_replace( array( '_formal', '_informal' ), '', $lang ) ) );
			}
			if ( 'remove_region_independent_locale' !== $remove ) {
				$base = $iso_fix( (string) strtok( $lang, '_' ) );
				if ( '' !== $base && ! in_array( $base, $seen, true ) ) {
					$seen[]          = $base;
					$region[ $lang ] = $base;
				}
			}
		}
		$out = array();
		foreach ( $languages as $lang ) {
			$codes = array();
			if ( isset( $country[ $lang ] ) ) {
				$codes[] = $country[ $lang ];
			}
			if ( isset( $region[ $lang ] ) && ! in_array( $region[ $lang ], $country, true ) ) {
				$codes[] = $region[ $lang ];
			}
			if ( ! $codes ) {
				continue;
			}
			$out[ $lang ] = array(
				'hreflang' => $codes[0],
				'aliases'  => array_slice( $codes, 1 ),
			);
		}
		return $out;
	}

	public static function valid_table_name( string $name ): bool {
		return (bool) preg_match( '/^[A-Za-z0-9_$-]+$/', $name );
	}
}
