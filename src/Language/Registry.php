<?php

namespace TarkvaAit\Language;

use InvalidArgumentException;
use TarkvaAit\Store\Schema;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- plugin-owned tables (Schema::table()); values always go through $wpdb->prepare().

final class Registry {

	private const CACHE_GROUP = 'tarkva_ait';
	private const CACHE_KEY   = 'languages_v2';

	private const RESERVED_SLUGS = array( 'wp-admin', 'wp-content', 'wp-includes', 'wp-json', 'feed', 'page', 'comments', 'search', 'author', 'embed', 'trackback' );

	/** @var Language[]|null */
	private ?array $languages = null;

	/** @return Language[] */
	public function all(): array {
		if ( null === $this->languages ) {
			$cached = wp_cache_get( self::CACHE_KEY, self::CACHE_GROUP );
			if ( ! is_array( $cached ) ) {
				$cached = $this->load();
				wp_cache_set( self::CACHE_KEY, $cached, self::CACHE_GROUP );
			}
			$this->languages = $cached;
		}
		return $this->languages;
	}

	public function source(): ?Language {
		foreach ( $this->all() as $lang ) {
			if ( $lang->is_source() ) {
				return $lang;
			}
		}
		return null;
	}

	/** @return Language[] */
	public function targets( bool $active_only = false ): array {
		return array_filter(
			$this->all(),
			static fn( Language $l ) => ! $l->is_source() && Language::STATUS_DISABLED !== $l->status && ( ! $active_only || $l->is_active() )
		);
	}

	/** @return Language[] */
	public function public_languages(): array {
		return array_filter( $this->all(), static fn( Language $l ) => $l->is_public() );
	}

	public function is_configured(): bool {
		return null !== $this->source() && array() !== $this->targets();
	}

	public function by_id( int $id ): ?Language {
		return $this->all()[ $id ] ?? null;
	}

	public function by_locale( string $locale ): ?Language {
		foreach ( $this->all() as $lang ) {
			if ( $lang->locale === $locale ) {
				return $lang;
			}
		}
		return null;
	}

	public function by_url_slug( string $slug ): ?Language {
		foreach ( $this->all() as $lang ) {
			if ( null !== $lang->url_slug && $lang->url_slug === $slug ) {
				return $lang;
			}
		}
		return null;
	}

	/** @param array{url_slug?:string|null,hreflang?:string,hreflang_aliases?:string[],name?:string,native_name?:string,rtl?:bool,status?:int,settings?:array} $args */
	public function add( string $locale, int $role, array $args = array() ): Language {
		global $wpdb;

		if ( ! preg_match( '/^[A-Za-z]{2,3}([_-][A-Za-z0-9]{2,8})*$/', $locale ) ) {
			throw new InvalidArgumentException( esc_html( sprintf( /* translators: %s: locale code */ __( 'Invalid locale code: %s', 'tarkva-ai-translations' ), $locale ) ) );
		}
		if ( $this->by_locale( $locale ) ) {
			throw new InvalidArgumentException( esc_html( sprintf( /* translators: %s: locale code */ __( 'Language %s is already configured.', 'tarkva-ai-translations' ), $locale ) ) );
		}
		if ( Language::ROLE_SOURCE === $role && $this->source() ) {
			throw new InvalidArgumentException( esc_html__( 'A source language is already configured. Changing it is a migration (wp tarkva-ait migrate-source).', 'tarkva-ai-translations' ) );
		}

		$cat      = Catalog::get( $locale );
		$url_slug = Language::ROLE_SOURCE === $role ? null : ( $args['url_slug'] ?? $this->suggest_url_slug( $locale ) );
		if ( null !== $url_slug ) {
			$url_slug = $this->validate_url_slug( $url_slug );
		}

		$row = array(
			'locale'           => $locale,
			'url_slug'         => $url_slug,
			'hreflang'         => $args['hreflang'] ?? $cat['hreflang'],
			'hreflang_aliases' => implode( ',', $args['hreflang_aliases'] ?? array() ),
			'name'             => $args['name'] ?? $cat['name'],
			'native_name'      => $args['native_name'] ?? $cat['native'],
			'direction'        => ( $args['rtl'] ?? ( 'rtl' === $cat['dir'] ) ) ? 1 : 0,
			'role'             => $role,
			'status'           => Language::ROLE_SOURCE === $role ? Language::STATUS_ACTIVE : ( $args['status'] ?? Language::STATUS_HIDDEN ),
			'sort_order'       => count( $this->all() ),
			'settings'         => wp_json_encode( $args['settings'] ?? array() ),
		);

		$wpdb->insert( Schema::table( 'languages' ), $row );
		if ( ! $wpdb->insert_id ) {
			throw new InvalidArgumentException( esc_html( $wpdb->last_error ?: __( 'Could not save the language.', 'tarkva-ai-translations' ) ) );
		}
		$id = (int) $wpdb->insert_id;
		$this->flush();

		do_action( 'tarkva_ait_language_added', $this->by_id( $id ) );
		return $this->by_id( $id );
	}

