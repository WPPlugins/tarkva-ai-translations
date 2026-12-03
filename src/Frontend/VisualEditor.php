<?php

namespace TarkvaAit\Frontend;

use TarkvaAit\Admin\AdminModule;
use TarkvaAit\Core\Module;
use TarkvaAit\Gettext\VisibleText;
use TarkvaAit\Html\PageText;
use TarkvaAit\Language\Language;
use TarkvaAit\Plugin;
use TarkvaAit\Store\Kses;
use TarkvaAit\Store\Schema;
use TarkvaAit\Store\Status;
use TarkvaAit\Store\Text;
use TarkvaAit\Store\TextStore;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- plugin-owned tables; values always go through $wpdb->prepare().

final class VisualEditor implements Module {

	public const PARAM = 'tarkva_ait_edit';

	private const NONCE = 'tarkva_ait_editor';

	private const MAX_TEXTS = 3000;

	private Plugin $plugin;

	/** @var array<mixed> */
	private array $found = array();

	public function register( Plugin $plugin ): void {
		$this->plugin = $plugin;
		if ( ! $plugin->registry()->is_configured() ) {
			return;
		}
		add_action( 'template_redirect', array( $this, 'start' ), 1 );
		add_action( 'wp_enqueue_scripts', array( $this, 'assets' ), 100 );
		add_action( 'wp_ajax_tarkva_ait_editor_texts', array( $this, 'texts' ) );
		add_action( 'wp_ajax_tarkva_ait_editor_save', array( $this, 'save' ) );
		add_action( 'wp_ajax_tarkva_ait_editor_ai', array( $this, 'translate' ) );
		add_action( 'wp_ajax_tarkva_ait_editor_all', array( $this, 'all' ) );
		add_action( 'admin_bar_menu', array( $this, 'admin_bar' ), 80 );
		add_filter( 'post_row_actions', array( $this, 'row_action' ), 10, 2 );
		add_filter( 'page_row_actions', array( $this, 'row_action' ), 10, 2 );
	}

	public function admin_bar( \WP_Admin_Bar $bar ): void {
		if ( ! current_user_can( AdminModule::CAP ) ) {
			return;
		}
		$obj = is_admin() ? self::edited_post() : get_queried_object();
		if ( is_admin() && ! $obj ) {
			return;
		}
		$args = array( 'page' => 'tarkva-ait-translations' );
		if ( $obj instanceof \WP_Post ) {
			$args += array( 'object_type' => 'post', 'object_id' => $obj->ID );
		} elseif ( $obj instanceof \WP_Term ) {
			$args += array( 'object_type' => 'term', 'object_id' => $obj->term_id );
		}
		$lang = $this->plugin->context()->current();
		if ( $lang && ! $lang->is_source() ) {
			$args['lang'] = $lang->locale;
		}
		$bar->add_node(
			array(
				'id'    => 'tarkva-ait-translate',
				'title' => '<span class="ab-icon dashicons dashicons-translation" style="margin-top:2px"></span>' . esc_html__( 'Translate page', 'tarkva-ai-translations' ),
				'href'  => $obj instanceof \WP_Post && is_admin() ? self::link( $obj ) : add_query_arg( self::PARAM, '1' ),
			)
		);
		$bar->add_node(
			array(
				'parent' => 'tarkva-ait-translate',
				'id'     => 'tarkva-ait-translate-list',
				'title'  => esc_html__( 'All texts of this page', 'tarkva-ai-translations' ),
				'href'   => add_query_arg( $args, admin_url( 'admin.php' ) ),
			)
		);
	}

	public function row_action( mixed $actions, mixed $post = null ): mixed {
		if ( is_array( $actions ) && $post instanceof \WP_Post && self::viewable( $post ) && current_user_can( AdminModule::CAP ) ) {
			$actions['tarkva-ait-translate'] = '<a href="' . esc_url( self::link( $post ) ) . '">' . esc_html__( 'Translate', 'tarkva-ai-translations' ) . '</a>';
		}
		return $actions;
	}

	private static function edited_post(): ?\WP_Post {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$post   = $screen && 'post' === $screen->base ? get_post() : null;
		return $post && self::viewable( $post ) ? $post : null;
	}

	private static function viewable( \WP_Post $post ): bool {
		return 'publish' === $post->post_status && is_post_type_viewable( $post->post_type );
	}

	private static function link( \WP_Post $post ): string {
		return add_query_arg( self::PARAM, '1', (string) get_permalink( $post ) );
	}

