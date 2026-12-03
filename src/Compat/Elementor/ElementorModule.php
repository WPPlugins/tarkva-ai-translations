<?php

namespace TarkvaAit\Compat\Elementor;

use TarkvaAit\Core\Module;
use TarkvaAit\Plugin;
use TarkvaAit\Queue\QueueStore;
use TarkvaAit\Routing\LinkGenerator;
use TarkvaAit\Store\Schema;
use TarkvaAit\Store\Status;
use TarkvaAit\Store\Text;
use TarkvaAit\Store\TextStore;
use TarkvaAit\Routing\LinkTranslator;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- plugin-owned tables (Schema::table()); values always go through $wpdb->prepare().

final class ElementorModule implements Module {
	private const SYNC_ALL_HOOK    = 'tarkva_ait_elementor_sync_all';
	private const SYNC_ALL_OPTION  = 'tarkva_ait_elementor_synced';
	private const SYNC_ALL_VERSION = 1;

	private ?Plugin $plugin = null;

	private ?FieldMap $fields = null;

	private ?RequestGuard $guard = null;

	private ?Syncer $syncer = null;

	private ?Renderer $renderer = null;

	private ?LinkTranslator $links = null;

	/** @var array<int, true> */
	private array $deferred = array();

	private bool $active = false;

	public static function detect(): bool {
		return did_action( 'elementor/loaded' ) > 0 || class_exists( '\Elementor\Plugin', false ) || defined( 'ELEMENTOR_VERSION' );
	}

	public function register( Plugin $plugin ): void {
		$this->plugin = $plugin;
		if ( self::detect() ) {
			$this->setup();
			return;
		}
		add_action( 'plugins_loaded', array( $this, 'late_setup' ), 0 );
	}

	/** @param mixed ...$args */
	public function late_setup( mixed ...$args ): void {
		if ( ! $this->active && self::detect() ) {
			$this->setup();
		}
	}

	private function setup(): void {
		$plugin = $this->plugin;
		if ( ! $plugin || $this->active || ! $plugin->registry()->is_configured() ) {
			return;
		}
		$this->active = true;
		$plugin->set( 'elementor', fn() => $this );

		add_action( 'elementor/document/before_save', array( $this, 'on_before_save' ), 1, 0 );
		add_action( 'elementor/document/after_save', array( $this, 'on_after_save' ), 99, 2 );
		add_action( 'updated_post_meta', array( $this, 'on_meta' ), 20, 3 );
		add_action( 'added_post_meta', array( $this, 'on_meta' ), 20, 3 );
		add_action( 'save_post', array( $this, 'on_save_post' ), 30, 1 );
		add_action( 'tarkva_ait_sync_finished', array( $this, 'sync_all' ), 20, 0 );
		add_action( 'tarkva_ait_post_changed', array( $this, 'on_save_post' ), 10, 1 );
		add_action( self::SYNC_ALL_HOOK, array( $this, 'sync_all' ), 10, 0 );
		if ( self::SYNC_ALL_VERSION !== (int) get_option( self::SYNC_ALL_OPTION, 0 ) && ! wp_next_scheduled( self::SYNC_ALL_HOOK ) ) {
			update_option( self::SYNC_ALL_OPTION, self::SYNC_ALL_VERSION, false );
			wp_schedule_single_event( time(), self::SYNC_ALL_HOOK );
		}
		add_action( 'deleted_post', array( $this, 'on_deleted_post' ), 20, 1 );
		add_action( 'init', array( $this, 'run_deferred' ), 99, 0 );
		add_filter( 'tarkva_ait_post_fields_for_post', array( $this, 'filter_post_fields' ), 10, 2 );
		( new LanguageVisibility( $plugin ) )->register();

		foreach ( array( 'save_post', 'deleted_post', 'edited_term', 'delete_term', 'tarkva_ait_slug_changed', 'tarkva_ait_language_updated', 'tarkva_ait_language_removed', 'update_option_permalink_structure' ) as $hook ) {
			add_action( $hook, array( $this, 'flush_links' ), 99, 0 );
		}

		if ( ! is_admin() || wp_doing_ajax() ) {
			add_filter( 'elementor/frontend/builder_content_data', array( $this, 'filter_builder_data' ), 20, 2 );
			add_filter( 'pre_option_elementor_element_cache_ttl', array( $this, 'filter_element_cache_ttl' ), 10, 1 );
			add_filter( 'elementor/widget/render_content', array( $this, 'widget_links' ), 20, 1 );
		}
	}

