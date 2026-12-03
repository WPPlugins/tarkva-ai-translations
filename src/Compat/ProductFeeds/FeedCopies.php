<?php

namespace TarkvaAit\Compat\ProductFeeds;

use TarkvaAit\Core\Module;
use TarkvaAit\Language\Language;
use TarkvaAit\Plugin;
use TarkvaAit\Store\Schema;
use TarkvaAit\Store\Text;

defined( 'ABSPATH' ) || exit;

final class FeedCopies implements Module {

	public const OPTION = 'tarkva_ait_feed_copies';

	public const HOOK = 'tarkva_ait_feed_copies';

	private const STATE = 'tarkva_ait_feed_copies_state';

	private const FOLDER = 'tarkva-ai-translations/feeds';

	private const TYPES = array( 'xml', 'csv', 'tsv', 'txt' );

	public const KIND = 6;

	private Plugin $plugin;

	/** @var array<string, string> */
	private array $memo = array();

	/** @var array<string, int>|null */
	private ?array $dictionary = null;

	public function register( Plugin $plugin ): void {
		$this->plugin = $plugin;
		if ( ! $plugin->registry()->is_configured() ) {
			return;
		}
		add_action( self::HOOK, array( $this, 'run' ) );
		add_action( 'update_option_' . self::OPTION, array( self::class, 'schedule' ) );
		add_action( 'add_option_' . self::OPTION, array( self::class, 'schedule' ) );
	}

	public static function schedule(): void {
		wp_clear_scheduled_hook( self::HOOK );
		if ( get_option( self::OPTION ) ) {
			wp_schedule_event( time(), 'hourly', self::HOOK );
			spawn_cron();
		}
	}

	/** @return list<array{0: Language, 1: string}> */
	private function lines(): array {
		$out = array();
		foreach ( (array) get_option( self::OPTION, array() ) as $line ) {
			$parts = preg_split( '/\s+/', trim( (string) $line ), 2 ) ?: array();
			$lang  = isset( $parts[1] ) ? $this->plugin->registry()->by_url_slug( $parts[0] ) : null;
			if ( $lang && ! $lang->is_source() ) {
				$out[] = array( $lang, $parts[1] );
			}
		}
		return $out;
	}

	public static function address( string $slug, string $source ): string {
		$uploads = wp_upload_dir();
		return trailingslashit( (string) $uploads['baseurl'] ) . self::FOLDER . '/' . rawurlencode( $slug ) . '/' . self::file_name( $source );
	}

	private static function file_name( string $source ): string {
		$name = sanitize_file_name( wp_basename( (string) wp_parse_url( $source, PHP_URL_PATH ) ) );
		if ( '' === $name || in_array( strtolower( pathinfo( $name, PATHINFO_EXTENSION ) ), self::TYPES, true ) ) {
			return $name;
		}
		return sanitize_file_name( pathinfo( $name, PATHINFO_FILENAME ) . '.xml' );
	}

	/** @return array<string, array{time: int, status: string}> */
	public static function state(): array {
		return (array) get_option( self::STATE, array() );
	}

	public function run(): void {
		$state = self::state();
		add_filter( 'tarkva_ait_html_record', '__return_false', PHP_INT_MAX );
		add_filter( 'tarkva_ait_gettext_record', '__return_false', PHP_INT_MAX );
		foreach ( $this->lines() as [ $lang, $source ] ) {
			FeedQueue::missing( $this->plugin, $lang );
			$address           = self::address( (string) $lang->url_slug, $source );
			$this->memo        = array();
			$state[ $address ] = array_merge( array( 'stamp' => '' ), (array) ( $state[ $address ] ?? array() ) );
			$body              = self::read( $source );
			if ( '' === $body ) {
				$state[ $address ]['status'] = 'unreadable';
				continue;
			}
			$stamp = md5( $body ) . '|' . $this->translations_stamp( $lang );
			if ( $stamp === $state[ $address ]['stamp'] ) {
				continue;
			}
			$seen = 0;
			$copy = FeedFile::translate(
				$body,
				function ( array $fields ) use ( &$seen, $lang ): array {
					++$seen;
					return $this->item( $fields, $lang );
				}
			);
			if ( 0 === $seen ) {
				$state[ $address ] = array( 'stamp' => '', 'time' => time(), 'status' => 'empty' );
				continue;
			}
			$done              = $this->write( (string) $lang->url_slug, $source, $copy );
			$state[ $address ] = array( 'stamp' => $done ? $stamp : '', 'time' => time(), 'status' => $done ? 'ok' : 'unwritable' );
		}
		remove_filter( 'tarkva_ait_html_record', '__return_false', PHP_INT_MAX );
		remove_filter( 'tarkva_ait_gettext_record', '__return_false', PHP_INT_MAX );
		update_option( self::STATE, $state, false );
	}

