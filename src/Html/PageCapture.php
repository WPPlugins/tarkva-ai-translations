<?php

namespace TarkvaAit\Html;

use TarkvaAit\Core\Module;
use TarkvaAit\Language\Language;
use TarkvaAit\Plugin;
use TarkvaAit\Queue\QueueStore;
use TarkvaAit\Store\Exclusions;
use TarkvaAit\Store\Schema;
use TarkvaAit\Store\Text;
use TarkvaAit\Store\TextStore;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- plugin-owned tables (Schema::table()); values always go through $wpdb->prepare().

final class PageCapture implements Module {
	public const OPTION = 'tarkva_ait_page_capture';

	public const URLS = 'tarkva_ait_capture_urls';

	public const SECRET = 'tarkva_ait_capture_secret';

	public const HOOK = 'tarkva_ait_capture';

	public const SEED_HOOK = 'tarkva_ait_capture_seed';

	private const SEED_OPTION  = 'tarkva_ait_capture_seeded';
	private const SEED_VERSION = 2;

	private const WALK = 'tarkva_ait_capture_walk';

	private const LATER = 'tarkva_ait_capture_later';

	public const SECOND_HOOK = 'tarkva_ait_capture_second';

	public const HEADER = 'X-Tarkva-Ait-Capture';

	public const KIND = 5;

	private const RETRY = 1;

	public const STATE_PENDING  = 0;
	public const STATE_RECORDED = 1;
	public const STATE_REJECTED = 2;

	private const MAX_URLS     = 1000;
	private const MAX_PER_PAGE = 2000;

	private const SAVE_QUEUE_LIMIT = 100;

	private const HEARTBEAT = 'tarkva_ait_capture_heartbeat';

	private Plugin $plugin;

	private ?Language $lang = null;

	private bool $check = false;

	/** @var array<string, array{0: string, 1: int, 2: string}> */
	private array $candidates = array();

	/** @var array<string, true> */
	private array $present = array();

	private string $source_url = '';

	private string $page_url = '';

	private bool $later = false;

	private bool $only_kept = false;

	/** @var array{0: int, 1: int} */
	private array $object = array( 0, 0 );