	public function widget_links( mixed $content ): mixed {
		if ( ! is_string( $content ) || false === stripos( $content, 'href' ) ) {
			return $content;
		}
		try {
			$lang = $this->guard()->render_language();
			if ( ! $lang ) {
				return $content;
			}
			$this->renderer();
			$links = $this->links;
			return $links ? \TarkvaAit\Routing\UrlRules::rewrite_hrefs( $content, static fn( string $url ): ?string => $links->translate( $url, $lang ) ) : $content;
		} catch ( \Throwable $e ) {
			$this->log( $e );
			return $content;
		}
	}

	public function fields(): FieldMap {
		return $this->fields ??= new FieldMap();
	}

	/** @param mixed $fields */
	public function filter_post_fields( mixed $fields, mixed $post = null ): mixed {
		if ( ! is_array( $fields ) || ! $post instanceof \WP_Post ) {
			return $fields;
		}
		if ( 'elementor_library' === $post->post_type ) {
			return array();
		}
		if ( 'builder' === get_post_meta( $post->ID, '_elementor_edit_mode', true ) ) {
			unset( $fields['post_content'] );
		}
		return $fields;
	}

	public function guard(): RequestGuard {
		return $this->guard ??= new RequestGuard( $this->plugin()->context() );
	}

	public function syncer(): Syncer {
		$queue = $this->plugin()->get( 'queue' );
		return $this->syncer ??= new Syncer( $this->plugin()->registry(), $this->store(), $queue instanceof QueueStore ? $queue : new QueueStore(), $this->fields() );
	}

	public function renderer(): Renderer {
		if ( null === $this->renderer ) {
			$links = $this->plugin()->get( 'links' );
			if ( ! $links instanceof LinkGenerator ) {
				throw new \LogicException( 'links service missing' );
			}
			$this->links    = new LinkTranslator( $this->plugin()->registry(), $links );
			$this->renderer = new Renderer( $this->plugin()->registry(), $this->store(), $this->fields(), $this->links );
		}
		return $this->renderer;
	}

	public function on_before_save(): void {
		$this->guard()->begin_save();
	}

	/** @param mixed ...$rest */
	public function on_after_save( mixed $document = null, mixed ...$rest ): void {
		$this->guard()->end_save();
		try {
			if ( is_object( $document ) && method_exists( $document, 'get_post' ) ) {
				$post = $document->get_post();
				if ( $post instanceof \WP_Post ) {
					$this->sync( $post->ID );
				}
			}
		} catch ( \Throwable $e ) {
			$this->log( $e );
		}
	}

	/** @param mixed ...$rest */
	public function on_meta( mixed $meta_id = 0, mixed $post_id = 0, mixed $key = '', mixed ...$rest ): void {
		if ( '_elementor_data' === $key || '_elementor_edit_mode' === $key ) {
			$this->sync( (int) $post_id );
		}
	}

	/** @param mixed ...$rest */
	public function on_save_post( mixed $post_id = 0, mixed ...$rest ): void {
		$post_id = (int) $post_id;
		if ( $post_id > 0 && ( Syncer::raw_data( $post_id ) || '' !== (string) get_post_meta( $post_id, Syncer::SYNC_META, true ) ) ) {
			$this->sync( $post_id );
		}
	}

	public function sync_all(): void {
		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( 300 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- background job over all Elementor documents
		}
		foreach ( $this->syncer()->builder_post_ids() as $i => $id ) {
			$this->sync( $id );
			if ( 0 === ( $i + 1 ) % 100 ) {
				wp_cache_flush_runtime();
			}
		}
	}

	/** @param mixed ...$rest */
	public function on_deleted_post( mixed $post_id = 0, mixed ...$rest ): void {
		try {
			$this->syncer()->forget_post( (int) $post_id );
		} catch ( \Throwable $e ) {
			$this->log( $e );
		}
	}

	public function run_deferred(): void {
		$ids            = array_keys( $this->deferred );
		$this->deferred = array();
		foreach ( $ids as $id ) {
			$this->sync( $id );
		}
	}

	private function sync( int $post_id ): void {
		if ( $post_id <= 0 ) {
			return;
		}
		if ( ! did_action( 'init' ) ) {
			$this->deferred[ $post_id ] = true;
			return;
		}
		try {
			$this->syncer()->sync_post( $post_id );
		} catch ( \Throwable $e ) {
			$this->log( $e );
		}
	}