	private function translations_stamp( Language $lang ): string {
		global $wpdb;
		return (string) $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(updated_at) FROM %i WHERE lang_id = %d', Schema::table( 'translations' ), $lang->id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- plugin-owned table, read once per feed
	}

	private static function read( string $source ): string {
		$uploads = wp_upload_dir();
		$base    = (string) preg_replace( '#^https?:#', '', (string) $uploads['baseurl'] );
		$url     = (string) preg_replace( '#^https?:#', '', $source );
		if ( str_starts_with( $url, $base . '/' ) ) {
			$file = realpath( (string) $uploads['basedir'] . substr( (string) strtok( $url, '?#' ), strlen( $base ) ) );
			$root = realpath( (string) $uploads['basedir'] );
			if ( false !== $file && false !== $root && str_starts_with( wp_normalize_path( $file ), trailingslashit( wp_normalize_path( $root ) ) ) && in_array( strtolower( pathinfo( $file, PATHINFO_EXTENSION ) ), self::TYPES, true ) && is_readable( $file ) ) {
				return (string) file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- a feed file inside the uploads folder
			}
			return '';
		}
		$home = (string) preg_replace( '#^https?:#', '', home_url( '/' ) );
		if ( ! str_starts_with( $url, $home ) ) {
			return '';
		}
		$response = wp_safe_remote_get( $source, array( 'timeout' => 60 ) );
		return is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ? '' : (string) wp_remote_retrieve_body( $response );
	}

	private function write( string $slug, string $source, string $body ): bool {
		$uploads = wp_upload_dir();
		$folder  = trailingslashit( (string) $uploads['basedir'] ) . self::FOLDER . '/' . sanitize_key( $slug );
		$name    = self::file_name( $source );
		if ( '' === $name || ! in_array( strtolower( pathinfo( $name, PATHINFO_EXTENSION ) ), self::TYPES, true ) || ! wp_mkdir_p( $folder ) ) {
			return false;
		}
		$part = $folder . '/' . $name . '.part';
		// phpcs:disable WordPress.WP.AlternativeFunctions -- a generated file in the uploads folder
		return false !== file_put_contents( $part, $body ) && rename( $part, $folder . '/' . $name );
		// phpcs:enable
	}

	/**
	 * @param list<array{0: string, 1: string}> $fields
	 * @return array<int, string>
	 */
	private function item( array $fields, Language $lang ): array {
		$product = $this->product( $fields );
		$pairs   = $product ? $this->product_pairs( $product, $lang ) : array();
		$out     = array();
		foreach ( $fields as $i => [ $name, $value ] ) {
			if ( FeedFile::is_language( $name ) ) {
				$code = $this->language_code( trim( $value ), $lang );
				if ( null !== $code ) {
					$out[ $i ] = $code;
				}
				continue;
			}
			if ( '' === trim( $value ) || FeedFile::is_fixed( $name ) ) {
				continue;
			}
			$new = $this->value( $name, $value, $pairs, $lang );
			if ( null !== $new && $new !== $value ) {
				$out[ $i ] = $new;
			}
		}
		return $out;
	}

