<?php

namespace TarkvaAit\Gettext;

use TarkvaAit\Core\Module;
use TarkvaAit\Language\Language;
use TarkvaAit\Plugin;
use TarkvaAit\Queue\QueueStore;
use TarkvaAit\Store\Schema;
use TarkvaAit\Store\Text;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- plugin-owned tables (Schema::table()); values always go through $wpdb->prepare().

final class GettextLayer implements Module {
	public const MSGID_LANG = 0;

	public const OPTION_EXCLUDED = 'tarkva_ait_gettext_excluded_domains';
	public const OPTION_SOURCE_DOMAINS = 'tarkva_ait_gettext_source_language_domains';
	private const MAX_RECORDS_PER_REQUEST = 2000;

	private const SEEN_REFRESH_DAYS = 7;

	private Plugin $plugin;

	/** @var array<string, array<string, array<int, string>>> */
	private array $maps = array();

	/** @var array<string, true> */
	private array $excluded = array();

	/** @var array<string, true> */
	private array $source_domains = array();

	/** @var array<int, array<string, true>> */
	private array $translated_domains = array();

	/** @var array<string, true> */
	private array $kept_texts = array();

	private int $recorded = 0;

	/** @var array<string, true> */
	private array $seen = array();

	private bool $busy = false;

	/** @var array<string, array{0: Language, 1: string, 2: string, 3: string, 4: ?string, 5: bool}> */
	private array $candidates = array();

	/** @var array<string, array<string, true>> */
	private array $stale = array();

	/** @var array<string, array{0: string, 1: string}> */
	private array $hits = array();

	/** @var array<string, array{0: Language, 1: string, 2: string, 3: string, 4: ?string, 5: bool}> */
	private array $pending = array();

	/** @var array<int, array<string, true>> */
	private array $overrides = array();

	/** @var array<string, array<string, array<int, string>>> */
	private array $override_maps = array();

	public function register( Plugin $plugin ): void {
		$this->plugin = $plugin;
		if ( ! $plugin->registry()->is_configured() ) {
			return;
		}
		$this->excluded       = array_fill_keys( (array) get_option( self::OPTION_EXCLUDED, array() ), true );
		$this->source_domains = array_fill_keys( (array) get_option( self::OPTION_SOURCE_DOMAINS, array() ), true );
		$this->excluded['tarkva-ai-translations'] = true;
		$this->kept_texts = \TarkvaAit\Store\Exclusions::text_keys( \TarkvaAit\Store\Exclusions::list( \TarkvaAit\Store\Exclusions::TEXTS ) );
		$this->overrides       = Overrides::index();

		add_filter( 'gettext', array( $this, 'gettext' ), 20, 3 );
		add_filter( 'gettext_with_context', array( $this, 'gettext_with_context' ), 20, 4 );
		add_filter( 'ngettext', array( $this, 'ngettext' ), 20, 5 );
		add_filter( 'ngettext_with_context', array( $this, 'ngettext_with_context' ), 20, 6 );
		add_filter( 'load_script_translations', array( $this, 'script_translations' ), 20, 4 );
		add_filter( 'pre_load_script_translations', array( $this, 'script_translations_without_file' ), 20, 4 );
		add_action( 'tarkva_ait_translation_saved', array( $this, 'invalidate' ), 10, 2 );
		add_action( 'tarkva_ait_translation_deleted', array( $this, 'invalidate' ), 10, 2 );
		add_action( 'tarkva_ait_language_added', array( $this, 'install_language_packs' ) );
		add_filter( 'wp_mail', array( $this, 'inspect_mail' ), 999, 1 );
		add_action( 'template_redirect', array( $this, 'watch_output' ), PHP_INT_MAX );
	}

	public function inspect_mail( mixed $args ): mixed {
		$lang = $this->plugin->context()->current();
		if ( is_array( $args ) && $lang ) {
			$this->inspect_document( (string) ( $args['subject'] ?? '' ) . "\n" . ( is_string( $args['message'] ?? null ) ? $args['message'] : '' ), $lang );
		}
		return $args;
	}

