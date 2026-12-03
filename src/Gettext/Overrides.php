<?php

namespace TarkvaAit\Gettext;

use TarkvaAit\Language\Language;
use TarkvaAit\Plugin;
use TarkvaAit\Store\Schema;
use TarkvaAit\Store\Status;
use TarkvaAit\Store\Text;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- plugin-owned tables (Schema::table()); values always go through $wpdb->prepare().

final class Overrides {

	public const ENGINE = 'override';

	public const CONTEXT = 4294967295;
	public const OPTION = 'tarkva_ait_gettext_overrides';

	public function __construct( private readonly Plugin $plugin ) {}

	public static function key( string $domain, string $context, string $msgid ): string {
		return hash( 'xxh128', $domain . "\0" . $context . "\0" . $msgid . "\0", true );
	}

	/** @return array<int, array<string, true>> */
	public static function index(): array {
		$v = get_option( self::OPTION, array() );
		return is_array( $v ) ? $v : array();
	}

	/** @return array<int, array{domain: string, context: string, msgid: string, form: int}> */
	public function find( string $shown, Language $lang ): array {
		$shown = self::normalize( $shown );
		if ( '' === $shown ) {
			return array();
		}
		$found = array();
		foreach ( self::files( $lang->locale ) as [ $domain, $file ] ) {
			$tf = \WP_Translation_File::create( $file );
			if ( ! $tf ) {
				continue;
			}
			foreach ( $tf->entries() as $original => $translation ) {
				$forms = is_array( $translation ) ? array_values( $translation ) : explode( "\0", (string) $translation );
				foreach ( $forms as $form => $text ) {
					if ( self::normalize( $text ) !== $shown ) {
						continue;
					}
					$parts   = explode( "\4", (string) $original, 2 );
					$found[] = array(
						'domain'  => $domain,
						'context' => 2 === count( $parts ) ? $parts[0] : '',
						'msgid'   => 2 === count( $parts ) ? $parts[1] : $parts[0],
						'form'    => (int) $form,
					);
				}
			}
		}
		global $wpdb;
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT k.domain, s.text AS msgid, t.form, t.text FROM %i t JOIN %i k ON k.source_id = t.source_id JOIN %i s ON s.id = t.source_id WHERE t.lang_id = %d AND t.context_id = 0 AND t.text = %s', Schema::table( 'translations' ), Schema::table( 'gettext_keys' ), Schema::table( 'sources' ), $lang->id, $shown ) );
		foreach ( $rows as $r ) {
			$found[] = array(
				'domain'  => (string) $r->domain,
				'context' => '',
				'msgid'   => (string) $r->msgid,
				'form'    => (int) $r->form,
			);
		}
		return array_values( array_unique( $found, SORT_REGULAR ) );
	}

	/** @return int */
	public function set( Language $lang, string $shown, string $new, ?string $domain = null ): int {
		$new = trim( $new );
		if ( '' === $new || '' === trim( $shown ) ) {
			return 0;
		}
		$matches = array_values( array_filter( $this->find( $shown, $lang ), static fn( $m ) => null === $domain || $m['domain'] === $domain ) );
		if ( ! $matches ) {
			$matches = array( array( 'domain' => (string) $domain, 'context' => '', 'msgid' => trim( $shown ), 'form' => 0 ) );
		}
		global $wpdb;
		$store = $this->plugin->get( 'text_store' );
		foreach ( $matches as $m ) {
			$source_id = $store->source_id( $m['msgid'], Text::FORMAT_PRINTF, GettextLayer::MSGID_LANG );
			$wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (key_hash, domain, source_id, plural_source_id, last_seen) VALUES (%s, %s, %d, NULL, %s)', Schema::table( 'gettext_keys' ), self::key( $m['domain'], $m['context'], $m['msgid'] ), $m['domain'], $source_id, gmdate( 'Y-m-d' ) ) );
			$store->save_translation( $source_id, $lang->id, $new, Status::HUMAN, self::ENGINE, null, self::CONTEXT, $m['form'] );
		}
		$this->reindex();
		return count( $matches );
	}

