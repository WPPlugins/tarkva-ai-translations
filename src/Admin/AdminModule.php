<?php

namespace TarkvaAit\Admin;

use TarkvaAit\Core\Module;
use TarkvaAit\Plugin;

defined( 'ABSPATH' ) || exit;

final class AdminModule implements Module {

	public const SLUG = 'tarkva-ait';
	public const CAP  = 'manage_options';

	private const NOTICE = 'tarkva_ait_notice_';

	private Plugin $plugin;

	/** @var array<string, object> */
	private array $pages = array();

	public function register( Plugin $plugin ): void {
		$this->plugin = $plugin;
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
		add_action( 'admin_notices', array( $this, 'conflict_notice' ) );
		add_action( 'admin_notices', array( $this, 'recording_notice' ) );
		add_action( 'admin_notices', array( $this, 'permalink_notice' ) );
		add_action( 'admin_notices', array( $this, 'capture_notice' ) );
		add_action( 'admin_notices', array( $this, 'tables_notice' ) );
		( new TrialOffer() )->register();
		add_action( 'wp_ajax_tarkva_ait_save_translation', array( new Ajax( $plugin ), 'save_translation' ) );
		add_action( 'wp_ajax_tarkva_ait_translate_now', array( new Ajax( $plugin ), 'translate_now' ) );
		add_action(
			'plugins_loaded',
			function (): void {
				foreach ( $this->page_objects() as $page ) {
					$page->register_actions();
				}
			},
			20
		);
	}

	/** @return array<string, object> */
	private function page_objects(): array {
		if ( ! $this->pages ) {
			$this->pages = array(
				'tarkva-ait'       => new Pages\LanguagesPage( $this->plugin ),
				'tarkva-ait-translations' => new Pages\TranslationsPage( $this->plugin ),
				'tarkva-ait-engines'      => new Pages\EnginesPage( $this->plugin ),
				'tarkva-ait-switcher'     => new Pages\SwitcherPage( $this->plugin ),
				'tarkva-ait-import'       => new Pages\ImportPage( $this->plugin ),
				'tarkva-ait-settings'     => new Pages\SettingsPage( $this->plugin ),
				Pages\LicensePage::SLUG   => new Pages\LicensePage( $this->plugin ),
			);
			$this->pages = (array) apply_filters( 'tarkva_ait_admin_pages', $this->pages );
		}
		return $this->pages;
	}

	public function menu(): void {
		$pages = $this->page_objects();
		add_menu_page( __( 'Translation', 'tarkva-ai-translations' ), __( 'Translation', 'tarkva-ai-translations' ), self::CAP, self::SLUG, array( $pages['tarkva-ait'], 'render' ), 'dashicons-translation', 81 );
		foreach ( $pages as $slug => $page ) {
			add_submenu_page( self::SLUG, $page->title(), esc_html( $page->title() ), self::CAP, $slug, array( $page, 'render' ) );
		}
	}