	public function inspect_document( string $html, Language $lang ): void {
		if ( ! $this->candidates || $lang->is_source() || '' === trim( $html ) ) {
			return;
		}
		try {
			$page  = VisibleText::corpus( $html );
			$words = VisibleText::words( $page );
			foreach ( $this->candidates as $key => $c ) {
				if ( $c[0]->id === $lang->id && VisibleText::contains( $page, $words, $c[3] ) ) {
					unset( $this->candidates[ $key ] );
					$this->record( $c[0], $c[1], $c[2], $c[3], $c[4], $c[5], true );
				}
			}
		} catch ( \Throwable ) {
			return;
		}
	}

	public function gettext( mixed $translation, mixed $text = '', mixed $domain = 'default' ): mixed {
		return $this->fill( $translation, (string) $text, '', (string) $domain, null, 0 );
	}

	public function gettext_with_context( mixed $translation, mixed $text = '', mixed $context = '', mixed $domain = 'default' ): mixed {
		return $this->fill( $translation, (string) $text, (string) $context, (string) $domain, null, 0 );
	}

	public function ngettext( mixed $translation, mixed $single = '', mixed $plural = '', mixed $number = 1, mixed $domain = 'default' ): mixed {
		return $this->fill( $translation, (string) $single, '', (string) $domain, (string) $plural, (int) $number );
	}

	public function ngettext_with_context( mixed $translation, mixed $single = '', mixed $plural = '', mixed $number = 1, mixed $context = '', mixed $domain = 'default' ): mixed {
		return $this->fill( $translation, (string) $single, (string) $context, (string) $domain, (string) $plural, (int) $number );
	}

	private function fill( mixed $translation, string $msgid, string $context, string $domain, ?string $plural, int $number ): mixed {
		if ( $this->busy || ! is_string( $translation ) || 'slug' === $context || ( ! str_contains( $msgid, ' ' ) && str_contains( $msgid, '_' ) && \TarkvaAit\Import\JunkFilter::is_identifier( $msgid ) ) ) {
			return $translation;
		}
		$lang = $this->plugin->context()->current();
		if ( ! $lang ) {
			return $translation;
		}
		if ( isset( $this->overrides[ $lang->id ] ) ) {
			$hit = $this->override( $lang, $msgid, $context, $domain, $plural, $number );
			if ( null !== $hit ) {
				return $hit;
			}
		}
		if ( $lang->is_source() || isset( $this->excluded[ $domain ] ) ) {
			return $translation;
		}
		if ( $this->kept_texts && ( isset( $this->kept_texts[ trim( $msgid ) ] ) || isset( $this->kept_texts[ $domain . "\0" . trim( $msgid ) ] ) ) ) {
			\TarkvaAit\Html\Served::text( $msgid );
			return $translation;
		}
		if ( $translation !== $msgid && ( null === $plural || $translation !== $plural ) ) {
			return $translation;
		}
		if ( str_contains( $msgid, '@' ) && self::personal( $msgid ) ) {
			if ( null !== $plural || str_contains( $msgid, '%' ) ) {
				return $translation;
			}
			$emails = array();
			$masked = self::mask( $msgid, $emails );
			$out    = $this->fill( $masked, $masked, $context, $domain, null, $number );
			return is_string( $out ) && $out !== $masked ? self::unmask( $out, $emails ) : $translation;
		}
		$from_source = isset( $this->source_domains[ $domain ] );
		$english     = ! $from_source && 'en' === strtolower( (string) strtok( $lang->locale, '_' ) );
		if ( $english && ! isset( $this->domains_with_translations( $lang )[ $domain ] ) ) {
			return $translation;
		}
		if ( ! $from_source && ! $english && class_exists( '\WP_Translation_Controller' ) ) {
			$controller = \WP_Translation_Controller::get_instance();
			$found      = null === $plural
				? $controller->translate( $msgid, $context, $domain, $lang->locale )
				: $controller->translate_plural( array( $msgid, $plural ), $number, $context, $domain, $lang->locale );
			if ( false !== $found ) {
				return $translation;
			}
		}

		$this->busy = true;
		try {
			$key = $this->key( $domain, $context, $msgid, $plural );
			$map = $this->map( $lang, $domain );
			if ( isset( $map[ $key ] ) && $map[ $key ] ) {
				$hit  = $map[ $key ];
				$form = null === $plural ? 0 : $this->plural_form( $lang, $number );
				$text = $hit[ $form ] ?? $hit[0] ?? null;
				if ( null === $text || ! Text::printf_safe( $msgid, $text ) ) {
					return $translation;
				}
				if ( isset( $this->stale[ $lang->id . ':' . $domain ][ $key ] ) && ! isset( $this->hits[ $key ] ) ) {
					$this->hits[ $key ] = array( $lang->id . ':' . $domain, $text );
				}
				return self::keep_spacing( $msgid, \TarkvaAit\Store\Kses::html( $text, $msgid . (string) $plural ) );
			}
			if ( ! $english && ! isset( $this->candidates[ $key ] ) && count( $this->candidates ) < 5000 ) {
				$this->candidates[ $key ] = array( $lang, $domain, $context, $msgid, $plural, $from_source );
			}
		} finally {
			$this->busy = false;
		}
		return $translation;
	}