	public function relabel_source( string $locale ): Language {
		global $wpdb;
		$source = $this->source();
		if ( ! $source ) {
			throw new InvalidArgumentException( esc_html__( 'No default language is set up yet.', 'tarkva-ai-translations' ) );
		}
		if ( $source->locale === $locale ) {
			return $source;
		}
		if ( $this->by_locale( $locale ) ) {
			throw new InvalidArgumentException( esc_html__( 'That language is one of your translation languages. Remove it there first.', 'tarkva-ai-translations' ) );
		}
		if ( ! preg_match( '/^[A-Za-z]{2,3}([_-][A-Za-z0-9]{2,8})*$/', $locale ) ) {
			throw new InvalidArgumentException( esc_html( sprintf( /* translators: %s: locale code */ __( 'Invalid locale code: %s', 'tarkva-ai-translations' ), $locale ) ) );
		}
		$cat      = Catalog::get( $locale );
		$settings = $source->settings;
		unset( $settings['nplurals'], $settings['plural'] );
		$wpdb->update(
			Schema::table( 'languages' ),
			array(
				'locale'      => $locale,
				'hreflang'    => $cat['hreflang'],
				'name'        => $cat['name'],
				'native_name' => $cat['native'],
				'direction'   => 'rtl' === $cat['dir'] ? 1 : 0,
				'settings'    => wp_json_encode( $settings ),
			),
			array( 'id' => $source->id )
		);
		$this->flush();
		$lang = $this->by_id( $source->id );
		do_action( 'tarkva_ait_source_relabelled', $lang, $source->locale );
		do_action( 'tarkva_ait_language_added', $lang );
		return $lang;
	}

	/** @param array<string, mixed> $changes */
	public function update( int $id, array $changes ): Language {
		global $wpdb;
		$lang = $this->by_id( $id );
		if ( ! $lang ) {
			throw new InvalidArgumentException( esc_html__( 'Unknown language.', 'tarkva-ai-translations' ) );
		}

		$row = array();
		if ( array_key_exists( 'url_slug', $changes ) && ! $lang->is_source() ) {
			$new = $this->validate_url_slug( (string) $changes['url_slug'], $id );
			if ( $new !== $lang->url_slug ) {
				$row['url_slug'] = $new;
				$history                       = (array) ( $lang->settings['url_slug_history'] ?? array() );
				$history[]                     = $lang->url_slug;
				$changes['settings']           = array_merge( $lang->settings, $changes['settings'] ?? array() );
				$changes['settings']['url_slug_history'] = array_values( array_unique( array_filter( $history ) ) );
			}
		}
		foreach ( array( 'hreflang', 'name', 'native_name' ) as $k ) {
			if ( isset( $changes[ $k ] ) ) {
				$row[ $k ] = sanitize_text_field( (string) $changes[ $k ] );
			}
		}
		if ( isset( $changes['hreflang_aliases'] ) ) {
			$row['hreflang_aliases'] = implode( ',', array_map( 'sanitize_key', (array) $changes['hreflang_aliases'] ) );
		}
		if ( isset( $changes['rtl'] ) ) {
			$row['direction'] = $changes['rtl'] ? 1 : 0;
		}
		if ( isset( $changes['status'] ) && ! $lang->is_source() ) {
			$row['status'] = in_array( (int) $changes['status'], array( Language::STATUS_ACTIVE, Language::STATUS_HIDDEN, Language::STATUS_DISABLED ), true ) ? (int) $changes['status'] : $lang->status;
		}
		if ( isset( $changes['sort_order'] ) ) {
			$row['sort_order'] = (int) $changes['sort_order'];
		}
		if ( isset( $changes['settings'] ) ) {
			$row['settings'] = wp_json_encode( array_merge( $lang->settings, (array) $changes['settings'] ) );
		}

		if ( $row ) {
			$wpdb->update( Schema::table( 'languages' ), $row, array( 'id' => $id ) );
			$this->flush();
			do_action( 'tarkva_ait_language_updated', $this->by_id( $id ), $lang );
		}
		return $this->by_id( $id );
	}