	/** @param list<array{0: string, 1: string}> $fields */
	private function product( array $fields ): int {
		if ( ! function_exists( 'wc_get_product' ) ) {
			return 0;
		}
		foreach ( $fields as [ $name, $value ] ) {
			$value = trim( $value );
			$key   = FeedFile::name( $name );
			if ( in_array( $key, array( 'id', 'product_id', 'item_id' ), true ) && ctype_digit( $value ) && wc_get_product( (int) $value ) ) {
				return (int) $value;
			}
			if ( in_array( $key, array( 'id', 'sku' ), true ) && '' !== $value ) {
				$id = (int) wc_get_product_id_by_sku( $value );
				if ( $id ) {
					return $id;
				}
			}
		}
		foreach ( $fields as [ $name, $value ] ) {
			if ( in_array( FeedFile::name( $name ), array( 'link', 'url', 'product_url' ), true ) ) {
				return (int) url_to_postid( trim( $value ) );
			}
		}
		return 0;
	}

	/** @return array<string, string> */
	private function product_pairs( int $id, Language $lang ): array {
		$read   = static function () use ( $id ): array {
			$product = wc_get_product( $id );
			return $product ? array( $product->get_name(), $product->get_description(), $product->get_short_description() ) : array();
		};
		$source = $this->plugin->registry()->source();
		if ( ! $source ) {
			return array();
		}
		$from = (array) $this->plugin->context()->with( $source, $read );
		$to   = (array) $this->plugin->context()->with( $lang, $read );
		$out  = array();
		foreach ( $from as $i => $text ) {
			if ( '' !== (string) $text && ( $to[ $i ] ?? '' ) !== $text ) {
				$out[ FeedFile::key( (string) $text ) ] = (string) $to[ $i ];
			}
		}
		return $out;
	}

	private static function is_file_url( string $url ): bool {
		return \TarkvaAit\Core\Locations::is_file_url( $url );
	}

	/** @param array<string, string> $pairs */
	private function value( string $name, string $value, array $pairs, Language $lang ): ?string {
		$value = trim( $value );
		if ( preg_match( '#^https?://#i', $value ) ) {
			return self::is_file_url( $value ) ? null : $this->plugin->get( 'link_translator' )->translate( $value, $lang );
		}
		if ( ! preg_match( '/\p{L}/u', $value ) ) {
			return null;
		}
		$plain = FeedFile::plain( $value );
		$key   = FeedFile::key( $value );
		if ( isset( $pairs[ $key ] ) ) {
			return str_contains( $value, '<' ) ? $pairs[ $key ] : FeedFile::plain( $pairs[ $key ] );
		}
		foreach ( $pairs as $original => $translation ) {
			$cut = FeedFile::shortened( $plain, (string) $original, $translation );
			if ( null !== $cut ) {
				return $cut;
			}
		}
		if ( mb_strlen( $key ) >= 20 ) {
			$store = $this->plugin->get( 'text_store' );
			$exact = $this->dictionary()[ md5( $key ) ] ?? 0;
			$id    = $exact ?: ( $this->dictionary()[ 'p' . md5( mb_substr( $key, 0, 40 ) ) ] ?? 0 );
			$start = FeedFile::key( rtrim( $plain, ' .…' ) );
			if ( $id && ( $exact || str_starts_with( FeedFile::key( (string) ( $store->source( $id )->text ?? '' ) ), $start ) ) ) {
				$found = $store->translation( $id, $lang->id );
				if ( ! $found ) {
					return null;
				}
				$text = FeedFile::plain( (string) $found->text );
				return $exact ? $text : trim( mb_substr( $text, 0, mb_strlen( $plain ) ) );
			}
		}
		if ( FeedFile::is_category( $name ) ) {
			foreach ( array( ' > ', ' | ', ' / ' ) as $separator ) {
				if ( str_contains( $plain, $separator ) ) {
					return implode( $separator, array_map( fn( string $step ): string => $this->stored( $step, $lang ) ?? $step, explode( $separator, $plain ) ) );
				}
			}
		}
		return $this->stored( $plain, $lang );
	}