	public function script_translations( mixed $json, mixed $file = '', mixed $handle = '', mixed $domain = 'default' ): mixed {
		$domain = (string) $domain;
		$lang   = $this->script_language( $domain );
		if ( ! $lang || ! is_string( $handle ) || '' === $handle ) {
			return $json;
		}
		$entries = ScriptStrings::for_handle( $handle, $domain );
		if ( ! $entries ) {
			return $json;
		}
		$data     = is_string( $json ) ? json_decode( $json, true ) : null;
		$data     = is_array( $data ) ? $data : null;
		$dk       = (string) ( $data['domain'] ?? 'messages' );
		$messages = (array) ( $data['locale_data'][ $dk ] ?? array() );
		$map      = $this->map( $lang, $domain );
		$source   = isset( $this->source_domains[ $domain ] );
		$added    = 0;
		foreach ( $entries as [ $context, $msgid, $plural ] ) {
			$jkey = ( '' !== $context ? $context . "\4" : '' ) . $msgid;
			if ( isset( $messages[ $jkey ] ) ) {
				continue;
			}
			$key = $this->key( $domain, $context, $msgid, $plural );
			if ( ! empty( $map[ $key ] ) ) {
				$forms = $map[ $key ];
				ksort( $forms );
				$messages[ $jkey ] = array_map( static fn( mixed $form ): string => \TarkvaAit\Store\Kses::script( (string) $form, $msgid . (string) $plural ), array_values( $forms ) );
				++$added;
			} elseif ( count( $this->pending ) < self::MAX_RECORDS_PER_REQUEST ) {
				$this->pending[ $key ] = array( $lang, $domain, $context, $msgid, $plural, $source );
			}
		}
		$this->record_later();
		if ( ! $added ) {
			return $json;
		}
		if ( null === $data ) {
			$rule = $lang->plural_rule();
			$data = array( 'domain' => 'messages', 'locale_data' => array() );
			$dk   = 'messages';
			$messages[''] = array(
				'domain'       => 'messages',
				'lang'         => $lang->locale,
				'plural-forms' => 'nplurals=' . $rule['nplurals'] . '; plural=' . $rule['plural'] . ';',
			);
		}
		$data['locale_data'][ $dk ] = $messages;
		return (string) wp_json_encode( $data );
	}