	public function change_source( int $new_source_id, string $old_source_slug ): void {
		global $wpdb;
		$new = $this->by_id( $new_source_id );
		$old = $this->source();
		if ( ! $new || ! $old || $new->is_source() ) {
			throw new InvalidArgumentException( esc_html__( 'Choose a configured target language as the new source.', 'tarkva-ai-translations' ) );
		}
		$slug  = $this->validate_url_slug( $old_source_slug, $new->id );
		$table = Schema::table( 'languages' );
		$old_settings = $old->settings;
		$old_settings['url_slug_history'] = array_values( array_diff( (array) ( $old_settings['url_slug_history'] ?? array() ), array( $slug ) ) );
		$new_settings = $new->settings;
		$new_settings['url_slug_history'] = array_values( array_unique( array_filter( array_merge( (array) ( $new_settings['url_slug_history'] ?? array() ), array( (string) $new->url_slug ) ) ) ) );
		$wpdb->update( $table, array( 'role' => Language::ROLE_TARGET, 'url_slug' => $slug, 'status' => Language::STATUS_ACTIVE, 'settings' => wp_json_encode( $old_settings ) ), array( 'id' => $old->id ) );
		$wpdb->update( $table, array( 'role' => Language::ROLE_SOURCE, 'url_slug' => null, 'status' => Language::STATUS_ACTIVE, 'settings' => wp_json_encode( $new_settings ) ), array( 'id' => $new->id ) );
		$this->flush();
		do_action( 'tarkva_ait_language_updated', $this->by_id( $new->id ), $new );
	}

	public function remove( int $id ): void {
		global $wpdb;
		$lang = $this->by_id( $id );
		if ( ! $lang ) {
			return;
		}
		if ( $lang->is_source() ) {
			throw new InvalidArgumentException( esc_html__( 'The source language cannot be removed.', 'tarkva-ai-translations' ) );
		}
		$wpdb->delete( Schema::table( 'languages' ), array( 'id' => $id ) );
		$this->flush();
		do_action( 'tarkva_ait_language_removed', $lang );
	}

	public function reset_runtime(): void {
		$this->languages = null;
	}

	public function flush(): void {
		$this->languages = null;
		wp_cache_delete( self::CACHE_KEY, self::CACHE_GROUP );
		delete_option( 'tarkva_ait_languages_cache' );
	}

	private function validate_url_slug( string $slug, int $ignore_id = 0 ): string {
		$slug = strtolower( trim( $slug, " /\t\n" ) );
		if ( '' === $slug || ! preg_match( '/^[a-z0-9][a-z0-9_-]{0,63}$/', $slug ) ) {
			throw new InvalidArgumentException( esc_html( sprintf( /* translators: %s: URL slug */ __( 'Invalid URL slug "%s": use letters, digits, - or _.', 'tarkva-ai-translations' ), $slug ) ) );
		}
		if ( in_array( $slug, self::RESERVED_SLUGS, true ) ) {
			throw new InvalidArgumentException( esc_html( sprintf( /* translators: %s: URL slug */ __( 'The URL slug "%s" is reserved by WordPress.', 'tarkva-ai-translations' ), $slug ) ) );
		}
		$other = $this->by_url_slug( $slug );
		if ( $other && $other->id !== $ignore_id ) {
			throw new InvalidArgumentException( esc_html( sprintf( /* translators: 1: URL slug, 2: locale */ __( 'The URL slug "%1$s" is already used by %2$s.', 'tarkva-ai-translations' ), $slug, $other->locale ) ) );
		}
		$taken = self::site_path_using( $slug );
		if ( '' !== $taken ) {
			/* translators: 1: URL slug, 2: what already uses the address, e.g. a page title */
			throw new InvalidArgumentException( esc_html( sprintf( __( 'The URL slug "%1$s" is already used on this site by %2$s. Choose another slug, or that content would no longer be reachable.', 'tarkva-ai-translations' ), $slug, $taken ) ) );
		}
		return $slug;
	}