	public function assets( string $hook ): void {
		if ( ! str_contains( $hook, 'tarkva-ait' ) ) {
			return;
		}
		wp_enqueue_style( 'tarkva-ait-admin', plugins_url( 'assets/admin.css', TARKVA_AIT_FILE ), array(), TARKVA_AIT_VERSION . '.' . (int) filemtime( TARKVA_AIT_DIR . 'assets/admin.css' ) );
		wp_enqueue_script( 'tarkva-ait-admin', plugins_url( 'assets/admin.js', TARKVA_AIT_FILE ), array(), TARKVA_AIT_VERSION . '.' . (int) filemtime( TARKVA_AIT_DIR . 'assets/admin.js' ), true );
		wp_localize_script(
			'tarkva-ait-admin',
			'tarkvaAitAdmin',
			array(
				'ajax'     => admin_url( 'admin-ajax.php' ),
				'nonce'    => wp_create_nonce( 'tarkva_ait_admin' ),
				'i18n'     => array(
					'saved'        => __( 'Saved', 'tarkva-ai-translations' ),
					'error'        => __( 'Could not save', 'tarkva-ai-translations' ),
					'running'      => __( 'Processing…', 'tarkva-ai-translations' ),
					'retranslate'  => __( 'Re-translate', 'tarkva-ai-translations' ),
					'translate'    => __( 'Translate now', 'tarkva-ai-translations' ),
					'removed'      => __( 'Removed', 'tarkva-ai-translations' ),
					'untranslated' => __( 'Untranslated', 'tarkva-ai-translations' ),
					'noChanges'    => __( 'No changes to save', 'tarkva-ai-translations' ),
					/* translators: %d: number of translations saved */
					'savedCount'   => __( 'Saved: %d', 'tarkva-ai-translations' ),
					/* translators: 1: current language number, 2: number of languages */
					'allRunning'   => __( 'Translating %1$d of %2$d…', 'tarkva-ai-translations' ),
					/* translators: 1: languages translated, 2: languages tried */
					'allDone'      => __( 'Translated %1$d of %2$d.', 'tarkva-ai-translations' ),
					/* translators: %d: number of languages left as they are */
					'allSkipped'   => __( '%d edited, locked or imported kept.', 'tarkva-ai-translations' ),
					'allKept'      => __( 'Nothing to translate: every language is edited, locked or imported.', 'tarkva-ai-translations' ),
					/* translators: %d: number of machine translations */
					'confirmAll'   => __( 'Replace %d machine translations with new ones?', 'tarkva-ai-translations' ),
				),
				'statuses' => array(
					\TarkvaAit\Store\Status::MACHINE  => \TarkvaAit\Store\Status::label( \TarkvaAit\Store\Status::MACHINE ),
					\TarkvaAit\Store\Status::HUMAN    => \TarkvaAit\Store\Status::label( \TarkvaAit\Store\Status::HUMAN ),
					\TarkvaAit\Store\Status::LOCKED   => \TarkvaAit\Store\Status::label( \TarkvaAit\Store\Status::LOCKED ),
					\TarkvaAit\Store\Status::IMPORTED => \TarkvaAit\Store\Status::label( \TarkvaAit\Store\Status::IMPORTED ),
					\TarkvaAit\Store\Status::REVIEW   => \TarkvaAit\Store\Status::label( \TarkvaAit\Store\Status::REVIEW ),
				),
			)
		);
	}

	public function permalink_notice(): void {
		if ( current_user_can( self::CAP ) && $this->plugin->registry()->is_configured() && '' === (string) get_option( 'permalink_structure' ) ) {
			printf( '<div class="notice notice-error"><p>%s</p></div>', esc_html__( 'Translated pages need readable addresses: choose any option except "Plain" under Settings → Permalinks.', 'tarkva-ai-translations' ) );
		}
	}

	public function capture_notice(): void {
		$screen = get_current_screen();
		if ( current_user_can( self::CAP ) && $screen && str_contains( (string) $screen->id, 'tarkva-ait' ) && \TarkvaAit\Html\PageCapture::stalled() ) {
			printf( '<div class="notice notice-warning"><p>%s</p></div>', esc_html__( 'Pages are not being checked for new text: for over an hour this site could not reach itself. Text printed by themes and plugins stays untranslated until it can. Ask your host or firewall provider to allow requests from the server to its own address.', 'tarkva-ai-translations' ) );
		}
	}

	public function tables_notice(): void {
		$failed = get_option( \TarkvaAit\Store\Schema::FAILED );
		$screen = get_current_screen();
		if ( ! is_array( $failed ) || empty( $failed['tables'] ) || ! current_user_can( self::CAP ) || ! $screen || ( 'plugins' !== $screen->id && ! str_contains( (string) $screen->id, 'tarkva-ait' ) ) ) {
			return;
		}
		printf(
			'<div class="notice notice-error"><p>%s</p></div>',
			esc_html(
				sprintf(
					/* translators: %s: list of database table names */
					__( 'Tarkva - AI Translations could not create its database tables (%s), so it is not working yet. Ask your host to check that the database user may create tables, then open this page again in an hour.', 'tarkva-ai-translations' ),
					implode( ', ', array_map( 'strval', (array) $failed['tables'] ) )
				)
			)
		);
	}

