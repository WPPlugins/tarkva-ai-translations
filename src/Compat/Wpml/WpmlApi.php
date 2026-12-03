<?php

namespace TarkvaAit\Compat\Wpml;

use TarkvaAit\Core\Module;
use TarkvaAit\Language\Catalog;
use TarkvaAit\Language\Language;
use TarkvaAit\Plugin;
use TarkvaAit\Store\Text;

defined( 'ABSPATH' ) || exit;

final class WpmlApi implements Module {

	private Plugin $plugin;

	private int $switches = 0;

	public function register( Plugin $plugin ): void {
		$this->plugin = $plugin;
		if ( ! $plugin->registry()->is_configured() || defined( 'ICL_SITEPRESS_VERSION' ) ) {
			return;
		}
		$lang = $plugin->context()->current();
		if ( $lang && ! defined( 'ICL_LANGUAGE_CODE' ) ) {
			define( 'ICL_LANGUAGE_CODE', self::code( $lang ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- the multilingual plugins' shared constant
			define( 'ICL_LANGUAGE_NAME', $lang->native_name ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- the multilingual plugins' shared constant
		}
		add_filter( 'wpml_current_language', array( $this, 'current_language' ) );
		add_filter( 'wpml_default_language', array( $this, 'default_language' ) );
		add_filter( 'wpml_active_languages', array( $this, 'active_languages' ), 10, 2 );
		add_filter( 'wpml_object_id', array( $this, 'object_id' ), 10, 4 );
		add_filter( 'wpml_element_language_code', array( $this, 'element_language_code' ), 10, 2 );
		add_filter( 'wpml_permalink', array( $this, 'permalink' ), 10, 3 );
		add_filter( 'wpml_home_url', array( $this, 'home_url' ) );
		add_filter( 'wpml_translate_single_string', array( $this, 'translate_single_string' ), 10, 4 );
		add_action( 'wpml_register_single_string', array( $this, 'register_single_string' ), 10, 3 );
		add_action( 'wpml_switch_language', array( $this, 'switch_language' ) );
	}

	public static function code( Language $lang ): string {
		return $lang->is_source() || null === $lang->url_slug ? strtolower( Catalog::get( $lang->locale )['iso'] ) : $lang->url_slug;
	}

	private function by_code( mixed $code ): ?Language {
		if ( ! is_string( $code ) || '' === $code ) {
			return null;
		}
		foreach ( $this->plugin->registry()->all() as $lang ) {
			if ( self::code( $lang ) === $code || $lang->locale === $code ) {
				return $lang;
			}
		}
		return null;
	}

	public function current_language( mixed $unused = null ): ?string {
		$lang = $this->plugin->context()->current();
		return $lang ? self::code( $lang ) : null;
	}

	public function default_language( mixed $unused = null ): ?string {
		$src = $this->plugin->registry()->source();
		return $src ? self::code( $src ) : null;
	}

	/** @return array<string, array<string, mixed>> */
	public function active_languages( mixed $unused = null, mixed $args = array() ): array {
		$out     = array();
		$current = $this->plugin->context()->current();
		$urls    = did_action( 'wp' ) ? $this->plugin->get( 'alternates' )->for_request() : array();
		foreach ( $this->plugin->registry()->public_languages() as $lang ) {
			$code         = self::code( $lang );
			$out[ $code ] = array(
				'id'               => $lang->id,
				'code'             => $code,
				'language_code'    => $code,
				'native_name'      => esc_html( $lang->native_name ),
				'translated_name'  => esc_html( $lang->name ),
				'default_locale'   => $lang->locale,
				'tag'              => $lang->hreflang,
				'active'           => $current && $current->id === $lang->id ? 1 : 0,
				'major'            => 1,
				'encode_url'       => 0,
				'url'              => esc_url_raw( (string) ( $urls[ $lang->id ] ?? $this->plugin->get( 'links' )->in_language( $lang, static fn() => home_url( '/' ) ) ) ),
				'country_flag_url' => '',
				'missing'          => 0,
			);
		}
		return $out;
	}

	/** @param mixed ...$rest */
	public function object_id( mixed $id, mixed ...$rest ): mixed {
		return $id;
	}

	/** @param mixed ...$rest */
	public function element_language_code( mixed $unused = null, mixed ...$rest ): ?string {
		return $this->default_language();
	}

	/** @param mixed ...$rest */
	public function permalink( mixed $url, mixed $code = null, mixed ...$rest ): mixed {
		$lang = $this->by_code( $code ) ?? $this->plugin->context()->current();
		if ( ! is_string( $url ) || ! $lang ) {
			return $url;
		}
		$links  = $this->plugin->get( 'links' );
		$source = $this->plugin->get( 'url_resolver' )->to_source( $url )[0];
		$id     = $this->plugin->get( 'url_resolver' )->post_id( $source );
		if ( $id ) {
			return esc_url_raw( (string) $links->in_language( $lang, static fn() => get_permalink( $id ) ) );
		}
		$path = (string) wp_parse_url( $source, PHP_URL_PATH );
		return esc_url_raw( (string) $links->in_language( $lang, static fn() => home_url( $path ) ) );
	}

	public function home_url( mixed $url = '' ): string {
		return home_url( '/' );
	}

	/** @param mixed ...$rest */
	public function translate_single_string( mixed $original, mixed $domain = '', mixed $name = '', mixed ...$rest ): mixed {
		$lang   = isset( $rest[0] ) && is_string( $rest[0] ) ? ( $this->by_code( $rest[0] ) ?? $this->plugin->context()->current() ) : $this->plugin->context()->current();
		$source = $this->plugin->registry()->source();
		if ( ! is_string( $original ) || ! $lang || ! $source || $lang->is_source() ) {
			return $original;
		}
		$format = $original !== wp_strip_all_tags( $original ) ? Text::FORMAT_HTML : Text::FORMAT_PLAIN;
		$norm   = Text::normalize( $original, $format );
		$map    = $this->strings( $lang->id, $source->id );
		if ( array_key_exists( $norm, $map ) ) {
			return isset( $map[ $norm ] ) ? \TarkvaAit\Store\Kses::html( (string) $map[ $norm ], $original ) : $original;
		}
		$found                                    = $this->plugin->get( 'text_store' )->translations_by_text( array( $original ), $format, $source->id, $lang->id );
		$this->string_maps[ $lang->id ][ $norm ] = $found[ $norm ] ?? null;
		return isset( $found[ $norm ] ) ? \TarkvaAit\Store\Kses::html( (string) $found[ $norm ], $original ) : $original;
	}

	/** @var array<int, array<string, ?string>> */
	private array $string_maps = array();

	/** @return array<string, ?string> */
	private function strings( int $lang_id, int $source_lang_id ): array {
		if ( ! isset( $this->string_maps[ $lang_id ] ) ) {
			global $wpdb;
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT s.text source, t.text translation FROM %i o JOIN %i s ON s.id = o.source_id LEFT JOIN %i t ON t.source_id = s.id AND t.lang_id = %d AND t.context_id = 0 AND t.form = 0 AND t.status IN (1,2,3,4,5) WHERE o.object_type = %d AND o.kind = %d AND s.lang_id = %d', \TarkvaAit\Store\Schema::table( 'object_strings' ), \TarkvaAit\Store\Schema::table( 'sources' ), \TarkvaAit\Store\Schema::table( 'translations' ), $lang_id, \TarkvaAit\Store\TextStore::OBJ_EXT, self::STRINGS_KIND, $source_lang_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- plugin-owned tables; values bound through prepare()
			$map  = array();
			foreach ( (array) $rows as $r ) {
				$map[ (string) $r->source ] = null === $r->translation ? null : (string) $r->translation;
			}
			$this->string_maps[ $lang_id ] = $map;
		}
		return $this->string_maps[ $lang_id ];
	}

	public const STRINGS_KIND = 4;

	/** @param mixed ...$rest */
	public function register_single_string( mixed $context, mixed $name = '', mixed $value = '', mixed ...$rest ): void {
		$source = $this->plugin->registry()->source();
		if ( ! is_string( $value ) || ! $source || ! Text::is_translatable( Text::normalize( $value, Text::FORMAT_PLAIN ) ) ) {
			return;
		}
		$seen = 'wpmlreg:' . md5( (string) $context . "\0" . $value );
		if ( wp_cache_get( $seen, 'tarkva_ait' ) || \TarkvaAit\Store\RecordingGuard::volatile( $value ) || in_array( 'wpml:' . $context, \TarkvaAit\Store\RecordingGuard::paused(), true ) ) {
			return;
		}
		wp_cache_set( $seen, 1, 'tarkva_ait', DAY_IN_SECONDS );
		$format = Text::format_of( $value );
		$store  = $this->plugin->get( 'text_store' );
		$hash   = Text::hash( Text::normalize( $value, $format ), $format, $source->id );
		if ( ! $store->source_id_by_hash( $hash ) && ! \TarkvaAit\Store\RecordingGuard::allow( 'wpml:' . $context ) ) {
			return;
		}
		$sid = $store->source_id( $value, $format, $source->id );
		$this->remember_string( (string) $context, $sid );
		foreach ( $this->plugin->registry()->targets() as $lang ) {
			if ( ! $store->translation( $sid, $lang->id ) ) {
				$this->plugin->get( 'queue' )->enqueue_once( $sid, $lang->id, \TarkvaAit\Queue\QueueStore::KIND_TEXT, \TarkvaAit\Queue\QueueStore::PRIO_SHORT, array( 'type' => 'string', 'field' => (string) $context . '/' . (string) $name ) );
			}
		}
	}

	private function remember_string( string $context, int $source_id ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (object_type, object_id, kind, source_id, updated_at) VALUES (%d, %d, %d, %d, %s)', \TarkvaAit\Store\Schema::table( 'object_strings' ), \TarkvaAit\Store\TextStore::OBJ_EXT, (int) crc32( 'wpml:' . $context ), self::STRINGS_KIND, $source_id, current_time( 'mysql', true ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- plugin-owned table; values bound through prepare()
	}

	public function switch_language( mixed $code = null ): void {
		$lang = $this->by_code( $code );
		if ( $lang ) {
			$this->plugin->context()->switch_to( $lang );
			++$this->switches;
		} elseif ( $this->switches > 0 ) {
			$this->plugin->context()->restore();
			--$this->switches;
		}
	}
}