	public function flush_links(): void {
		try {
			$this->renderer();
			$this->links?->flush();
		} catch ( \Throwable $e ) {
			$this->log( $e );
		}
	}

	/** @param mixed ...$rest */
	public function filter_builder_data( mixed $data, mixed ...$rest ): mixed {
		if ( ! is_array( $data ) || ! $data ) {
			return $data;
		}
		try {
			$lang = $this->guard()->render_language();
			return $lang ? $this->renderer()->translate( $data, $lang ) : $data;
		} catch ( \Throwable $e ) {
			$this->log( $e );
			return $data;
		}
	}

	public function filter_element_cache_ttl( mixed $value ): mixed {
		try {
			return $this->guard()->render_language() ? 'disable' : $value;
		} catch ( \Throwable $e ) {
			return $value;
		}
	}

	/** @return array<int, array{source_id: int, text: string, format: int, kind: string, places: string[], translation: ?string, status: ?int}> */
	public function strings_for_post( int $post_id, int $lang_id ): array {
		global $wpdb;
		$source = $this->plugin()->registry()->source();
		$raw    = Syncer::raw_data( $post_id );
		$data   = null === $raw ? null : json_decode( $raw, true );
		if ( ! $source || ! is_array( $data ) ) {
			return array();
		}
		$rows = array();
		foreach ( ( new DataWalker( $this->fields()->get() ) )->collect( $data ) as $unit ) {
			if ( DataWalker::KIND_LINK === $unit['kind'] || DataWalker::is_skippable( $unit['text'], $unit['kind'] ) ) {
				continue;
			}
			$format = DataWalker::format_for( $unit['kind'], $unit['text'] );
			$norm   = Text::normalize( $unit['text'], $format );
			if ( ! Text::is_translatable( $norm ) ) {
				continue;
			}
			$hash  = Text::hash( $norm, $format, $source->id );
			$place = $unit['type'] . ':' . $unit['setting'] . ( '' !== $unit['element'] ? '@' . $unit['element'] : '' );
			if ( isset( $rows[ $hash ] ) ) {
				$rows[ $hash ]['places'][] = $place;
				continue;
			}
			$rows[ $hash ] = array(
				'source_id'   => 0,
				'text'        => $norm,
				'format'      => $format,
				'kind'        => $unit['kind'],
				'places'      => array( $place ),
				'translation' => null,
				'status'      => null,
			);
		}
		if ( ! $rows ) {
			return array();
		}
		$hashes = array_keys( $rows );
		foreach ( array_chunk( $hashes, 500 ) as $chunk ) {
			// phpcs:ignore WordPress.DB.PreparedSQL -- placeholder list built from the chunk size; every value is bound
			$found = $wpdb->get_results( $wpdb->prepare( 'SELECT s.id, s.hash, t.text, t.status FROM %i s LEFT JOIN %i t ON t.source_id = s.id AND t.lang_id = %d AND t.context_id = 0 AND t.form = 0 WHERE s.hash IN (' . implode( ',', array_fill( 0, count( $chunk ), '%s' ) ) . ')', array_merge( array( Schema::table( 'sources' ), Schema::table( 'translations' ), $lang_id ), $chunk ) ) );
			foreach ( (array) $found as $r ) {
				$h = (string) $r->hash;
				if ( isset( $rows[ $h ] ) ) {
					$rows[ $h ]['source_id']   = (int) $r->id;
					$rows[ $h ]['translation'] = null === $r->text ? null : (string) $r->text;
					$rows[ $h ]['status']      = null === $r->status ? null : (int) $r->status;
				}
			}
		}
		return array_values( $rows );
	}

	public function save_translation( int $source_id, int $lang_id, string $text, int $status = Status::HUMAN ): bool {
		return $this->store()->save_translation( $source_id, $lang_id, $text, $status, 'manual' );
	}

	private function plugin(): Plugin {
		return $this->plugin ?? Plugin::instance();
	}

	private function store(): TextStore {
		$store = $this->plugin()->get( 'text_store' );
		return $store instanceof TextStore ? $store : new TextStore();
	}

	private function log( \Throwable $e ): void {
		do_action( 'tarkva_ait_elementor_error', $e );
	}
}