	private static function active(): bool {
		return isset( $_GET[ self::PARAM ] ) && ! is_admin() && current_user_can( AdminModule::CAP ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- opens a screen, changes nothing
	}

	public function start(): void {
		if ( ! self::active() ) {
			return;
		}
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- the page-cache plugins' shared constant
		}
		nocache_headers();
		$lang = $this->plugin->context()->current();
		if ( $lang && ! $lang->is_source() ) {
			return;
		}
		foreach ( $this->plugin->registry()->targets() as $target ) {
			$url = (string) $this->plugin->get( 'alternates' )->url_for( $target );
			if ( '' !== $url ) {
				wp_safe_redirect( add_query_arg( self::PARAM, '1', $url ) );
				exit;
			}
		}
	}

	public function assets(): void {
		$lang = $this->plugin->context()->current();
		if ( ! self::active() || ! $lang || $lang->is_source() ) {
			return;
		}
		$version = TARKVA_AIT_VERSION . '.' . (int) filemtime( TARKVA_AIT_DIR . 'assets/editor.js' );
		wp_enqueue_style( 'tarkva-ait-editor', plugins_url( 'assets/editor.css', TARKVA_AIT_FILE ), array(), $version );
		wp_enqueue_script( 'tarkva-ait-editor', plugins_url( 'assets/editor.js', TARKVA_AIT_FILE ), array(), $version, true );
		$languages = array();
		foreach ( $this->plugin->registry()->targets() as $target ) {
			$url = (string) $this->plugin->get( 'alternates' )->url_for( $target );
			if ( '' !== $url ) {
				$languages[] = array( 'name' => $target->name, 'url' => add_query_arg( self::PARAM, '1', $url ), 'current' => $target->id === $lang->id );
			}
		}
		$object = get_queried_object();
		wp_localize_script(
			'tarkva-ait-editor',
			'tarkvaAitEditor',
			array(
				'ajax'       => admin_url( 'admin-ajax.php' ),
				'nonce'      => wp_create_nonce( self::NONCE ),
				'lang'       => $lang->id,
				'param'      => self::PARAM,
				'objectType' => $object instanceof \WP_Post ? TextStore::OBJ_POST : ( $object instanceof \WP_Term ? TextStore::OBJ_TERM : 0 ),
				'objectId'   => $object instanceof \WP_Post ? $object->ID : ( $object instanceof \WP_Term ? $object->term_id : 0 ),
				'languages'  => $languages,
				'closeUrl'   => remove_query_arg( self::PARAM ),
				'i18n'       => array(
					'title'      => __( 'Translate this page', 'tarkva-ai-translations' ),
					'close'      => __( 'Close', 'tarkva-ai-translations' ),
					'links'      => __( 'Open links when clicked', 'tarkva-ai-translations' ),
					'linksHint'  => __( 'Off: clicking a link selects its text to translate.', 'tarkva-ai-translations' ),
					'find'       => __( 'Find a text on this page…', 'tarkva-ai-translations' ),
					'pick'       => __( 'Click any text on the page to translate it.', 'tarkva-ai-translations' ),
					'original'   => __( 'Original', 'tarkva-ai-translations' ),
					'translated' => __( 'Translations', 'tarkva-ai-translations' ),
					'showIn'     => __( 'Show the page in', 'tarkva-ai-translations' ),
					'thisPage'   => __( 'this page', 'tarkva-ai-translations' ),
					'saveAll'    => __( 'Save all', 'tarkva-ai-translations' ),
					'aiEmpty'    => __( 'Translate empty ones with AI', 'tarkva-ai-translations' ),
					'unsaved'    => __( 'Not saved', 'tarkva-ai-translations' ),
					'partOnly'   => __( 'This is part of a longer text, so only the language the page is shown in can be edited here.', 'tarkva-ai-translations' ),
					'states'     => array(
						0                => __( 'Not translated', 'tarkva-ai-translations' ),
						Status::MACHINE  => __( 'Automatic', 'tarkva-ai-translations' ),
						Status::HUMAN    => __( 'By hand', 'tarkva-ai-translations' ),
						Status::LOCKED   => __( 'Locked', 'tarkva-ai-translations' ),
						Status::IMPORTED => __( 'Imported', 'tarkva-ai-translations' ),
						Status::REVIEW   => __( 'To review', 'tarkva-ai-translations' ),
					),
					'save'       => __( 'Save', 'tarkva-ai-translations' ),
					'ai'         => __( 'Translate with AI', 'tarkva-ai-translations' ),
					'previous'   => __( 'Previous', 'tarkva-ai-translations' ),
					'next'       => __( 'Next', 'tarkva-ai-translations' ),
					'saved'      => __( 'Saved.', 'tarkva-ai-translations' ),
					'working'    => __( 'Working…', 'tarkva-ai-translations' ),
					'error'      => __( 'That did not work. Try again.', 'tarkva-ai-translations' ),
					'whole'      => __( 'This is part of a longer text that has no translation yet. Translate the whole text with AI first.', 'tarkva-ai-translations' ),
					'count'      => /* translators: %d: number of texts */ __( '%d texts on this page', 'tarkva-ai-translations' ),
					'open'       => /* translators: %d: number of texts */ __( '%d not translated yet, marked red', 'tarkva-ai-translations' ),
				),
			)
		);
	}