	private static function site_path_using( string $slug ): string {
		global $wpdb, $wp_rewrite;
		$types = array_values( get_post_types( array( 'public' => true ) ) );
		if ( $types ) {
			$title = $wpdb->get_var( $wpdb->prepare( 'SELECT post_title FROM %i WHERE post_name = %s AND post_parent = 0 AND post_status IN (\'publish\', \'private\', \'future\') AND post_type IN (' . implode( ',', array_fill( 0, count( $types ), '%s' ) ) . ') LIMIT 1', array_merge( array( $wpdb->posts, $slug ), $types ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- one lookup when a language slug is set; placeholders built for the type list.
			if ( null !== $title ) {
				return '"' . (string) $title . '"';
			}
		}
		$bases = array();
		foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $type ) {
			if ( $type->has_archive ) {
				$bases[ $type->name . ' archive' ] = '/' . ( is_string( $type->has_archive ) ? $type->has_archive : (string) ( $type->rewrite['slug'] ?? $type->name ) );
			}
		}
		if ( is_object( $wp_rewrite ) ) {
			foreach ( (array) $wp_rewrite->extra_permastructs as $name => $struct ) {
				$bases[ (string) $name ] = (string) ( is_array( $struct ) ? ( $struct['struct'] ?? '' ) : $struct );
			}
		}
		foreach ( $bases as $name => $struct ) {
			$first = strtolower( (string) strtok( ltrim( str_replace( (string) ( $wp_rewrite->front ?? '' ), '/', $struct ), '/' ), '/' ) );
			if ( $first === $slug ) {
				/* translators: %s: permalink base name, e.g. product_cat */
				return sprintf( __( 'the "%s" addresses', 'tarkva-ai-translations' ), $name );
			}
		}
		return '';
	}

	private function suggest_url_slug( string $locale ): string {
		$slug  = Catalog::suggest_url_slug( $locale );
		$other = $this->by_url_slug( $slug );
		return $other && $other->locale !== $locale ? strtolower( str_replace( '_', '-', $locale ) ) : $slug;
	}

	/** @return Language[] */
	private function load(): array {
		$mirror = get_option( 'tarkva_ait_languages_cache' );
		if ( is_array( $mirror ) ) {
			return self::hydrate( array_map( static fn( $row ) => (object) $row, $mirror ) );
		}
		if ( ! get_option( Schema::OPTION ) ) {
			return array();
		}
		global $wpdb;
		$table = Schema::table( 'languages' );
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY role ASC, sort_order ASC, id ASC', $table ) );
		$out  = self::hydrate( (array) $rows );
		if ( null === $wpdb->last_error || '' === $wpdb->last_error ) {
			update_option( 'tarkva_ait_languages_cache', array_map( static fn( $r ) => (array) $r, (array) $rows ), true );
		}
		return $out;
	}

	/**
	 * @param object[] $rows
	 * @return Language[]
	 */
	private static function hydrate( array $rows ): array {
		$base  = static fn( object $row ): string => strtolower( (string) strtok( (string) $row->locale, '_-' ) );
		$count = array_count_values( array_map( $base, $rows ) );
		$out   = array();
		foreach ( $rows as $row ) {
			$lang             = Language::from_row( $row, $count[ $base( $row ) ] > 1 );
			$out[ $lang->id ] = $lang;
		}
		return $out;
	}
}