	/** @return object[] */
	public function all(): array {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT t.source_id, t.lang_id, t.form, k.domain, s.text AS msgid, t.text FROM %i t JOIN %i s ON s.id = t.source_id JOIN %i k ON k.source_id = t.source_id AND k.plural_source_id IS NULL WHERE t.context_id = %d ORDER BY t.lang_id, s.text', Schema::table( 'translations' ), Schema::table( 'sources' ), Schema::table( 'gettext_keys' ), self::CONTEXT ) );
	}

	public function remove( int $source_id, int $lang_id ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE source_id = %d AND lang_id = %d AND context_id = %d', Schema::table( 'translations' ), $source_id, $lang_id, self::CONTEXT ) );
		do_action( 'tarkva_ait_translation_saved', $source_id, $lang_id, 0, self::CONTEXT, 0 );
		if ( ! $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i WHERE source_id = %d LIMIT 1', Schema::table( 'translations' ), $source_id ) ) ) {
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE source_id = %d AND plural_source_id IS NULL', Schema::table( 'gettext_keys' ), $source_id ) );
		}
		$this->reindex();
	}

	public function reindex(): void {
		global $wpdb;
		$rows  = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT DISTINCT t.lang_id, k.domain FROM %i t JOIN %i k ON k.source_id = t.source_id AND k.plural_source_id IS NULL WHERE t.context_id = %d', Schema::table( 'translations' ), Schema::table( 'gettext_keys' ), self::CONTEXT ) );
		$index = array();
		foreach ( $rows as $r ) {
			$index[ (int) $r->lang_id ][ (string) $r->domain ] = true;
		}
		update_option( self::OPTION, $index, true );
		update_option( 'tarkva_ait_gettext_generation', (int) get_option( 'tarkva_ait_gettext_generation', 1 ) + 1, true );
	}

	/** @return string[]|null */
	public static function native( string $locale, string $domain, string $context, string $msgid ): ?array {
		static $entries = array();
		$ck = $locale . '|' . $domain;
		if ( ! isset( $entries[ $ck ] ) ) {
			$entries[ $ck ] = array();
			foreach ( self::files( $locale ) as [ $d, $file ] ) {
				$tf = $d === $domain ? \WP_Translation_File::create( $file ) : false;
				if ( $tf ) {
					$entries[ $ck ] += $tf->entries();
				}
			}
		}
		$t = $entries[ $ck ][ ( '' !== $context ? $context . "\4" : '' ) . $msgid ] ?? null;
		if ( null === $t ) {
			return null;
		}
		return is_array( $t ) ? array_values( $t ) : explode( "\0", (string) $t );
	}

	/** @return array<int, array{0: string, 1: string}> */
	private static function files( string $locale ): array {
		$by_name = array();
		foreach ( array( '' => WP_LANG_DIR, 'plugins' => WP_LANG_DIR . '/plugins', 'themes' => WP_LANG_DIR . '/themes' ) as $kind => $dir ) {
			foreach ( array( 'mo', 'l10n.php' ) as $ext ) {
				foreach ( (array) glob( $dir . '/*' . $locale . '.' . $ext ) as $file ) {
					$base = basename( (string) $file, '.' . $ext );
					if ( '' === $kind ) {
						if ( $base === $locale || 'admin-' . $locale === $base ) {
							$by_name[ $base ] = array( 'default', (string) $file );
						}
					} elseif ( str_ends_with( $base, '-' . $locale ) ) {
						$by_name[ $kind . '/' . $base ] = array( substr( $base, 0, -strlen( '-' . $locale ) ), (string) $file );
					}
				}
			}
		}
		return array_values( $by_name );
	}

	private static function normalize( string $text ): string {
		return trim( (string) preg_replace( '/\s+/u', ' ', html_entity_decode( wp_strip_all_tags( $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
	}
}