	public function script_translations_without_file( mixed $pre, mixed $file = '', mixed $handle = '', mixed $domain = 'default' ): mixed {
		if ( null !== $pre || false !== $file ) {
			return $pre;
		}
		$json = $this->script_translations( false, false, $handle, $domain );
		return is_string( $json ) ? $json : null;
	}

	private function record_later(): void {
		if ( $this->pending && ! has_action( 'shutdown', array( $this, 'record_pending' ) ) ) {
			add_action( 'shutdown', array( $this, 'record_pending' ), 20 );
		}
	}

	public function record_pending(): void {
		foreach ( $this->pending as [ $lang, $domain, $context, $msgid, $plural, $source ] ) {
			$this->record( $lang, $domain, $context, $msgid, $plural, $source );
		}
		$this->pending = array();
	}

	private function script_language( string $domain ): ?Language {
		$lang = $this->plugin->context()->current();
		if ( ! $lang || $lang->is_source() || isset( $this->excluded[ $domain ] ) || ( is_admin() && ! wp_doing_ajax() ) ) {
			return null;
		}
		if ( ! isset( $this->source_domains[ $domain ] ) && 'en' === strtolower( (string) strtok( $lang->locale, '_' ) ) ) {
			return null;
		}
		return $lang;
	}

	private function override( Language $lang, string $msgid, string $context, string $domain, ?string $plural, int $number ): ?string {
		$this->busy = true;
		try {
			foreach ( array( $domain, '' ) as $d ) {
				if ( ! isset( $this->overrides[ $lang->id ][ $d ] ) ) {
					continue;
				}
				$hit  = $this->override_map( $lang, $d )[ Overrides::key( $d, $context, $msgid ) ] ?? null;
				$form = null === $plural ? 0 : $this->plural_form( $lang, $number );
				if ( isset( $hit[ $form ] ) ) {
					return self::keep_spacing( $msgid, \TarkvaAit\Store\Kses::html( (string) $hit[ $form ], $msgid . (string) $plural ) );
				}
			}
			return null;
		} finally {
			$this->busy = false;
		}
	}

	/** @return array<string, array<int, string>> */
	private function override_map( Language $lang, string $domain ): array {
		$ck = $lang->id . ':' . $domain;
		if ( isset( $this->override_maps[ $ck ] ) ) {
			return $this->override_maps[ $ck ];
		}
		$gen    = (int) get_option( 'tarkva_ait_gettext_generation', 1 );
		$cached = wp_cache_get( "gto:$gen:$ck", 'tarkva_ait' );
		if ( is_array( $cached ) ) {
			return $this->override_maps[ $ck ] = $cached;
		}
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT k.key_hash, t.form, t.text FROM %i k JOIN %i t ON t.source_id = k.source_id AND t.lang_id = %d AND t.context_id = %d WHERE k.domain = %s AND k.plural_source_id IS NULL', Schema::table( 'gettext_keys' ), Schema::table( 'translations' ), $lang->id, Overrides::CONTEXT, $domain ) );
		$map  = array();
		foreach ( $rows as $r ) {
			$map[ (string) $r->key_hash ][ (int) $r->form ] = (string) $r->text;
		}
		wp_cache_set( "gto:$gen:$ck", $map, 'tarkva_ait', HOUR_IN_SECONDS );
		return $this->override_maps[ $ck ] = $map;
	}

	public function watch_output(): void {
		$lang = $this->plugin->context()->current();
		if ( $lang && ! $lang->is_source() && ! is_admin() ) {
			add_filter( 'wp_should_output_buffer_template_for_enhancement', '__return_true', PHP_INT_MAX );
			add_filter( 'wp_template_enhancement_output_buffer', array( $this, 'inspect_output' ), 5, 1 );
		}
	}