	public function recording_notice(): void {
		$screen = get_current_screen();
		if ( ! current_user_can( self::CAP ) || ! $screen || ! str_contains( (string) $screen->id, 'tarkva-ait' ) ) {
			return;
		}
		$paused = \TarkvaAit\Store\RecordingGuard::paused();
		if ( ! $paused ) {
			return;
		}
		printf(
			'<div class="notice notice-warning"><p>%s</p></div>',
			esc_html(
				sprintf(
					/* translators: %s: list of sources, e.g. "form:cf7, gettext:my-plugin" */
					__( 'New texts are no longer collected today from: %s. They produced unusually many new texts, which usually means changing content such as codes or numbers. Nothing from them is sent for translation until tomorrow.', 'tarkva-ai-translations' ),
					implode( ', ', $paused )
				)
			)
		);
	}

	public function conflict_notice(): void {
		if ( ! current_user_can( self::CAP ) || ! $this->plugin->registry()->is_configured() ) {
			return;
		}
		$others = array(
			'translatepress-multilingual/index.php'         => 'TranslatePress',
			'sitepress-multilingual-cms/sitepress.php'      => 'WPML',
			'polylang/polylang.php'                         => 'Polylang',
			'polylang-pro/polylang.php'                     => 'Polylang Pro',
			'weglot/weglot.php'                             => 'Weglot',
			'gtranslate/gtranslate.php'                     => 'GTranslate',
			'multilingualpress/multilingualpress.php'       => 'MultilingualPress',
			'linguise/linguise.php'                         => 'Linguise',
			'conveythis-translate/index.php'                => 'ConveyThis',
		);
		$active = array_intersect_key( $others, array_flip( (array) get_option( 'active_plugins', array() ) ) );
		if ( ! $active ) {
			return;
		}
		$importable = array();
		foreach ( $this->plugin->get( 'import' )->sources() as $source ) {
			if ( array_filter( $active, static fn( $name ) => str_starts_with( $name, $source->label() ) ) && $source->detect() ) {
				$importable[] = $source->label();
			}
		}
		printf(
			'<div class="notice notice-warning"><p><strong>%1$s</strong> %2$s</p></div>',
			esc_html__( 'Another translation plugin is active:', 'tarkva-ai-translations' ),
			esc_html(
				$importable
					? sprintf(
						/* translators: %s: plugin names */
						__( '%s. Two translation plugins conflict. Import its translations under Translation → Import & export, then deactivate it.', 'tarkva-ai-translations' ),
						implode( ', ', $active )
					)
					: sprintf(
						/* translators: %s: plugin names */
						__( '%s. Two translation plugins conflict; deactivate one.', 'tarkva-ai-translations' ),
						implode( ', ', $active )
					)
			)
		);
	}

	/** @param array<string, string> $tabs */
	public static function tabs( string $page, array $tabs ): string {
		$current = sanitize_key( wp_unslash( $_GET['tab'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- navigation only
		$current = isset( $tabs[ $current ] ) ? $current : (string) array_key_first( $tabs );
		echo '<nav class="nav-tab-wrapper tarkva-ait-tabs">';
		foreach ( $tabs as $key => $label ) {
			printf( '<a href="%s" class="nav-tab%s">%s</a>', esc_url( add_query_arg( array( 'page' => $page, 'tab' => $key ), admin_url( 'admin.php' ) ) ), $key === $current ? ' nav-tab-active' : '', esc_html( $label ) );
		}
		echo '</nav>';
		return $current;
	}

	public static function back( string $page, string $notice, string $type = 'success', array $extra = array() ): never {
		set_transient( self::NOTICE . get_current_user_id(), array( sanitize_text_field( $notice ), sanitize_key( $type ) ), MINUTE_IN_SECONDS );
		wp_safe_redirect( add_query_arg( array_merge( array( 'page' => $page ), $extra ), admin_url( 'admin.php' ) ) );
		exit;
	}

	public static function notice(): void {
		$saved = get_transient( self::NOTICE . get_current_user_id() );
		if ( ! is_array( $saved ) || '' === (string) ( $saved[0] ?? '' ) ) {
			return;
		}
		delete_transient( self::NOTICE . get_current_user_id() );
		$type = in_array( (string) ( $saved[1] ?? '' ), array( 'success', 'error', 'warning', 'info' ), true ) ? (string) $saved[1] : 'info';
		printf( '<div class="notice notice-%s is-dismissible inline"><p>%s</p></div>', esc_attr( $type ), esc_html( (string) $saved[0] ) );
	}

	public static function allowed(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'tarkva-ai-translations' ), 403 );
		}
	}

	public static function check( string $action ): void {
		self::allowed();
		check_admin_referer( $action );
	}
}