	private function language( int $id ): Language {
		if ( ! current_user_can( AdminModule::CAP ) ) {
			wp_send_json_error( array( 'message' => 'forbidden' ), 403 );
		}
		$lang = $this->plugin->registry()->by_id( $id );
		if ( ! $lang || $lang->is_source() ) {
			wp_send_json_error( array( 'message' => 'bad request' ), 400 );
		}
		return $lang;
	}

	public function texts(): void {
		check_ajax_referer( self::NONCE, 'nonce' );
		$lang   = $this->language( absint( $_POST['lang'] ?? 0 ) );
		$source = $this->plugin->registry()->source();
		$texts  = array_slice( array_values( (array) map_deep( wp_unslash( $_POST['texts'] ?? array() ), 'wp_kses_post' ) ), 0, self::MAX_TEXTS );
		$type   = absint( $_POST['object_type'] ?? 0 );
		$id     = absint( $_POST['object_id'] ?? 0 );
		$texts  = array_map( static fn( $t ): string => self::key( is_string( $t ) ? $t : '' ), $texts );
		if ( ! $source ) {
			wp_send_json_error( array( 'message' => 'bad request' ), 400 );
		}
		$this->found = array();
		$this->by_translation( $texts, $lang );
		$this->in_longer_texts( $texts, $type, $id, $lang );
		$this->by_original( $texts, $source, $lang );
		foreach ( $texts as $i => $text ) {
			$this->found[ $i ] ??= array( 'kind' => 'new', 'ids' => array(), 'source' => $text, 'translation' => '' );
		}
		ksort( $this->found );
		wp_send_json_success( array_map( static fn( array $f ): array => array_merge( $f, array( 'source' => \TarkvaAit\Store\Kses::script( (string) $f['source'], (string) $f['source'] ), 'translation' => \TarkvaAit\Store\Kses::script( (string) $f['translation'], (string) $f['source'] ) ) ), $this->found ) );
	}

	public function all(): void {
		check_ajax_referer( self::NONCE, 'nonce' );
		$this->language( absint( $_POST['lang'] ?? 0 ) );
		$ids   = wp_parse_id_list( sanitize_text_field( wp_unslash( $_POST['ids'] ?? '' ) ) );
		$id    = (int) ( $ids[0] ?? 0 );
		$store = $this->plugin->get( 'text_store' );
		$out   = array();
		foreach ( $this->plugin->registry()->targets() as $target ) {
			$row   = $id ? $store->translation( $id, $target->id ) : null;
			$out[] = array(
				'lang'   => $target->id,
				'name'   => esc_html( $target->name ),
				'text'   => $row ? \TarkvaAit\Store\Kses::script( (string) $row->text, (string) ( $store->source( $id )->text ?? '' ) ) : '',
				'status' => $row ? (int) $row->status : 0,
			);
		}
		wp_send_json_success( $out );
	}