	public function inspect_output( mixed $html ): mixed {
		if ( ! is_string( $html ) || '' === $html || ( ! $this->candidates && ! $this->hits ) ) {
			return $html;
		}
		try {
			$page    = VisibleText::corpus( $html );
			$words   = VisibleText::words( $page );
			$scripts = null;
			foreach ( $this->candidates as $key => $c ) {
				$scripts ??= $c[5] ? VisibleText::scripts( $html ) : null;
				if ( VisibleText::contains( $page, $words, $c[3] ) || ( $c[5] && VisibleText::in_scripts( (string) $scripts, $c[3] ) ) ) {
					$this->pending[ $key ] = $c;
				}
			}
			$this->record_later();
			$this->refresh_seen( $page, $words );
		} catch ( \Throwable ) {
		}
		$this->candidates = array();
		$this->hits       = array();
		return $html;
	}

	/** @param array<string, int> $words */
	private function refresh_seen( string $page, array $words ): void {
		$keys  = array();
		$lists = array();
		foreach ( $this->hits as $key => [ $ck, $text ] ) {
			if ( VisibleText::contains( $page, $words, $text ) ) {
				$keys[]       = $key;
				$lists[ $ck ] = true;
				unset( $this->stale[ $ck ][ $key ] );
			}
		}
		if ( ! $keys ) {
			return;
		}
		global $wpdb;
		$today = gmdate( 'Y-m-d' );
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET last_seen = %s WHERE last_seen < %s AND key_hash IN (' . implode( ',', array_fill( 0, count( $keys ), '%s' ) ) . ')', array_merge( array( Schema::table( 'gettext_keys' ), $today, $today ), $keys ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- a list of %s placeholders filled from $keys.
		$gen = (int) get_option( 'tarkva_ait_gettext_generation', 1 );
		foreach ( array_keys( $lists ) as $ck ) {
			wp_cache_delete( "gt:$gen:$ck", 'tarkva_ait' );
		}
	}

	private static function keep_spacing( string $original, string $text ): string {
		if ( '' === $original || trim( $original ) === $original ) {
			return $text;
		}
		preg_match( '/^\s*/u', $original, $lead );
		preg_match( '/\s*$/u', $original, $trail );
		return $lead[0] . trim( $text ) . $trail[0];
	}

	private function plural_form( Language $lang, int $n ): int {
		return $lang->plural_form( $n );
	}

	private function key( string $domain, string $context, string $msgid, ?string $plural ): string {
		return hash( 'xxh128', $domain . "\0" . $context . "\0" . $msgid . "\0" . (string) $plural, true );
	}