	/** @return array<string, int> */
	private function dictionary(): array {
		if ( null !== $this->dictionary ) {
			return $this->dictionary;
		}
		global $wpdb;
		$this->dictionary = array();
		$fields           = $this->plugin->get( 'fields' );
		$ids              = array();
		foreach ( array( 'post_title', 'post_content', 'post_excerpt' ) as $field ) {
			$found = $fields->find( \TarkvaAit\Store\TextStore::OBJ_POST, $field );
			if ( $found ) {
				$ids[] = (int) $found->id;
			}
		}
		if ( ! $ids ) {
			return $this->dictionary;
		}
		$after = 0;
		do {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- plugin-owned tables; a list of %d placeholders
			$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT DISTINCT s.id, s.text FROM %i f JOIN %i s ON s.id = f.source_id JOIN %i p ON p.ID = f.object_id AND p.post_type IN (\'product\', \'product_variation\') WHERE f.object_type = %d AND f.field_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') AND s.id > %d ORDER BY s.id LIMIT 500', array_merge( array( Schema::table( 'object_fields' ), Schema::table( 'sources' ), $wpdb->posts, \TarkvaAit\Store\TextStore::OBJ_POST ), $ids, array( $after ) ) ) );
			foreach ( $rows as $row ) {
				$after = (int) $row->id;
				$key   = FeedFile::key( (string) $row->text );
				$this->dictionary[ md5( $key ) ]                         = $after;
				$this->dictionary[ 'p' . md5( mb_substr( $key, 0, 40 ) ) ] = $after;
			}
		} while ( $rows );
		return $this->dictionary;
	}

	private function stored( string $text, Language $lang ): ?string {
		if ( ! isset( $this->memo[ $text ] ) ) {
			$source              = $this->plugin->registry()->source();
			$found               = $source ? $this->plugin->get( 'text_store' )->translations_by_text( array( $text ), Text::FORMAT_PLAIN, $source->id, $lang->id ) : array();
			$this->memo[ $text ] = (string) ( $found[ Text::normalize( $text, Text::FORMAT_PLAIN ) ] ?? '' );
			if ( '' === $this->memo[ $text ] && $source ) {
				$this->remember( $text, $lang, $source );
			}
		}
		return '' === $this->memo[ $text ] ? null : $this->memo[ $text ];
	}

	private function language_code( string $value, Language $lang ): ?string {
		$source = $this->plugin->registry()->source();
		if ( ! $source || '' === $value ) {
			return null;
		}
		$short = static fn( string $locale ): string => (string) strtok( str_replace( '-', '_', $locale ), '_' );
		if ( 0 !== strcasecmp( $short( $value ), $short( $source->locale ) ) ) {
			return null;
		}
		if ( ! preg_match( '/[_-]/', $value, $mark ) ) {
			return $short( $lang->locale );
		}
		return str_replace( '_', $mark[0], $lang->locale );
	}

	private function remember( string $text, Language $lang, Language $source ): void {
		$norm = Text::normalize( $text, Text::FORMAT_PLAIN );
		if ( ! Text::is_translatable( $norm ) || preg_match_all( '/\p{L}{2,}/u', $norm ) < 2 ) {
			return;
		}
		$store = $this->plugin->get( 'text_store' );
		$id    = $store->source_id( $norm, Text::FORMAT_PLAIN, $source->id );
		$store->add_object_strings( \TarkvaAit\Store\TextStore::OBJ_EXT, (int) crc32( 'feed' ), self::KIND, array( $id ) );
		$this->plugin->get( 'queue' )->enqueue_once( $id, $lang->id, \TarkvaAit\Queue\QueueStore::KIND_TEXT, \TarkvaAit\Queue\QueueStore::PRIO_SHORT, array( 'type' => 'feed', 'field' => 'feed' ) );
	}
}