	/** @param string[] $texts */
	private function by_translation( array $texts, Language $lang ): void {
		global $wpdb;
		$where = array();
		foreach ( $texts as $i => $text ) {
			$where[ $text ][]                = $i;
			$where[ self::plain( $text ) ][] = $i;
		}
		foreach ( array_chunk( array_keys( $where ), 300 ) as $chunk ) {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT t.source_id, t.text tr, s.text src FROM %i t JOIN %i s ON s.id = t.source_id WHERE t.lang_id = %d AND t.context_id = 0 AND t.form = 0 AND t.text IN (' . implode( ',', array_fill( 0, count( $chunk ), '%s' ) ) . ') LIMIT 5000', array_merge( array( Schema::table( 'translations' ), Schema::table( 'sources' ), $lang->id ), array_map( 'strval', $chunk ) ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- plugin-owned tables, only %s placeholders, one per text
			foreach ( (array) $rows as $row ) {
				foreach ( $where[ (string) $row->tr ] ?? array() as $i ) {
					$this->found[ $i ]        ??= array( 'kind' => 'text', 'ids' => array(), 'source' => self::readable( (string) $row->src ), 'translation' => (string) $row->tr );
					$this->found[ $i ]['ids'][] = (int) $row->source_id;
					$this->found[ $i ]['ids']   = array_values( array_unique( $this->found[ $i ]['ids'] ) );
				}
			}
		}
	}

	/** @param string[] $texts */
	private function by_original( array $texts, Language $source, Language $lang ): void {
		global $wpdb;
		$hashes = array();
		foreach ( $texts as $i => $text ) {
			if ( isset( $this->found[ $i ] ) ) {
				continue;
			}
			foreach ( array( Text::FORMAT_PLAIN, Text::FORMAT_HTML ) as $format ) {
				$hashes[ Text::hash( Text::normalize( $text, $format ), $format, $source->id ) ][] = $i;
			}
		}
		foreach ( array_chunk( array_keys( $hashes ), 500 ) as $chunk ) {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT s.id, s.hash, s.text, t.text tr FROM %i s LEFT JOIN %i t ON t.source_id = s.id AND t.lang_id = %d AND t.context_id = 0 AND t.form = 0 WHERE s.hash IN (' . implode( ',', array_fill( 0, count( $chunk ), '%s' ) ) . ')', array_merge( array( Schema::table( 'sources' ), Schema::table( 'translations' ), $lang->id ), array_map( 'strval', $chunk ) ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- plugin-owned tables, only %s placeholders, one per hash
			foreach ( (array) $rows as $row ) {
				foreach ( $hashes[ (string) $row->hash ] ?? array() as $i ) {
					$this->found[ $i ] ??= array( 'kind' => 'text', 'ids' => array( (int) $row->id ), 'source' => self::readable( (string) $row->text ), 'translation' => (string) $row->tr );
				}
			}
		}
	}

	/** @param string[] $texts */
	private function in_longer_texts( array $texts, int $type, int $id, Language $lang ): void {
		global $wpdb;
		if ( ! $type || ! $id ) {
			return;
		}
		$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT s.id, s.text src, t.text tr FROM %i f JOIN %i s ON s.id = f.source_id LEFT JOIN %i t ON t.source_id = s.id AND t.lang_id = %d AND t.context_id = 0 AND t.form = 0 WHERE f.object_type = %d AND f.object_id = %d UNION SELECT s.id, s.text src, t.text tr FROM %i f JOIN %i s ON s.id = f.source_id LEFT JOIN %i t ON t.source_id = s.id AND t.lang_id = %d AND t.context_id = 0 AND t.form = 0 WHERE f.object_type = %d AND f.object_id = %d', Schema::table( 'object_fields' ), Schema::table( 'sources' ), Schema::table( 'translations' ), $lang->id, $type, $id, Schema::table( 'object_strings' ), Schema::table( 'sources' ), Schema::table( 'translations' ), $lang->id, $type, $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- plugin-owned tables, values go through prepare()
		$longs = array();
		foreach ( (array) $rows as $row ) {
			$longs[] = array( $row, self::comparable( (string) $row->tr ), self::comparable( (string) $row->src ) );
		}
		foreach ( $texts as $i => $text ) {
			if ( isset( $this->found[ $i ] ) || '' === $text ) {
				continue;
			}
			$fold = VisibleText::fold( $text );
			foreach ( $longs as [ $row, $tr, $src ] ) {
				if ( '' !== $tr && self::is_piece( $fold, $tr ) ) {
					$this->found[ $i ] = array( 'kind' => 'part', 'ids' => array( (int) $row->id ), 'source' => self::counterpart( (string) $row->src, (string) $row->tr, $fold ), 'translation' => $text );
					break;
				}
				if ( '' === $tr && self::is_piece( $fold, $src ) ) {
					$this->found[ $i ] = array( 'kind' => 'part', 'ids' => array( (int) $row->id ), 'source' => $text, 'translation' => '' );
					break;
				}
			}
		}
	}