	public function register( Plugin $plugin ): void {
		$this->plugin = $plugin;
		if ( ! $plugin->registry()->is_configured() ) {
			return;
		}
		if ( ! self::enabled() ) {
			if ( Exclusions::list( Exclusions::ELEMENTS ) && ! is_admin() && ! wp_doing_ajax() && ! wp_doing_cron() && ! ( defined( 'WP_CLI' ) && WP_CLI ) ) {
				$this->only_kept = true;
				Served::start();
				add_action( 'template_redirect', array( $this, 'start' ), PHP_INT_MAX - 1 );
			}
			return;
		}
		add_action( self::HOOK, array( $this, 'run' ) );
		add_action( self::SEED_HOOK, array( $this, 'seed' ) );
		add_action( self::SECOND_HOOK, array( $this, 'second_pass' ) );
		add_action( 'tarkva_ait_sync_finished', array( $this, 'seed' ), 30, 0 );
		add_action( 'tarkva_ait_language_added', array( $this, 'schedule_seed' ), 20, 0 );
		add_action( 'tarkva_ait_language_updated', array( $this, 'language_updated' ), 20, 2 );
		add_action( 'save_post', array( $this, 'post_saved' ), 99, 1 );
		add_action( 'tarkva_ait_post_changed', array( $this, 'post_saved' ), 20, 1 );
		if ( self::SEED_VERSION !== (int) get_option( self::SEED_OPTION, 0 ) ) {
			update_option( self::SEED_OPTION, self::SEED_VERSION, true );
			$this->schedule_seed();
		}
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return;
		}
		$secret      = (string) get_option( self::SECRET, '' );
		$sent        = isset( $_SERVER['HTTP_X_TARKVA_AIT_CAPTURE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_TARKVA_AIT_CAPTURE'] ) ) : '';
		$this->check = '' !== $secret && '' !== $sent && hash_equals( $secret, $sent );
		if ( $this->check ) {
			ignore_user_abort( true );
			update_option( self::HEARTBEAT, time(), false );
			add_action( 'shutdown', array( self::class, 'next' ), 200 );
		}
		Served::start( array_map( 'strval', (array) get_option( \TarkvaAit\Gettext\GettextLayer::OPTION_EXCLUDED, array() ) ) );
		add_filter( 'gettext', array( Served::class, 'gettext' ), PHP_INT_MAX, 3 );
		add_filter( 'gettext_with_context', array( Served::class, 'gettext_with_context' ), PHP_INT_MAX, 4 );
		add_filter( 'ngettext', array( Served::class, 'ngettext' ), PHP_INT_MAX, 5 );
		add_filter( 'ngettext_with_context', array( Served::class, 'ngettext_with_context' ), PHP_INT_MAX, 6 );
		foreach ( array( 'the_author', 'get_the_author_display_name', 'get_comment_author', 'woocommerce_review_author' ) as $hook ) {
			add_filter( $hook, array( Served::class, 'pass' ), PHP_INT_MAX, 1 );
		}
		foreach ( array( 'get_comment_text', 'get_comment_excerpt', 'comment_text', 'comment_excerpt' ) as $hook ) {
			add_filter( $hook, array( Served::class, 'pass' ), PHP_INT_MAX, 1 );
		}
		add_action( 'template_redirect', array( $this, 'start' ), PHP_INT_MAX - 1 );
	}

	public static function stalled(): bool {
		$beat = (int) get_option( self::HEARTBEAT, 0 );
		if ( ! $beat ) {
			update_option( self::HEARTBEAT, time(), false );
			return false;
		}
		return self::enabled() && time() - $beat > HOUR_IN_SECONDS && ( get_option( self::URLS ) || get_option( self::WALK ) );
	}

	public static function enabled(): bool {
		return '0' !== (string) get_option( self::OPTION, '1' );
	}

	public function start(): void {
		$lang = $this->plugin->context()->current();
		if ( ! $lang || $lang->is_source() || is_feed() || is_embed() || is_robots() || is_trackback() || is_customize_preview() || self::builder_request() ) {
			Served::stop();
			return;
		}
		$this->lang = $lang;
		if ( $this->check ) {
			if ( ! defined( 'DONOTCACHEPAGE' ) ) {
				define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- the page-cache plugins' shared constant
			}
			nocache_headers();
			add_action( 'shutdown', array( $this, 'confirm' ), 100 );
		}
		add_filter( 'wp_should_output_buffer_template_for_enhancement', '__return_true', PHP_INT_MAX );
		add_filter( 'wp_template_enhancement_output_buffer', array( $this, 'output' ), 10, 1 );
	}

	private static function builder_request(): bool {
		foreach ( array( 'elementor-preview', 'fl_builder', 'et_fb', 'ct_builder', 'bricks', 'brizy-edit-iframe', 'vc_editable', 'tve', 'preview', 'customize_changeset_uuid' ) as $key ) {
			if ( isset( $_GET[ $key ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only check of the request type
				return true;
			}
		}
		return false;
	}

	public function output( mixed $html ): mixed {
		if ( ! is_string( $html ) || '' === $html || false === stripos( $html, '<body' ) || ! self::html_response() ) {
			return $html;
		}
		try {
			return $this->process( $html );
		} catch ( \Throwable ) {
			return $html;
		}
	}

	private static function html_response(): bool {
		foreach ( headers_list() as $header ) {
			if ( 0 === stripos( $header, 'content-type:' ) && false === stripos( $header, 'html' ) ) {
				return false;
			}
		}
		return true;
	}

	private function process( string $html ): string {
		$source = $this->plugin->registry()->source();
		if ( ! $this->lang || ! $source ) {
			return $html;
		}
		$html = $this->keep_elements( $html );
		if ( $this->only_kept ) {
			Served::stop();
			return $html;
		}
		$kept    = Exclusions::names( Exclusions::list( Exclusions::ELEMENTS ) );
		$classes = (array) apply_filters( 'tarkva_ait_page_skip_classes', array_merge( PageText::SKIP_CLASSES, $kept['classes'] ) );
		$ids   = (array) apply_filters( 'tarkva_ait_page_skip_ids', array_merge( PageText::SKIP_IDS, $kept['ids'] ) );
		$classes = array_map( 'strval', $classes );
		$ids     = array_map( 'strval', $ids );
		$rules   = Exclusions::rules( Exclusions::list( Exclusions::ELEMENTS ) );
		$units   = PageText::units( $html, $classes, $ids, \TarkvaAit\Store\FieldRegistry::media_enabled(), $rules );
		$auto    = Exclusions::list( Exclusions::ELEMENTS_AUTO );
		if ( $auto ) {
			$names = Exclusions::names( $auto );
			$free  = array_flip( array_column( PageText::units( $html, array_merge( $classes, $names['classes'] ), array_merge( $ids, $names['ids'] ), \TarkvaAit\Store\FieldRegistry::media_enabled(), array_merge( $rules, Exclusions::rules( $auto ) ) ), 'start' ) );
			foreach ( $units as $i => $u ) {
				$units[ $i ]['manual'] = ! isset( $free[ $u['start'] ] );
			}
		}
		$units = (array) apply_filters( 'tarkva_ait_page_units', $units, $html );
		if ( ! $units ) {
			return $html;
		}
		$handled = new Handled( Served::collected_texts(), $this->language_names() );
		if ( $this->check ) {
			$waiting = new Handled( Served::collected_waiting() );
			foreach ( $units as $u ) {
				if ( $waiting->covers( $u['nodes'] ) ) {
					$this->later = true;
					break;
				}
			}
		}
		$open    = $this->leftovers( $units, $handled );
		Served::stop();
		if ( ! $open ) {
			return $html;
		}
		[ $edits, $unknown ] = $this->lookup( $open, $source, $this->lang );
		$unknown             = array_values( array_filter( $unknown, static fn( array $row ): bool => empty( $row[0]['manual'] ) ) );
		if ( $unknown ) {
			$unknown = $this->unknown( $unknown, $handled );
		}
		if ( $this->check ) {
			$this->collect( $source );
			foreach ( array_slice( $unknown, 0, self::MAX_PER_PAGE ) as [ $u, $norm, $format, $hash ] ) {
				$this->candidates[ $hash ] = array( $norm, $format, PageText::fold_key( (string) $u['key'] ) );
			}
		} elseif ( $unknown ) {
			$this->note( $unknown );
		}
		if ( $this->check && $this->later ) {
			self::look_later( (string) $this->plugin->get( 'alternates' )->url_for( $this->lang ) );
		}
		if ( ! $edits ) {
			return $html;
		}
		return (string) apply_filters( 'tarkva_ait_page_translated', self::apply( $html, $edits ), $edits );
	}

	private function keep_elements( string $html ): string {
		$elements = Exclusions::list( Exclusions::ELEMENTS );
		if ( ! $elements ) {
			return $html;
		}
		$names   = Exclusions::names( $elements );
		$regions = PageText::regions( $html, $names['classes'], $names['ids'], Exclusions::rules( $elements ) );
		$units   = array();
		foreach ( $regions as [ $start, $end ] ) {
			foreach ( PageText::units( substr( $html, $start, $end - $start ), PageText::SKIP_CLASSES, PageText::SKIP_IDS, \TarkvaAit\Store\FieldRegistry::media_enabled() ) as $u ) {
				$units[ PageText::signature( $u['nodes'] ) ][] = self::shifted( $u, $start );
			}
		}
		if ( ! $units ) {
			return $html;
		}
		$edits = array();
		$pairs = Served::collected_pairs();
		foreach ( $this->object_pairs() as [ $original, $translation ] ) {
			if ( null !== $translation ) {
				$pairs[ $original ] = $translation;
			}
		}
		foreach ( $pairs as $original => $translation ) {
			$original = (string) $original;
			if ( '' === $translation || $original === $translation ) {
				continue;
			}
			foreach ( PageText::originals( $original, $translation ) as $signature => $key ) {
				foreach ( $units[ $signature ] ?? array() as $u ) {
					$edits[] = array( $u, $key );
				}
				unset( $units[ $signature ] );
			}
			if ( ! $units ) {
				break;
			}
		}
		return $edits ? self::apply( $html, $edits ) : $html;
	}

	/**
	 * @param array<string, mixed> $u
	 * @return array<string, mixed>
	 */
	private static function shifted( array $u, int $by ): array {
		$u['start'] += $by;
		$u['end']   += $by;
		foreach ( $u['nodes'] as $i => $n ) {
			$u['nodes'][ $i ][0] += $by;
			$u['nodes'][ $i ][1] += $by;
		}
		foreach ( $u['tags'] ?? array() as $i => $t ) {
			$u['tags'][ $i ][2] += $by;
		}
		return $u;
	}

	/**
	 * @param list<array<string, mixed>> $units
	 * @return list<array<string, mixed>>
	 */
	private function leftovers( array $units, Handled $handled ): array {
		$out = array();
		foreach ( $units as $u ) {
			if ( ! empty( $u['own'] ) ) {
				$out[] = $u;
				continue;
			}
			$rest = array_values( array_filter( $u['nodes'], static fn( array $n ): bool => ! $handled->has( $n[3] ) ) );
			if ( ! $rest ) {
				if ( array_filter( $u['nodes'], static fn( array $n ): bool => ! $handled->whole( $n[3] ) ) ) {
					$u['manual'] = true;
					$out[]       = $u;
				}
				continue;
			}
			if ( count( $rest ) === count( $u['nodes'] ) ) {
				$out[] = $u;
				continue;
			}
			foreach ( $rest as $n ) {
				$out[] = array(
					'kind'   => 'piece',
					'start'  => $n[0],
					'end'    => $n[1],
					'key'    => html_entity_decode( trim( (string) preg_replace( '/\s+/u', ' ', $n[2] ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
					'nodes'  => array( $n ),
					'manual' => ! empty( $u['manual'] ),
				);
			}
		}
		return $out;
	}

	/**
	 * @param list<array<string, mixed>> $units
	 * @return array{0: list<array{0: array<string, mixed>, 1: string}>, 1: list<array{0: array<string, mixed>, 1: string, 2: int, 3: string}>}
	 */
	private function lookup( array $units, Language $source, Language $lang ): array {
		$by_format = array();
		$items     = array();
		foreach ( $units as $u ) {
			$format = 'text' === $u['kind'] && $u['tags'] ? Text::FORMAT_HTML : Text::FORMAT_PLAIN;
			$norm   = Text::normalize( (string) $u['key'], $format );
			if ( ! Text::is_translatable( $norm ) ) {
				continue;
			}
			$by_format[ $format ][] = $norm;
			$items[]                = array( $u, $norm, $format );
		}
		$store = $this->plugin->get( 'text_store' );
		$found = array();
		foreach ( $by_format as $format => $texts ) {
			$found[ $format ] = $store->translations_by_text( array_values( array_unique( $texts ) ), (int) $format, $source->id, $lang->id );
		}
		$plain = array_diff( array_unique( $by_format[ Text::FORMAT_PLAIN ] ?? array() ), array_keys( $found[ Text::FORMAT_PLAIN ] ?? array() ) );
		if ( $plain ) {
			$found[ Text::FORMAT_PLAIN ] = ( $found[ Text::FORMAT_PLAIN ] ?? array() ) + $store->translations_by_text( array_values( $plain ), Text::FORMAT_HTML, $source->id, $lang->id );
		}
		foreach ( $by_format as $format => $texts ) {
			$open = array_diff( array_unique( $texts ), array_keys( $found[ $format ] ?? array() ) );
			if ( $open ) {
				$found[ $format ] = ( $found[ $format ] ?? array() ) + $store->number_variants( $open, (int) $format, $source->id, $lang );
			}
		}
		$edits   = array();
		$unknown = array();
		foreach ( $items as [ $u, $norm, $format ] ) {
			$hash = Text::hash( $norm, $format, $source->id );
			if ( isset( $found[ $format ][ $norm ] ) ) {
				$edits[]                = array( $u, $found[ $format ][ $norm ] );
				$this->present[ $hash ] = true;
			} else {
				$unknown[] = array( $u, $norm, $format, $hash );
			}
		}
		return array( $edits, $unknown );
	}

	/**
	 * @param list<array{0: array<string, mixed>, 1: string, 2: int, 3: string}> $unknown
	 * @return list<array{0: array<string, mixed>, 1: string, 2: int, 3: string}>
	 */
	private function unknown( array $unknown, Handled $handled ): array {
		global $wpdb;
		$hashes = array_values( array_unique( array_column( $unknown, 3 ) ) );
		$states = array();
		foreach ( array_chunk( $hashes, 500 ) as $chunk ) {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT hash, state, checked FROM %i WHERE hash IN (' . implode( ',', array_fill( 0, count( $chunk ), '%s' ) ) . ')', array_merge( array( Schema::table( 'page_texts' ) ), $chunk ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- a list of %s placeholders filled from $chunk.
			foreach ( (array) $rows as $r ) {
				$states[ (string) $r->hash ] = array( (int) $r->state, (string) $r->checked );
			}
		}
		$yesterday = gmdate( 'Y-m-d', time() - DAY_IN_SECONDS );
		$out       = array();
		foreach ( $unknown as $item ) {
			$state = $states[ $item[3] ] ?? null;
			if ( null !== $state && self::STATE_RECORDED === $state[0] ) {
				$this->present[ $item[3] ] = true;
				continue;
			}
			if ( null !== $state && self::STATE_REJECTED === $state[0] ) {
				continue;
			}
			if ( null !== $state && ! $this->check && $state[1] >= $yesterday ) {
				continue;
			}
			$out[] = $item;
		}
		if ( ! $out ) {
			return array();
		}
		$handled->add( $this->object_texts() );
		$out     = array_values( array_filter( $out, static fn( array $item ): bool => ! empty( $item[0]['own'] ) || ! $handled->covers( $item[0]['nodes'] ) ) );
		$waiting = $this->interface_waiting( array_column( $out, 1 ) );
		$this->later = $this->later || (bool) $waiting;
		return array_values( array_filter( $out, static fn( array $item ): bool => ! isset( $waiting[ $item[1] ] ) ) );
	}

	/**
	 * @param string[] $texts
	 * @return array<string, true>
	 */
	private function interface_waiting( array $texts ): array {
		global $wpdb;
		$source = $this->plugin->registry()->source();
		if ( ! $texts || ! $source || ! $this->lang ) {
			return array();
		}
		$by_hash = array();
		foreach ( array_unique( $texts ) as $text ) {
			foreach ( array( 0, $source->id ) as $lang_id ) {
				$by_hash[ Text::hash( Text::normalize( $text, Text::FORMAT_PRINTF ), Text::FORMAT_PRINTF, $lang_id ) ] = $text;
			}
		}
		$out = array();
		foreach ( array_chunk( array_keys( $by_hash ), 500 ) as $chunk ) {
			$hashes = $wpdb->get_col( $wpdb->prepare( 'SELECT s.hash FROM %i s JOIN %i q ON q.source_id = s.id WHERE q.lang_id = %d AND q.state IN (0,1) AND s.hash IN (' . implode( ',', array_fill( 0, count( $chunk ), '%s' ) ) . ')', array_merge( array( Schema::table( 'sources' ), Schema::table( 'queue' ), $this->lang->id ), $chunk ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- only %s placeholders, one per hash
			foreach ( (array) $hashes as $hash ) {
				$out[ $by_hash[ (string) $hash ] ] = true;
			}
		}
		return $out;
	}

	/** @return string[] */
	private function object_texts(): array {
		$out = array();
		foreach ( $this->object_pairs() as [ $original, $translation ] ) {
			$out[] = $original;
			if ( null !== $translation ) {
				$out[] = $translation;
			}
		}
		return $out;
	}

	/** @return list<array{0: string, 1: string|null}> */
	private function object_pairs(): array {
		global $wpdb;
		$out = array();
		foreach ( Served::collected_objects() as $type => $ids ) {
			$ids = true === $ids ? array() : array_map( 'intval', array_slice( $ids, 0, 1000 ) );
			if ( ! $ids && true !== ( Served::collected_objects()[ $type ] ?? null ) ) {
				continue;
			}
			$lang_id = (int) $this->lang?->id;
			$rows    = $ids
				? $wpdb->get_results( $wpdb->prepare( 'SELECT s.text, t.text tr FROM %i f JOIN %i s ON s.id = f.source_id LEFT JOIN %i t ON t.source_id = s.id AND t.lang_id = %d AND t.context_id = 0 AND t.form = 0 WHERE f.object_type = %d AND f.object_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') AND ( t.source_id IS NOT NULL OR EXISTS ( SELECT 1 FROM %i q WHERE q.source_id = s.id AND q.lang_id = %d ) ) LIMIT 20000', Schema::table( 'object_fields' ), Schema::table( 'sources' ), Schema::table( 'translations' ), $lang_id, (int) $type, ...array_merge( $ids, array( Schema::table( 'queue' ), $lang_id ) ) ) ) // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- one %d per id: the checker cannot count a variable-length IN list.
				: $wpdb->get_results( $wpdb->prepare( 'SELECT s.text, t.text tr FROM %i f JOIN %i s ON s.id = f.source_id LEFT JOIN %i t ON t.source_id = s.id AND t.lang_id = %d AND t.context_id = 0 AND t.form = 0 WHERE f.object_type = %d AND ( t.source_id IS NOT NULL OR EXISTS ( SELECT 1 FROM %i q WHERE q.source_id = s.id AND q.lang_id = %d ) ) LIMIT 20000', Schema::table( 'object_fields' ), Schema::table( 'sources' ), Schema::table( 'translations' ), $lang_id, (int) $type, Schema::table( 'queue' ), $lang_id ) );
			foreach ( (array) $rows as $r ) {
				$out[] = array( (string) $r->text, null === $r->tr ? null : (string) $r->tr );
			}
		}
		return $out;
	}

	/** @param list<array{0: array<string, mixed>, 1: string, 2: int, 3: string}> $unknown */
	private function note( array $unknown ): void {
		if ( 'GET' !== \TarkvaAit\Core\Request::method() || 200 !== http_response_code() || is_search() || is_404() || is_preview() ) {
			return;
		}
		$url = $this->lang ? $this->plugin->get( 'alternates' )->url_for( $this->lang ) : null;
		if ( ! $url ) {
			return;
		}
		self::set_states( array_slice( array_values( array_unique( array_column( $unknown, 3 ) ) ), 0, self::MAX_PER_PAGE ), self::STATE_PENDING );
		self::queue_url( $url );
	}

	/** @param list<array{0: array<string, mixed>, 1: string}> $edits */
	private static function apply( string $html, array $edits ): string {
		$attr = array();
		$text = array();
		foreach ( $edits as [ $u, $tr ] ) {
			if ( 'attr' === $u['kind'] ) {
				$attr[ (int) $u['start'] ] = array( (int) $u['end'], esc_attr( $tr ) );
			} else {
				$text[] = array( $u, $tr );
			}
		}
		$ranges = array();
		foreach ( $text as [ $u, $tr ] ) {
			$start = (int) $u['start'];
			$end   = (int) $u['end'];
			if ( 'text' === $u['kind'] && $u['tags'] ) {
				$tags = array();
				foreach ( $u['tags'] as [ $name, $raw, $offset ] ) {
					$tags[] = array( $name, self::edit_tag( (string) $raw, (int) $offset, $attr ), (int) $offset );
				}
				$new = PageText::restore( $tr, $tags );
				if ( null === $new ) {
					continue;
				}
				$trusted = '';
				foreach ( $tags as [ $tag_name, $tag_raw ] ) {
					$trusted .= $tag_raw . '<' . $tag_name . '></' . $tag_name . '>';
				}
				$new = \TarkvaAit\Store\Kses::html( $new, $trusted );
			} else {
				$new = esc_html( $tr );
			}
			$ranges[ $start ] = array( $end, $new );
		}
		foreach ( $attr as $start => [ $end, $new ] ) {
			if ( ! self::inside( $start, $ranges ) ) {
				$ranges[ $start ] = array( $end, $new );
			}
		}
		krsort( $ranges );
		$limit = PHP_INT_MAX;
		foreach ( $ranges as $start => [ $end, $new ] ) {
			if ( $end > $limit ) {
				continue;
			}
			$html  = substr_replace( $html, $new, $start, $end - $start );
			$limit = $start;
		}
		return $html;
	}

	/** @param array<int, array{0: int, 1: string}> $attr */
	private static function edit_tag( string $raw, int $offset, array &$attr ): string {
		$end  = $offset + strlen( $raw );
		$hits = array_filter( $attr, static fn( $a, $s ) => $s >= $offset && $a[0] <= $end, ARRAY_FILTER_USE_BOTH );
		krsort( $hits );
		foreach ( $hits as $s => [ $e, $new ] ) {
			$raw = substr_replace( $raw, $new, $s - $offset, $e - $s );
			unset( $attr[ $s ] );
		}
		return $raw;
	}

	/** @param array<int, array{0: int, 1: string}> $ranges */
	private static function inside( int $pos, array $ranges ): bool {
		foreach ( $ranges as $start => [ $end ] ) {
			if ( $pos >= $start && $pos < $end ) {
				return true;
			}
		}
		return false;
	}

	/** @return string[] */
	private function language_names(): array {
		$out = array();
		foreach ( $this->plugin->registry()->all() as $l ) {
			array_push( $out, $l->name, $l->native_name, $l->full_name(), $l->locale, (string) $l->url_slug );
		}
		return $out;
	}

	private function collect( Language $source ): void {
		$this->source_url = (string) $this->plugin->get( 'alternates' )->url_for( $source );
		$this->page_url   = (string) $this->plugin->get( 'alternates' )->url_for( $this->lang );
		$obj              = get_queried_object();
		if ( $obj instanceof \WP_Post ) {
			$this->object = array( TextStore::OBJ_POST, (int) $obj->ID );
		} elseif ( $obj instanceof \WP_Term ) {
			$this->object = array( TextStore::OBJ_TERM, (int) $obj->term_id );
		} else {
			$path         = (string) wp_parse_url( $this->source_url, PHP_URL_PATH );
			$this->object = array( TextStore::OBJ_EXT, (int) crc32( 'page:' . $path ) );
		}
	}

	public function confirm(): void {
		if ( '' === $this->source_url || ( ! $this->candidates && ! $this->present ) ) {
			return;
		}
		$source = $this->plugin->registry()->source();
		if ( ! $source ) {
			return;
		}
		$keys = array();
		if ( $this->candidates ) {
			$response = wp_remote_get( self::fetch_url( add_query_arg( 'tarkva_ait_source', (string) time(), $this->source_url ) ), self::request_args( 20 ) );
			if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
				if ( '' !== $this->page_url && empty( $_GET['tarkva_ait_retry'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the check request's own marker, set by next()
					self::queue_url( $this->page_url, self::RETRY );
				}
				return;
			}
			$body = (string) wp_remote_retrieve_body( $response );
			$keys = (array) apply_filters( 'tarkva_ait_page_keys', PageText::keys( $body ), $body );
		}
		$recorded = array();
		$rejected = array();
		foreach ( $this->candidates as $hash => [ $norm, $format, $folded ] ) {
			if ( isset( $keys[ $folded ] ) && (bool) apply_filters( 'tarkva_ait_html_record', true, $norm, 'page' ) ) {
				$recorded[ $hash ] = array( $norm, $format );
			} else {
				$rejected[] = $hash;
			}
		}
		$store = $this->plugin->get( 'text_store' );
		$queue = $this->plugin->get( 'queue' );
		$path  = (string) wp_parse_url( $this->source_url, PHP_URL_PATH );
		$ids   = array();
		foreach ( $recorded as [ $norm, $format ] ) {
			$sid   = $store->source_id( $norm, $format, $source->id );
			$ids[] = $sid;
			foreach ( $this->plugin->registry()->targets() as $lang ) {
				if ( ! $store->translation( $sid, $lang->id ) ) {
					$queue->enqueue_once( $sid, $lang->id, QueueStore::KIND_TEXT, QueueStore::PRIO_SHORT, array( 'type' => 'page', 'field' => $path ) );
				}
			}
		}
		self::set_states( array_keys( $recorded ), self::STATE_RECORDED );
		self::set_states( $rejected, self::STATE_REJECTED );
		global $wpdb;
		$present = array_keys( $this->present );
		foreach ( array_chunk( $present, 500 ) as $chunk ) {
			$ids = array_merge( $ids, array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE hash IN (' . implode( ',', array_fill( 0, count( $chunk ), '%s' ) ) . ')', array_merge( array( Schema::table( 'sources' ) ), $chunk ) ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- a list of %s placeholders filled from $chunk.
		}
		[ $type, $id ] = $this->object;
		if ( $type ) {
			$store->add_object_strings( $type, $id, self::KIND, $ids );
		}
	}

	/** @param string[] $hashes */
	private static function set_states( array $hashes, int $state ): void {
		global $wpdb;
		$today = gmdate( 'Y-m-d' );
		foreach ( array_chunk( $hashes, 200 ) as $chunk ) {
			$args = array( Schema::table( 'page_texts' ) );
			foreach ( $chunk as $hash ) {
				array_push( $args, $hash, $state, $today );
			}
			$wpdb->query( $wpdb->prepare( 'INSERT INTO %i (hash, state, checked) VALUES ' . implode( ',', array_fill( 0, count( $chunk ), '(%s, %d, %s)' ) ) . ' ON DUPLICATE KEY UPDATE state = VALUES(state), checked = VALUES(checked)', $args ) ); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- one row of placeholders per item; the checker cannot count a variable-length VALUES list
		}
	}

	/** @param int $mark */
	public static function queue_url( string $url, int $mark = 0 ): void {
		$urls = get_option( self::URLS, array() );
		$urls = is_array( $urls ) ? $urls : array();
		if ( isset( $urls[ $url ] ) || count( $urls ) >= self::MAX_URLS ) {
			return;
		}
		$urls[ $url ] = $mark ?: time();
		update_option( self::URLS, $urls, false );
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_single_event( time(), self::HOOK );
		}
	}

	private static function parallel(): int {
		return max( 1, min( 8, (int) apply_filters( 'tarkva_ait_capture_parallel', \TarkvaAit\Core\Speed::page_checks() ) ) );
	}

	public function run(): void {
		$urls = get_option( self::URLS, array() );
		if ( ( ! is_array( $urls ) || ! $urls ) && '' === (string) get_option( self::WALK, '' ) ) {
			return;
		}
		if ( time() - (int) get_option( self::HEARTBEAT, 0 ) > 90 ) {
			for ( $i = 0; $i < self::parallel(); $i++ ) {
				self::next();
			}
		}
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_single_event( time() + 120, self::HOOK );
		}
	}

	public static function next(): void {
		wp_cache_delete( self::URLS, 'options' );
		$urls = get_option( self::URLS, array() );
		$url  = is_array( $urls ) && $urls ? (string) array_key_first( $urls ) : '';
		$args = array( 'tarkva_ait_check' => (string) time() );
		if ( '' !== $url ) {
			if ( self::RETRY === (int) $urls[ $url ] ) {
				$args['tarkva_ait_retry'] = '1';
			}
			unset( $urls[ $url ] );
			update_option( self::URLS, $urls, false );
		} else {
			$url = self::walk_next();
		}
		if ( '' === $url ) {
			return;
		}
		$request                            = self::request_args( 1 );
		$request['redirection']             = 0;
		$request['headers'][ self::HEADER ] = self::secret();
		wp_remote_get( self::fetch_url( add_query_arg( $args, $url ) ), $request );
	}

	private static function walk_next(): string {
		global $wpdb;
		$lang = self::check_language();
		for ( $tries = 0; $lang && $tries < 50; $tries++ ) {
			$at = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, self::WALK ) );
			if ( ! is_string( $at ) || ! preg_match( '/^([pt]):(\d+)$/', $at, $m ) ) {
				return '';
			}
			[ , $stage, $after ] = $m;
			$id                  = self::walk_after( $stage, (int) $after );
			if ( 0 === $id && 'p' === $stage ) {
				$next = 't:0';
			} elseif ( 0 === $id ) {
				$next = '';
			} else {
				$next = $stage . ':' . $id;
			}
			if ( 1 !== (int) $wpdb->query( $wpdb->prepare( 'UPDATE %i SET option_value = %s WHERE option_name = %s AND option_value = %s', $wpdb->options, $next, self::WALK, $at ) ) ) {
				continue;
			}
			wp_cache_delete( self::WALK, 'options' );
			if ( '' === $next ) {
				self::walk_finished();
				return '';
			}
			if ( 0 === $id ) {
				continue;
			}
			$link = \TarkvaAit\Plugin::instance()->get( 'links' )->in_language( $lang, static fn() => 'p' === $stage ? get_permalink( $id ) : get_term_link( $id ) );
			if ( is_string( $link ) && '' !== $link ) {
				return $link;
			}
		}
		return '';
	}

	private static function walk_after( string $stage, int $after ): int {
		global $wpdb;
		if ( 'p' === $stage ) {
			$types = array_values( array_filter( array_diff( get_post_types( array( 'public' => true ) ), array( 'attachment' ) ), static fn( string $type ): bool => ! \TarkvaAit\Store\FieldRegistry::waits_for_page( $type ) ) );
			return $types ? (int) $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM %i WHERE post_status = 'publish' AND ID > %d AND post_type IN (" . implode( ',', array_fill( 0, count( $types ), '%s' ) ) . ') ORDER BY ID LIMIT 1', array_merge( array( $wpdb->posts, $after ), $types ) ) ) : 0; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- only %s placeholders, one per type
		}
		$types = array_values( get_taxonomies( array( 'public' => true ) ) );
		return $types ? (int) $wpdb->get_var( $wpdb->prepare( 'SELECT term_id FROM %i WHERE count > 0 AND term_id > %d AND taxonomy IN (' . implode( ',', array_fill( 0, count( $types ), '%s' ) ) . ') ORDER BY term_id LIMIT 1', array_merge( array( $wpdb->term_taxonomy, $after ), $types ) ) ) : 0; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- only %s placeholders, one per taxonomy
	}

	private static function walk_finished(): void {
		delete_option( self::WALK );
		if ( get_option( self::LATER ) && ! wp_next_scheduled( self::SECOND_HOOK ) ) {
			wp_schedule_single_event( time() + 6 * HOUR_IN_SECONDS, self::SECOND_HOOK );
		}
	}

	private static function look_later( string $url ): void {
		$urls = get_option( self::LATER, array() );
		$urls = is_array( $urls ) ? $urls : array();
		if ( '' !== $url && ! isset( $urls[ $url ] ) && count( $urls ) < 500 ) {
			$urls[ $url ] = true;
			update_option( self::LATER, $urls, false );
		}
	}

	public function second_pass(): void {
		foreach ( array_keys( (array) get_option( self::LATER, array() ) ) as $url ) {
			self::queue_url( (string) $url );
		}
		delete_option( self::LATER );
	}

	private static function check_language(): ?Language {
		foreach ( \TarkvaAit\Plugin::instance()->registry()->targets( true ) as $lang ) {
			if ( $lang->is_public() ) {
				return $lang;
			}
		}
		return null;
	}

	/** @return array<string, mixed> */
	private static function request_args( float $timeout ): array {
		return array(
			'timeout'     => $timeout,
			'redirection' => 3,
			'sslverify'   => (bool) apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core's own filter for requests to the site itself
			'headers'     => array( 'Cache-Control' => 'no-cache' ),
		);
	}

	private static function fetch_url( string $url ): string {
		return (string) apply_filters( 'tarkva_ait_capture_fetch_url', $url );
	}

	private static function secret(): string {
		$secret = (string) get_option( self::SECRET, '' );
		if ( '' === $secret ) {
			$secret = wp_generate_password( 32, false );
			update_option( self::SECRET, $secret, true );
		}
		return $secret;
	}

	public function schedule_seed(): void {
		if ( ! wp_next_scheduled( self::SEED_HOOK ) ) {
			wp_schedule_single_event( time(), self::SEED_HOOK );
		}
	}

	public function language_updated( Language $lang, Language $before ): void {
		if ( $lang->is_active() && ! $before->is_active() ) {
			$this->schedule_seed();
		}
	}

	public function seed(): void {
		global $wpdb;
		$lang = self::check_language();
		if ( ! $lang ) {
			return;
		}
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE state = %d', Schema::table( 'page_texts' ), self::STATE_REJECTED ) );
		update_option( self::WALK, 'p:0', false );
		wp_clear_scheduled_hook( self::SECOND_HOOK );
		$urls = $this->plugin->get( 'links' )->in_language(
			$lang,
			static function (): array {
				$urls  = array( home_url( '/' ) );
				$pages = get_posts( array( 'post_type' => 'page', 'post_status' => 'publish', 'numberposts' => 200, 'fields' => 'ids', 'orderby' => 'menu_order', 'order' => 'ASC' ) );
				foreach ( $pages as $id ) {
					$urls[] = (string) get_permalink( (int) $id );
				}
				foreach ( get_post_types( array( 'public' => true ) ) as $type ) {
					if ( in_array( $type, array( 'page', 'attachment' ), true ) || \TarkvaAit\Store\FieldRegistry::waits_for_page( $type ) ) {
						continue;
					}
					foreach ( get_posts( array( 'post_type' => $type, 'post_status' => 'publish', 'numberposts' => 3, 'fields' => 'ids' ) ) as $id ) {
						$urls[] = (string) get_permalink( (int) $id );
					}
					$archive = get_post_type_archive_link( $type );
					if ( is_string( $archive ) ) {
						$urls[] = $archive;
					}
				}
				foreach ( get_taxonomies( array( 'public' => true ) ) as $tax ) {
					$terms = get_terms( array( 'taxonomy' => $tax, 'number' => 3, 'hide_empty' => true, 'orderby' => 'count', 'order' => 'DESC' ) );
					foreach ( is_array( $terms ) ? $terms : array() as $term ) {
						$link = get_term_link( $term );
						if ( is_string( $link ) ) {
							$urls[] = $link;
						}
					}
				}
				return $urls;
			}
		);
		foreach ( array_unique( array_filter( (array) $urls ) ) as $url ) {
			self::queue_url( (string) $url );
		}
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_single_event( time(), self::HOOK );
		}
	}

	public function post_saved( mixed $post_id ): void {
		$post_id = (int) $post_id;
		$type    = (string) get_post_type( $post_id );
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) || 'publish' !== get_post_status( $post_id ) || ! is_post_type_viewable( $type ) || \TarkvaAit\Store\FieldRegistry::waits_for_page( $type ) ) {
			return;
		}
		if ( count( (array) get_option( self::URLS, array() ) ) >= self::SAVE_QUEUE_LIMIT ) {
			return;
		}
		$lang = self::check_language();
		$url  = $lang ? $this->plugin->get( 'links' )->in_language( $lang, static fn() => get_permalink( $post_id ) ) : '';
		if ( is_string( $url ) && '' !== $url ) {
			self::queue_url( $url );
		}
	}
}