	/** @return array<string, true> */
	private function domains_with_translations( Language $lang ): array {
		if ( isset( $this->translated_domains[ $lang->id ] ) ) {
			return $this->translated_domains[ $lang->id ];
		}
		$gen    = (int) get_option( 'tarkva_ait_gettext_generation', 1 );
		$cached = wp_cache_get( "gtd:$gen:{$lang->id}", 'tarkva_ait' );
		if ( ! is_array( $cached ) ) {
			global $wpdb;
			$cached = array_fill_keys( array_map( 'strval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT k.domain FROM %i k JOIN %i t ON t.source_id = k.source_id AND t.lang_id = %d AND t.context_id = 0 AND t.status IN (1,2,3,4,5)', Schema::table( 'gettext_keys' ), Schema::table( 'translations' ), $lang->id ) ) ), true );
			wp_cache_set( "gtd:$gen:{$lang->id}", $cached, 'tarkva_ait', HOUR_IN_SECONDS );
		}
		return $this->translated_domains[ $lang->id ] = $cached;
	}

	/** @return array<string, array<int, string>> */
	private function map( Language $lang, string $domain ): array {
		$ck = $lang->id . ':' . $domain;
		if ( isset( $this->maps[ $ck ] ) ) {
			return $this->maps[ $ck ];
		}
		$gen    = (int) get_option( 'tarkva_ait_gettext_generation', 1 );
		$cached = wp_cache_get( "gt:$gen:$ck", 'tarkva_ait' );
		if ( is_array( $cached ) && isset( $cached['map'], $cached['stale'] ) ) {
			$this->stale[ $ck ] = $cached['stale'];
			return $this->maps[ $ck ] = $cached['map'];
		}
		global $wpdb;
		$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT k.key_hash, k.last_seen, t.form, t.text FROM %i k LEFT JOIN %i t ON t.source_id = k.source_id AND t.lang_id = %d AND t.context_id = 0 AND t.status IN (1,2,3,4,5) WHERE k.domain = %s', Schema::table( 'gettext_keys' ), Schema::table( 'translations' ), $lang->id, $domain ) );
		$due   = gmdate( 'Y-m-d', time() - self::SEEN_REFRESH_DAYS * DAY_IN_SECONDS );
		$map   = array();
		$stale = array();
		foreach ( $rows as $r ) {
			$map[ (string) $r->key_hash ] ??= array();
			if ( null !== $r->text ) {
				$map[ (string) $r->key_hash ][ (int) $r->form ] = (string) $r->text;
			}
			if ( (string) $r->last_seen < $due ) {
				$stale[ (string) $r->key_hash ] = true;
			}
		}
		wp_cache_set( "gt:$gen:$ck", array( 'map' => $map, 'stale' => $stale ), 'tarkva_ait', HOUR_IN_SECONDS );
		$this->stale[ $ck ] = $stale;
		return $this->maps[ $ck ] = $map;
	}

	private static function sees_admin_text(): bool {
		return function_exists( 'wp_get_current_user' ) && current_user_can( 'edit_posts' );
	}

	private const EMAIL = '/[^\s@<>"\'(),;:]+@([a-z0-9-]+(?:\.[a-z0-9-]+)*\.[a-z]{2,})/i';

	public static function personal( string $text ): bool {
		if ( ! str_contains( $text, '@' ) || ! preg_match_all( self::EMAIL, $text, $m ) ) {
			return false;
		}
		foreach ( $m[1] as $domain ) {
			if ( ! self::own_domain( $domain ) ) {
				return true;
			}
		}
		return false;
	}

	private static function own_domain( string $domain ): bool {
		$own    = strtolower( (string) preg_replace( '/^www\./i', '', (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) );
		$domain = strtolower( $domain );
		return '' !== $own && ( $domain === $own || str_ends_with( $domain, '.' . $own ) );
	}

	/** @param string[] $emails */
	public static function mask( string $text, array &$emails ): string {
		$many = preg_match_all( self::EMAIL, $text ) > 1;
		return (string) preg_replace_callback(
			self::EMAIL,
			static function ( array $m ) use ( &$emails, $many ): string {
				if ( self::own_domain( $m[1] ) ) {
					return $m[0];
				}
				$emails[] = $m[0];
				return $many ? '%' . count( $emails ) . '$s' : '%s';
			},
			$text
		);
	}

	/** @param string[] $emails */
	public static function unmask( string $text, array $emails ): string {
		if ( 1 === count( $emails ) ) {
			$at = strpos( $text, '%s' );
			return false === $at ? $text : substr_replace( $text, $emails[0], $at, 2 );
		}
		foreach ( $emails as $i => $email ) {
			$text = str_replace( '%' . ( $i + 1 ) . '$s', $email, $text );
		}
		return $text;
	}

	private function record( Language $lang, string $domain, string $context, string $msgid, ?string $plural, bool $from_source, bool $mailed = false ): void {
		if ( ( ! $mailed && ( is_admin() && ! wp_doing_ajax() || self::sees_admin_text() ) ) || $this->recorded >= self::MAX_RECORDS_PER_REQUEST || ! Text::is_translatable( $msgid ) ) {
			return;
		}
		$key = $this->key( $domain, $context, $msgid, $plural );
		if ( isset( $this->seen[ $key ] ) || wp_cache_get( 'gtq:' . $lang->id . ':' . bin2hex( $key ), 'tarkva_ait' ) ) {
			return;
		}
		$this->seen[ $key ] = true;
		if ( null !== \TarkvaAit\Import\JunkFilter::shared()->check_source( $msgid ) || self::personal( $msgid ) || ! apply_filters( 'tarkva_ait_gettext_record', true, $msgid, $domain, $context ) ) {
			return;
		}
		if ( in_array( 'gettext:' . $domain, \TarkvaAit\Store\RecordingGuard::paused(), true ) ) {
			return;
		}
		global $wpdb;
		$keys  = Schema::table( 'gettext_keys' );
		$store = $this->plugin->get( 'text_store' );
		$src_lang = $from_source ? (int) $this->plugin->registry()->source()?->id : self::MSGID_LANG;
		$source_id = $store->source_id( $msgid, Text::FORMAT_PRINTF, $src_lang );
		$plural_id = null !== $plural ? $store->source_id( $plural, Text::FORMAT_PRINTF, $src_lang ) : null;
		$new = 1 === (int) $wpdb->query( $wpdb->prepare( 'INSERT INTO %i (key_hash, domain, source_id, plural_source_id, last_seen) VALUES (%s, %s, %d, NULLIF(%d, 0), %s) ON DUPLICATE KEY UPDATE last_seen = VALUES(last_seen)', $keys, $key, $domain, $source_id, (int) $plural_id, gmdate( 'Y-m-d' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- plugin-owned table
		++$this->recorded;
		if ( $new && ! \TarkvaAit\Store\RecordingGuard::allow( 'gettext:' . $domain ) ) {
			$wpdb->delete( $keys, array( 'key_hash' => $key ) );
			return;
		}
		$form = null !== $plural && (int) $lang->plural_rule()['nplurals'] > 1 ? 1 : 0;
		if ( ! $store->translation( $source_id, $lang->id, 0, $form ) ) {
			$this->plugin->get( 'queue' )->enqueue_once( $source_id, $lang->id, null === $plural ? QueueStore::KIND_TEXT : QueueStore::KIND_PLURAL, QueueStore::PRIO_SHORT, array( 'type' => 'gettext', 'domain' => $domain, 'context' => $context, 'plural' => $plural ) );
		}
		wp_cache_set( 'gtq:' . $lang->id . ':' . bin2hex( $key ), 1, 'tarkva_ait', DAY_IN_SECONDS );
	}

	public function invalidate( mixed $source_id = 0, mixed $lang_id = 0 ): void {
		global $wpdb;
		$domains = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT domain FROM %i WHERE source_id = %d OR plural_source_id = %d', Schema::table( 'gettext_keys' ), (int) $source_id, (int) $source_id ) );
		if ( ! $domains ) {
			return;
		}
		$gen   = (int) get_option( 'tarkva_ait_gettext_generation', 1 );
		$langs = (int) $lang_id ? array( (int) $lang_id ) : array_map( static fn( $l ): int => $l->id, $this->plugin->registry()->all() );
		foreach ( $langs as $l ) {
			wp_cache_delete( "gtd:$gen:$l", 'tarkva_ait' );
			unset( $this->translated_domains[ $l ] );
			foreach ( array_merge( $domains, array( '' ) ) as $d ) {
				wp_cache_delete( "gt:$gen:$l:$d", 'tarkva_ait' );
				wp_cache_delete( "gto:$gen:$l:$d", 'tarkva_ait' );
				unset( $this->maps[ "$l:$d" ], $this->override_maps[ "$l:$d" ] );
			}
		}
		$this->overrides = Overrides::index();
	}

	public function install_language_packs( mixed $lang ): void {
		if ( ! $lang instanceof Language || ! current_user_can( 'install_languages' ) && ! ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return;
		}
		require_once ABSPATH . 'wp-admin/includes/translation-install.php';
		if ( wp_can_install_language_pack() ) {
			wp_download_language_pack( $lang->locale );
		}
		delete_site_transient( 'update_plugins' );
		delete_site_transient( 'update_themes' );
	}
}