	/** @return string[] */
	private static function pieces( string $html ): array {
		return array_values( array_filter( array_map( 'trim', preg_split( '#<!--.*?-->|</?(?:p|h[1-6]|li|ul|ol|dl|dt|dd|td|th|tr|table|thead|tbody|div|blockquote|figure|figcaption|section|article|br)\b[^>]*>#is', $html ) ?: array() ), static fn( string $p ): bool => '' !== $p ) );
	}

	private static function is_piece( string $fold, string $comparable ): bool {
		foreach ( self::pieces( $comparable ) as $piece ) {
			while ( $piece !== $fold && preg_match( '#^<([a-z][a-z0-9]*)>(.*)</\1>$#is', $piece, $wrapped ) ) {
				$piece = trim( $wrapped[2] );
			}
			if ( $piece === $fold ) {
				return true;
			}
		}
		return false;
	}

	private static function comparable( string $text ): string {
		return VisibleText::fold( (string) preg_replace( '/<([a-z][a-z0-9]*)\b[^>]*>/i', '<$1>', $text ) );
	}

	private static function counterpart( string $source, string $translation, string $fold ): string {
		$tr  = self::pieces( $translation );
		$src = self::pieces( $source );
		if ( count( $tr ) === count( $src ) ) {
			foreach ( $tr as $i => $piece ) {
				if ( str_contains( self::comparable( $piece ), $fold ) ) {
					return self::readable( $src[ $i ] );
				}
			}
		}
		return self::readable( $source );
	}

	private static function readable( string $text ): string {
		return trim( (string) preg_replace( '/<!--.*?-->/s', '', $text ) );
	}

	private static function plain( string $text ): string {
		return strtr( $text, array( "\u{2018}" => "'", "\u{2019}" => "'", "\u{201C}" => '"', "\u{201D}" => '"', "\u{2013}" => '-', "\u{2014}" => '-', "\u{2026}" => '...' ) );
	}

	public function save(): void {
		check_ajax_referer( self::NONCE, 'nonce' );
		$lang   = $this->language( absint( $_POST['lang'] ?? 0 ) );
		$kind   = sanitize_key( wp_unslash( $_POST['kind'] ?? '' ) );
		$ids    = wp_parse_id_list( sanitize_text_field( wp_unslash( $_POST['ids'] ?? '' ) ) );
		$key    = self::key( wp_kses_post( wp_unslash( $_POST['key'] ?? '' ) ) );
		$store  = $this->plugin->get( 'text_store' );
		$first  = 'new' === $kind ? null : $store->source( (int) ( $ids[0] ?? 0 ) );
		$model  = $first ? (string) $first->text : $key;
		$markup = ( $first && Text::FORMAT_HTML === (int) $first->format ) || Text::FORMAT_HTML === Text::format_of( $model );
		$text   = $markup
			? self::typed( wp_kses( wp_unslash( $_POST['text'] ?? '' ), Kses::allowed( $model ) ) )
			: trim( sanitize_textarea_field( wp_unslash( $_POST['text'] ?? '' ) ) );
		if ( '' === $text && 'text' === $kind ) {
			foreach ( $ids as $id ) {
				$store->delete_translation( $id, $lang->id );
			}
			wp_send_json_success( array( 'text' => '', 'ids' => $ids, 'deleted' => true ) );
		}
		if ( '' === $text ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Nothing saved: the translation is empty.', 'tarkva-ai-translations' ) ) );
		}
		if ( 'new' === $kind ) {
			$ids = array( $this->stored( $key ) );
			$kind = 'text';
		}
		$saved = '';
		foreach ( $ids as $id ) {
			$source = $store->source( $id );
			if ( ! $source ) {
				continue;
			}
			$saved = self::clean( $text, $source );
			if ( 'part' === $kind ) {
				$current = $store->translation( $id, $lang->id );
				$whole   = $current ? self::replace( (string) $current->text, $key, $saved ) : null;
				if ( null === $whole ) {
					wp_send_json_error( array( 'message' => esc_html__( 'This text could not be found in the stored translation. Edit it under Translation → Translations.', 'tarkva-ai-translations' ) ) );
				}
				$store->save_translation( $id, $lang->id, $whole, Status::HUMAN, 'manual' );
			} else {
				$store->save_translation( $id, $lang->id, $saved, Status::HUMAN, 'manual' );
			}
			$this->plugin->get( 'queue' )->close_text( $id, $lang->id );
		}
		wp_send_json_success( array( 'text' => \TarkvaAit\Store\Kses::script( (string) $saved ), 'ids' => $ids ) );
	}

	public function translate(): void {
		check_ajax_referer( self::NONCE, 'nonce' );
		$lang = $this->language( absint( $_POST['lang'] ?? 0 ) );
		$kind = sanitize_key( wp_unslash( $_POST['kind'] ?? '' ) );
		$ids  = wp_parse_id_list( sanitize_text_field( wp_unslash( $_POST['ids'] ?? '' ) ) );
		$key  = self::key( wp_kses_post( wp_unslash( $_POST['key'] ?? '' ) ) );
		$id    = 'new' === $kind ? $this->stored( $key ) : (int) ( $ids[0] ?? 0 );
		$store = $this->plugin->get( 'text_store' );
		if ( ! $id ) {
			wp_send_json_error( array( 'message' => 'bad request' ), 400 );
		}
		$stats = $this->plugin->get( 'worker' )->translate_now( $id, $lang->id );
		$row   = $store->translation( $id, $lang->id );
		if ( ! $stats['translated'] || ! $row ) {
			wp_send_json_error( array( 'message' => $stats['deferred'] ? esc_html__( 'Daily or monthly word limit reached.', 'tarkva-ai-translations' ) : esc_html__( 'No engine is set up, or the engine returned no usable translation.', 'tarkva-ai-translations' ) ) );
		}
		wp_send_json_success( array( 'text' => \TarkvaAit\Store\Kses::script( (string) $row->text, (string) ( $store->source( $id )->text ?? '' ) ), 'ids' => array( $id ), 'reload' => 'part' === $kind ) );
	}

	private function stored( string $text ): int {
		$source = $this->plugin->registry()->source();
		if ( ! $source || '' === $text ) {
			return 0;
		}
		$format = Text::format_of( $text );
		$store  = $this->plugin->get( 'text_store' );
		$id     = $store->source_id( Text::normalize( $text, $format ), $format, $source->id );
		$store->add_object_strings( TextStore::OBJ_EXT, (int) crc32( 'visual-editor' ), \TarkvaAit\Html\PageCapture::KIND, array( $id ) );
		return $id;
	}

	private static function clean( string $text, object $source ): string {
		$markup = Text::FORMAT_HTML === (int) $source->format || Text::FORMAT_HTML === Text::format_of( (string) $source->text );
		if ( ! $markup ) {
			return sanitize_textarea_field( $text );
		}
		return self::typed( wp_kses( $text, Kses::allowed( (string) $source->text ) ) );
	}

	private static function typed( string $clean ): string {
		return trim( str_replace( '&amp;', '&', $clean ) );
	}

	public static function key( string $clean ): string {
		$clean = trim( (string) preg_replace( '/\s+/u', ' ', $clean ) );
		if ( Text::FORMAT_HTML === Text::format_of( $clean ) ) {
			return str_replace( '&amp;', '&', $clean );
		}
		$plain = strtr( $clean, array( '&lt;' => '<', '&gt;' => '>', '&amp;' => '&' ) );
		return Text::FORMAT_HTML === Text::format_of( $plain ) ? str_replace( '&amp;', '&', $clean ) : $plain;
	}

	public static function replace( string $stored, string $piece, string $text ): ?string {
		$pattern = (string) preg_replace( '/\\\\<(\/?)([a-z][a-z0-9]*)\\\\>/i', '<$1$2\b[^>]*>', preg_quote( self::plain( $piece ), '/' ) );
		$pattern = (string) preg_replace( '/\s+/', '\s+', $pattern );
		$pattern = strtr( $pattern, array( "'" => "['\u{2018}\u{2019}]", '"' => "[\"\u{201C}\u{201D}]", '\-' => "[-\u{2013}\u{2014}]" ) );
		if ( ! preg_match( '/(?:^|(?<=>))\s*(' . $pattern . ')\s*(?=<|$)/u', $stored, $found, PREG_OFFSET_CAPTURE ) ) {
			return null;
		}
		[ $match, $offset ] = $found[1];
		$tags               = array();
		if ( preg_match_all( '#<([a-z][a-z0-9]*)\b[^>]*>#i', $match, $all, PREG_SET_ORDER ) ) {
			foreach ( $all as $tag ) {
				$tags[] = array( strtolower( $tag[1] ), $tag[0], 0 );
			}
		}
		$new = $tags ? PageText::restore( $text, $tags ) : $text;
		return null === $new ? null : substr_replace( $stored, $new, $offset, strlen( $match ) );
	}
}
