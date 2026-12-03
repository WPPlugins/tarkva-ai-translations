<?php

namespace TarkvaAit\Admin\Pages;

use TarkvaAit\Admin\AdminModule;
use TarkvaAit\Admin\Ui;
use TarkvaAit\Export\Exporter;
use TarkvaAit\Export\Formats;
use TarkvaAit\Export\Unit;
use TarkvaAit\Import\File\FileSource;
use TarkvaAit\Import\ImportOptions;
use TarkvaAit\Import\ImportReport;
use TarkvaAit\Plugin;
use TarkvaAit\Store\Status;

defined( 'ABSPATH' ) || exit;

final class ImportPage {

	private const LAST = 'tarkva_ait_import_last_report';

	private const STATE = 'tarkva_ait_import_state';

	public const HOOK = 'tarkva_ait_import_background';

	private const PER_PAGE = 25;

	private const SILENT = 900;

	private const FILE_TYPES = array( 'zip', 'csv', 'tsv', 'txt', 'json', 'xlf', 'xliff', 'xml' );

	public const EXPORT_HOOK = 'tarkva_ait_export_background';

	public const PACKAGE_HOOK = 'tarkva_ait_package_background';

	private const EXPORT = 'tarkva_ait_export_state';

	public function __construct( private readonly Plugin $plugin ) {}

	public function title(): string {
		return __( 'Import & export', 'tarkva-ai-translations' );
	}

	public function register_actions(): void {
		add_action( 'admin_post_tarkva_ait_import', array( $this, 'run' ) );
		add_action( 'admin_post_tarkva_ait_export_file', array( $this, 'export_file' ) );
		add_action( 'admin_post_tarkva_ait_export_all', array( $this, 'export_all' ) );
		add_action( 'wp_ajax_tarkva_ait_import_status', array( $this, 'status_json' ) );
		add_action( 'admin_post_tarkva_ait_export_download', array( $this, 'export_download' ) );
		add_action( 'admin_post_tarkva_ait_import_file', array( $this, 'import_file' ) );
		add_action( 'admin_post_tarkva_ait_clear_report', array( $this, 'clear_report' ) );
	}

	public function render(): void {
		/** @var \TarkvaAit\Import\ImportManager $manager */
		$manager = $this->plugin->get( 'import' );
		Ui::page_open( __( 'Import & export', 'tarkva-ai-translations' ) );
		AdminModule::notice();
		$this->status();

		foreach ( $manager->sources() as $id => $source ) {
			if ( ! $source->detect() ) {
				continue;
			}
			echo '<div class="tarkva-ait-card"><h2>' . esc_html( $source->label() ) . ' <span class="tarkva-ait-badge tarkva-ait-badge--1">' . esc_html__( 'Data found', 'tarkva-ai-translations' ) . '</span></h2>';
			$info = $source->describe();
			if ( ! empty( $info['languages'] ) && is_array( $info['languages'] ) ) {
				echo '<p>' . esc_html__( 'Languages:', 'tarkva-ai-translations' ) . ' <code>' . esc_html( implode( ', ', array_map( static fn( $k, $v ) => is_array( $v ) ? (string) $k : (string) $v, array_keys( $info['languages'] ), $info['languages'] ) ) ) . '</code></p>';
			}
			if ( ! empty( $info['hidden_copies'] ) ) {
				/* translators: %s: number of posts and terms */
				echo '<p>' . esc_html( sprintf( _n( '%s of its per-language copies is hidden on the site (its texts are now translations of the original).', '%s of its per-language copies are hidden on the site (their texts are now translations of the originals).', (int) $info['hidden_copies'], 'tarkva-ai-translations' ), number_format_i18n( (int) $info['hidden_copies'] ) ) ) . '</p>';
			}
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="tarkva-ait-inline-form">';
			wp_nonce_field( 'tarkva_ait_import' );
			echo '<input type="hidden" name="action" value="tarkva_ait_import"><input type="hidden" name="source" value="' . esc_attr( (string) $id ) . '">';
			echo '<button class="button button-primary" name="mode" value="dry">' . esc_html__( 'Preview', 'tarkva-ai-translations' ) . '</button> ';
			echo '<button class="button" name="mode" value="real" data-tarkva-ait-confirm="' . esc_attr( __( 'Import now?', 'tarkva-ai-translations' ) ) . '">' . esc_html__( 'Import', 'tarkva-ai-translations' ) . '</button> ';
			echo '<label><input type="checkbox" name="force" value="1"> ' . esc_html__( 'Overwrite my edits', 'tarkva-ai-translations' ) . '</label>';
			echo '</form><p class="description">' . esc_html__( 'Preview changes nothing. Importing again is safe: your edits are kept. Its own data is only read, never changed.', 'tarkva-ai-translations' ) . '</p></div>';
		}
		foreach ( \TarkvaAit\Import\OtherPlugins::found() as $o ) {
			echo '<div class="tarkva-ait-card"><h2>' . esc_html( $o['name'] ) . '</h2><p>' . esc_html( $o['note'] ) . '</p></div>';
		}

		$this->render_files();

		$last = get_option( self::LAST );
		if ( is_array( $last ) && 'running' !== self::state() ) {
			$this->report( ImportReport::from_array( $last, 5 ) );
		}
		echo '</div>';
	}

	private function render_files(): void {
		$targets = $this->plugin->registry()->targets();
		echo '<div class="tarkva-ait-card"><h2>' . esc_html__( 'Translation files', 'tarkva-ai-translations' ) . '</h2>';
		if ( ! $targets || ! $this->plugin->registry()->source() ) {
			echo '<p class="description">' . esc_html__( 'Add a language to translate into first, or import an export from another site.', 'tarkva-ai-translations' ) . '</p>';
			$this->render_import( '' );
			return;
		}
		$this->render_export();

		$lang_options = '';
		foreach ( $targets as $t ) {
			$lang_options .= '<option value="' . esc_attr( $t->locale ) . '">' . esc_html( $t->name ) . '</option>';
		}

		echo '<details class="tarkva-ait-list-open"><summary>' . esc_html__( 'One language for a translator (CSV, JSON or XLIFF)', 'tarkva-ai-translations' ) . '</summary>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="tarkva-ait-inline-form">';
		wp_nonce_field( 'tarkva_ait_export_file' );
		echo '<input type="hidden" name="action" value="tarkva_ait_export_file">';
		echo '<label>' . esc_html__( 'Language', 'tarkva-ai-translations' ) . ' <select name="lang">' . wp_kses( $lang_options, self::option_html() ) . '</select></label> ';
		echo '<label>' . esc_html__( 'Format', 'tarkva-ai-translations' ) . ' <select name="format">';
		foreach ( Formats::all() as $id => $f ) {
			echo '<option value="' . esc_attr( $id ) . '">' . esc_html( $f->label() ) . '</option>';
		}
		echo '</select></label> <label>' . esc_html__( 'Status', 'tarkva-ai-translations' ) . ' <select name="status">';
		foreach ( Exporter::STATUSES as $st ) {
			echo '<option value="' . esc_attr( $st ) . '">' . esc_html( $this->status_label( $st ) ) . '</option>';
		}
		echo '</select></label> <label>' . esc_html__( 'Content', 'tarkva-ai-translations' ) . ' <select name="kind">';
		foreach ( Exporter::KINDS as $k ) {
			echo '<option value="' . esc_attr( $k ) . '">' . esc_html( $this->kind_label( $k ) ) . '</option>';
		}
		echo '</select></label> <button class="button">' . esc_html__( 'Download', 'tarkva-ai-translations' ) . '</button></form></details>';
		$this->render_import( $lang_options );
	}

	private function render_export(): void {
		$state = (array) get_option( self::EXPORT, array() );
		echo '<h3>' . esc_html__( 'Export', 'tarkva-ai-translations' ) . '</h3>';
		echo '<p>' . esc_html__( 'One file with everything: all languages and translations, translated addresses, exclusions, glossary and settings. API keys are never included.', 'tarkva-ai-translations' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="tarkva-ait-inline-form">';
		wp_nonce_field( 'tarkva_ait_export_all' );
		echo '<input type="hidden" name="action" value="tarkva_ait_export_all"><button class="button button-primary">' . esc_html__( 'Export everything', 'tarkva-ai-translations' ) . '</button></form>';
		if ( ! empty( $state['error'] ) ) {
			echo '<p class="notice notice-error">' . esc_html( (string) $state['error'] ) . '</p>';
		} elseif ( ! empty( $state['file'] ) ) {
			echo '<p><a class="button" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=tarkva_ait_export_download' ), 'tarkva_ait_export_download' ) ) . '">' . esc_html__( 'Download the export', 'tarkva-ai-translations' ) . '</a></p>';
		} elseif ( $state ) {
			echo '<p class="description" data-tarkva-ait-progress="1">' . esc_html__( 'Being prepared in the background. This page updates by itself.', 'tarkva-ai-translations' ) . '</p>';
		}
	}

	private function render_import( string $lang_options ): void {
		echo '<h3>' . esc_html__( 'Import', 'tarkva-ai-translations' ) . '</h3>';
		echo '<form method="post" enctype="multipart/form-data" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="tarkva-ait-inline-form">';
		wp_nonce_field( 'tarkva_ait_import_file' );
		echo '<input type="hidden" name="action" value="tarkva_ait_import_file">';
		echo '<input type="file" name="tarkva_ait_file" required aria-label="' . esc_attr__( 'Translation file', 'tarkva-ai-translations' ) . '" accept=".' . esc_attr( implode( ',.', self::FILE_TYPES ) ) . '"> ';
		echo '<label>' . esc_html__( 'Language', 'tarkva-ai-translations' ) . ' <select name="lang"><option value="">' . esc_html__( 'From the file', 'tarkva-ai-translations' ) . '</option>' . wp_kses( $lang_options, self::option_html() ) . '</select></label> ';
		echo '<button class="button button-primary" name="mode" value="dry">' . esc_html__( 'Preview', 'tarkva-ai-translations' ) . '</button> ';
		echo '<button class="button" name="mode" value="real" data-tarkva-ait-confirm="' . esc_attr( __( 'Import this file now?', 'tarkva-ai-translations' ) ) . '">' . esc_html__( 'Import', 'tarkva-ai-translations' ) . '</button> ';
		echo '<label><input type="checkbox" name="force" value="1"> ' . esc_html__( 'Overwrite locked translations', 'tarkva-ai-translations' ) . '</label>';
		/* translators: %s: maximum upload size, e.g. "64 MB" */
		echo '</form><p class="description">' . esc_html__( 'A previous export, or a CSV, JSON or XLIFF file.', 'tarkva-ai-translations' ) . '</p></div>';
	}

	/** @return array<string, array<string, bool>> */
	private static function option_html(): array {
		return array( 'option' => array( 'value' => true, 'selected' => true ) );
	}

	private function status_label( string $status ): string {
		return match ( $status ) {
			'all'              => __( 'All', 'tarkva-ai-translations' ),
			Unit::UNTRANSLATED => __( 'Untranslated', 'tarkva-ai-translations' ),
			default            => Status::label( Unit::STATUSES[ $status ] ?? 0 ),
		};
	}

	private function kind_label( string $kind ): string {
		return match ( $kind ) {
			'posts'   => __( 'Posts, pages and products', 'tarkva-ai-translations' ),
			'terms'   => __( 'Categories and tags', 'tarkva-ai-translations' ),
			'options' => __( 'Site options', 'tarkva-ai-translations' ),
			'gettext' => __( 'Interface texts', 'tarkva-ai-translations' ),
			'builder' => __( 'Page builder', 'tarkva-ai-translations' ),
			'html'    => __( 'HTML regions', 'tarkva-ai-translations' ),
			'pages'   => __( 'Text found on pages', 'tarkva-ai-translations' ),
			'feeds'   => __( 'Product feed texts', 'tarkva-ai-translations' ),
			'other'   => __( 'Other (modules)', 'tarkva-ai-translations' ),
			default   => __( 'All content', 'tarkva-ai-translations' ),
		};
	}

	public function export_file(): void {
		check_admin_referer( 'tarkva_ait_export_file' );
		AdminModule::allowed();
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked above
		$lang   = $this->plugin->registry()->by_locale( sanitize_text_field( wp_unslash( $_POST['lang'] ?? '' ) ) );
		$format = Formats::get( sanitize_key( wp_unslash( $_POST['format'] ?? 'csv' ) ) );
		$status = sanitize_key( wp_unslash( $_POST['status'] ?? 'all' ) );
		$kind   = sanitize_key( wp_unslash( $_POST['kind'] ?? 'all' ) );
		// phpcs:enable
		if ( ! $lang || $lang->is_source() || ! $format || ! in_array( $status, Exporter::STATUSES, true ) || ! in_array( $kind, Exporter::KINDS, true ) ) {
			AdminModule::back( 'tarkva-ait-import', __( 'Choose a language, format, status and content.', 'tarkva-ai-translations' ), 'error' );
		}
		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( 0 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- big exports stream for a while
		}
		$name = sanitize_file_name( sprintf( 'translations-%s-%s-%s-%s.%s', $lang->locale, $status, $kind, gmdate( 'Ymd-His' ), $format->extension() ) );
		nocache_headers();
		header( 'Content-Type: ' . $format->mime() . '; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $name . '"' );
		header( 'X-Content-Type-Options: nosniff' );
		$stream = fopen( 'php://output', 'wb' );
		if ( ! $stream ) {
			exit;
		}
		( new Exporter( $this->plugin ) )->export(
			$format,
			$lang,
			$status,
			$kind,
			static function ( string $chunk ) use ( $stream ): void {
				fwrite( $stream, $chunk ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- the download stream (php://output), not a file
				flush();
			}
		);
		fclose( $stream ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- the download stream (php://output), not a file
		exit;
	}

	public function import_file(): void {
		check_admin_referer( 'tarkva_ait_import_file' );
		AdminModule::allowed();
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked above
		$dry   = 'real' !== sanitize_key( wp_unslash( $_POST['mode'] ?? 'dry' ) );
		$force = ! empty( $_POST['force'] );
		$lang  = sanitize_text_field( wp_unslash( $_POST['lang'] ?? '' ) );
		// phpcs:enable
		$error = isset( $_FILES['tarkva_ait_file']['error'] ) ? absint( $_FILES['tarkva_ait_file']['error'] ) : UPLOAD_ERR_NO_FILE;
		if ( UPLOAD_ERR_OK !== $error ) {
			AdminModule::back( 'tarkva-ait-import', in_array( $error, array( UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE ), true ) ? __( 'The file is larger than the upload limit. Use wp tarkva-ait import file <path> instead.', 'tarkva-ai-translations' ) : __( 'No file was uploaded.', 'tarkva-ai-translations' ), 'error' );
		}
		$tmp  = isset( $_FILES['tarkva_ait_file']['tmp_name'] ) ? sanitize_text_field( $_FILES['tarkva_ait_file']['tmp_name'] ) : '';
		$name = isset( $_FILES['tarkva_ait_file']['name'] ) ? sanitize_file_name( wp_unslash( $_FILES['tarkva_ait_file']['name'] ) ) : '';
		$size = isset( $_FILES['tarkva_ait_file']['size'] ) ? absint( $_FILES['tarkva_ait_file']['size'] ) : 0;
		$ext  = strtolower( pathinfo( $name, PATHINFO_EXTENSION ) );
		if ( '' === $tmp || ! is_uploaded_file( $tmp ) ) {
			AdminModule::back( 'tarkva-ait-import', __( 'The upload could not be verified.', 'tarkva-ai-translations' ), 'error' );
		}
		if ( $size > wp_max_upload_size() ) {
			AdminModule::back( 'tarkva-ait-import', __( 'The file is larger than the upload limit.', 'tarkva-ai-translations' ), 'error' );
		}
		if ( ! in_array( $ext, self::FILE_TYPES, true ) ) {
			AdminModule::back( 'tarkva-ait-import', __( 'Upload a CSV, JSON or XLIFF file.', 'tarkva-ai-translations' ), 'error' );
		}
		$folder = \TarkvaAit\Export\Package::folder();
		$into   = static fn( array $dirs ): array => array_merge( $dirs, array( 'path' => $folder, 'url' => '', 'subdir' => '' ) );
		add_filter( 'upload_dir', $into );
		$moved = wp_handle_upload(
			$_FILES['tarkva_ait_file'],
			array(
				'test_form'                => false,
				'test_type'                => 'zip' === $ext,
				'mimes'                    => array( 'zip' => 'application/zip' ),
				'unique_filename_callback' => static fn(): string => wp_generate_password( 32, false ) . '.' . $ext,
			)
		);
		remove_filter( 'upload_dir', $into );
		$path = empty( $moved['error'] ) ? (string) ( $moved['file'] ?? '' ) : '';
		if ( '' === $path || ! \TarkvaAit\Export\Package::owns( $path ) ) {
			AdminModule::back( 'tarkva-ait-import', __( 'The upload could not be saved.', 'tarkva-ai-translations' ), 'error' );
		}
		if ( 'zip' === $ext ) {
			update_option( self::STATE, array( 'seen' => time(), 'dry' => $dry, 'step' => '' ), false );
			wp_schedule_single_event( time(), self::PACKAGE_HOOK, array( $path, $dry, $force ) );
			spawn_cron();
			AdminModule::back( 'tarkva-ait-import', __( 'Started. It runs in the background, so you can leave this page.', 'tarkva-ai-translations' ), 'success' );
		}
		add_action(
			'shutdown',
			static function () use ( $path ): void {
				wp_delete_file( $path );
			}
		);
		$first = (string) strtok( (string) file_get_contents( $path, false, null, 0, 8192 ), "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- the uploaded file in the plugin's uploads folder
		if ( 'csv' === $ext && \TarkvaAit\Export\UrlTransfer::is_url_file( $first ) ) {
			$target = $this->plugin->registry()->by_locale( $lang );
			if ( ! $target || $target->is_source() ) {
				AdminModule::back( 'tarkva-ait-import', __( 'Choose the language of the URLs file.', 'tarkva-ai-translations' ), 'error' );
			}
			$stats = ( new \TarkvaAit\Export\UrlTransfer( $this->plugin ) )->import( $target, (string) file_get_contents( $path ), $dry ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- the uploaded file in the plugin's uploads folder
			AdminModule::back(
				'tarkva-ait-import',
				sprintf(
					/* translators: 1: URLs saved or to save, 2: not found on this site, 3: already used by something else */
					$dry ? __( 'Preview: %1$d URLs would be saved, %2$d not found on this site, %3$d already in use.', 'tarkva-ai-translations' ) : __( '%1$d URLs saved, %2$d not found on this site, %3$d already in use.', 'tarkva-ai-translations' ),
					$stats['saved'],
					$stats['not_found'],
					$stats['taken']
				),
				$stats['not_found'] || $stats['taken'] ? 'warning' : 'success'
			);
		}
		$source = new FileSource( $this->plugin, $path, $name, $lang );
		if ( ! $source->detect() ) {
			AdminModule::back( 'tarkva-ait-import', __( 'The file format was not recognized.', 'tarkva-ai-translations' ), 'error' );
		}
		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( 0 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- long imports; WP-CLI is recommended for big files
		}
		try {
			$report = FileSource::import( $this->plugin, $source, ImportOptions::from_array( array( 'dry_run' => $dry, 'force' => $force ) ) );
			update_option( self::LAST, $report->to_array(), false );
			AdminModule::back( 'tarkva-ait-import', $dry ? __( 'Preview ready. Nothing was changed.', 'tarkva-ai-translations' ) : __( 'Import finished.', 'tarkva-ai-translations' ), $report->has_errors() ? 'warning' : 'success' );
		} catch ( \Throwable $e ) {
			AdminModule::back( 'tarkva-ait-import', $e->getMessage(), 'error' );
		}
	}

	private function report( ImportReport $r ): void {
		$a = $r->to_array();
		echo '<h2 id="tarkva-ait-report">' . ( $a['dry_run'] ? esc_html__( 'Preview', 'tarkva-ai-translations' ) : esc_html__( 'Import report', 'tarkva-ai-translations' ) ) . ' <span class="description">' . esc_html( ( \TarkvaAit\Export\Package::SOURCE === $a['source'] ? __( 'Export file', 'tarkva-ai-translations' ) : (string) $a['source'] ) . ' · ' . Ui::utc_date( (string) ( $a['finished_at'] ?? '' ) ) ) . '</span></h2>';
		if ( FileSource::ID === $a['source'] ) {
			$this->file_report( $r );
			return;
		}
		if ( \TarkvaAit\Export\Package::SOURCE === $a['source'] ) {
			$this->package_report( $a );
			$this->language_details( $a );
			return;
		}
		$labels = array(
			ImportReport::MAPPED         => __( 'Linked to content', 'tarkva-ai-translations' ),
			ImportReport::GETTEXT        => __( 'Interface texts', 'tarkva-ai-translations' ),
			ImportReport::TM_ONLY        => __( 'Not linked to content', 'tarkva-ai-translations' ),
			ImportReport::UNASSIGNED     => __( 'Unassigned (for HTML regions)', 'tarkva-ai-translations' ),
			ImportReport::SLUGS          => __( 'Translated slugs', 'tarkva-ai-translations' ),
			ImportReport::SLUG_CONFLICTS => __( 'Slug conflicts', 'tarkva-ai-translations' ),
			ImportReport::REJECTED       => __( 'Rejected (junk, wrong language)', 'tarkva-ai-translations' ),
			ImportReport::WRITTEN        => __( 'Saved', 'tarkva-ai-translations' ),
		);
		echo '<table class="widefat striped" style="max-width:640px"><tbody>';
		foreach ( $labels as $k => $label ) {
			echo '<tr><td>' . esc_html( $label ) . '</td><td><strong>' . esc_html( number_format_i18n( (int) ( $a['totals'][ $k ] ?? 0 ) ) ) . '</strong></td></tr>';
		}
		echo '</tbody></table>';

		$this->exclusions( $a );
		$this->feeds( $a );
		$this->language_details( $a );
	}

	/** @param array<string, mixed> $a */
	private function language_details( array $a ): void {
		$groups = array(
			'counts'   => '',
			'rejected' => __( 'Rejected', 'tarkva-ai-translations' ),
			'skipped'  => __( 'Skipped', 'tarkva-ai-translations' ),
		);
		foreach ( (array) $a['languages'] as $locale => $data ) {
			$lang = $this->plugin->registry()->by_locale( (string) $locale );
			echo '<h3>' . esc_html( $lang ? $lang->name : (string) $locale ) . '</h3><table class="widefat striped" style="max-width:900px"><tbody>';
			foreach ( $groups as $group => $prefix ) {
				foreach ( (array) ( $data[ $group ] ?? array() ) as $bucket => $n ) {
					$key   = 'counts' === $group ? (string) $bucket : $group . ':' . $bucket;
					$ex    = array_map( array( self::class, 'example_text' ), array_slice( (array) ( $data['examples'][ $key ] ?? array() ), 0, 3 ) );
					$label = self::bucket_label( (string) $bucket );
					echo '<tr><td>' . esc_html( '' === $prefix ? $label : $prefix . ': ' . $label ) . '</td><td>' . esc_html( number_format_i18n( (int) $n ) ) . '</td><td class="description">' . esc_html( implode( ' · ', array_filter( $ex ) ) ) . '</td></tr>';
				}
			}
			echo '</tbody></table>';
		}
		foreach ( array( 'errors' => 'error', 'warnings' => 'warning' ) as $k => $type ) {
			foreach ( (array) $a[ $k ] as $msg ) {
				echo '<div class="notice notice-' . esc_attr( $type ) . ' inline"><p>' . esc_html( (string) $msg ) . '</p></div>';
			}
		}
	}

	private static function bucket_label( string $bucket ): string {
		$labels = array(
			ImportReport::MAPPED           => __( 'Linked to content', 'tarkva-ai-translations' ),
			ImportReport::GETTEXT          => __( 'Interface texts', 'tarkva-ai-translations' ),
			ImportReport::TM_ONLY          => __( 'Not linked to content', 'tarkva-ai-translations' ),
			ImportReport::UNASSIGNED       => __( 'Unassigned (for HTML regions)', 'tarkva-ai-translations' ),
			ImportReport::SLUGS            => __( 'Translated slugs', 'tarkva-ai-translations' ),
			'urls_saved'                   => __( 'Translated addresses', 'tarkva-ai-translations' ),
			'urls_not_found'               => __( 'Addresses of pages not on this site', 'tarkva-ai-translations' ),
			'urls_taken'                   => __( 'Addresses already used by something else', 'tarkva-ai-translations' ),
			ImportReport::SLUG_CONFLICTS   => __( 'Slug conflicts', 'tarkva-ai-translations' ),
			ImportReport::FIELDS_ASSEMBLED => __( 'Fields assembled', 'tarkva-ai-translations' ),
			ImportReport::FIELDS_PARTIAL   => __( 'Fields partly translated', 'tarkva-ai-translations' ),
			ImportReport::UNCHANGED        => __( 'Unchanged', 'tarkva-ai-translations' ),
			ImportReport::WRITTEN          => __( 'Saved', 'tarkva-ai-translations' ),
			ImportReport::KEPT_LOCAL_EDIT  => __( 'Locked, kept', 'tarkva-ai-translations' ),
			FileSource::MATCHED_BY_TEXT    => __( 'Matched by source text', 'tarkva-ai-translations' ),
			FileSource::WOULD_WRITE        => __( 'Would be saved', 'tarkva-ai-translations' ),
			'invalid'                      => __( 'did not pass the checks', 'tarkva-ai-translations' ),
			'unknown_language'             => __( 'language not configured', 'tarkva-ai-translations' ),
			'other_language'               => __( 'other language', 'tarkva-ai-translations' ),
			'untranslated'                 => __( 'not translated', 'tarkva-ai-translations' ),
			'source_not_found'             => __( 'original not found', 'tarkva-ai-translations' ),
			'no_id_or_source'              => __( 'no id or original', 'tarkva-ai-translations' ),
			'empty_original'               => __( 'empty original', 'tarkva-ai-translations' ),
			'duplicate'                    => __( 'duplicate', 'tarkva-ai-translations' ),
			'same_as_language_file'        => __( 'same as the language file', 'tarkva-ai-translations' ),
			'from_language_file'           => __( 'from a language file', 'tarkva-ai-translations' ),
			'excluded_domain'              => __( 'excluded text domain', 'tarkva-ai-translations' ),
			'own_domain'                   => __( 'this plugin\'s own texts', 'tarkva-ai-translations' ),
			'script_mismatch'              => __( 'wrong alphabet', 'tarkva-ai-translations' ),
			'wrong_language'               => __( 'in another language', 'tarkva-ai-translations' ),
			'same_as_original'             => __( 'same as the original, left to translate', 'tarkva-ai-translations' ),			'failed_mt'                    => __( 'failed machine translation', 'tarkva-ai-translations' ),
		);
		return $labels[ $bucket ] ?? str_replace( '_', ' ', $bucket );
	}

	private static function example_text( mixed $example ): string {
		return trim( (string) preg_replace( '/^[0-9a-f]{32}:?\s*/', '', (string) $example ) );
	}

	private function file_report( ImportReport $r ): void {
		$a    = $r->to_array();
		$file = (array) ( $a['sections']['file'] ?? array() );
		echo '<p>' . esc_html( sprintf( '%s · %s · %s', (string) ( $file['file'] ?? '' ), strtoupper( (string) ( $file['format'] ?? '' ) ), size_format( (int) ( $file['size'] ?? 0 ) ) ) ) . '</p>';
		$labels = array(
			'units'                       => __( 'Units in the file', 'tarkva-ai-translations' ),
			ImportReport::MAPPED          => __( 'Matched and valid', 'tarkva-ai-translations' ),
			FileSource::MATCHED_BY_TEXT   => __( 'Matched by source text (id not found)', 'tarkva-ai-translations' ),
			ImportReport::UNCHANGED       => __( 'Unchanged', 'tarkva-ai-translations' ),
			FileSource::WOULD_WRITE       => __( 'Would be saved', 'tarkva-ai-translations' ),
			ImportReport::WRITTEN         => __( 'Saved', 'tarkva-ai-translations' ),
			ImportReport::KEPT_LOCAL_EDIT => __( 'Locked, kept', 'tarkva-ai-translations' ),
			'rejected'                    => __( 'Rejected', 'tarkva-ai-translations' ),
			'skipped'                     => __( 'Skipped (empty, other language)', 'tarkva-ai-translations' ),
		);
		$totals = array( 'units' => (int) ( $a['sections']['units'] ?? 0 ) );
		foreach ( (array) $a['languages'] as $data ) {
			foreach ( (array) ( $data['counts'] ?? array() ) as $k => $n ) {
				$totals[ $k ] = ( $totals[ $k ] ?? 0 ) + (int) $n;
			}
			$totals['rejected'] = ( $totals['rejected'] ?? 0 ) + array_sum( (array) ( $data['rejected'] ?? array() ) );
			$totals['skipped']  = ( $totals['skipped'] ?? 0 ) + array_sum( (array) ( $data['skipped'] ?? array() ) );
		}
		echo '<table class="widefat striped" style="max-width:640px"><tbody>';
		foreach ( $labels as $k => $label ) {
			if ( ! empty( $totals[ $k ] ) || in_array( $k, array( 'units', ImportReport::MAPPED ), true ) ) {
				echo '<tr><td>' . esc_html( $label ) . '</td><td><strong>' . esc_html( number_format_i18n( (int) ( $totals[ $k ] ?? 0 ) ) ) . '</strong></td></tr>';
			}
		}
		echo '</tbody></table>';
		$this->exclusions( $a );
		$this->feeds( $a );
		$this->language_details( $a );
	}

	/** @param array<string, mixed> $a */
	private function exclusions( array $a ): void {
		$found = array_filter( (array) ( $a['sections']['exclusions'] ?? array() ) );
		if ( ! $found ) {
			return;
		}
		$labels = array(
			'post_types'     => __( 'Content types left as written', 'tarkva-ai-translations' ),
			'taxonomies'     => __( 'Names left as written', 'tarkva-ai-translations' ),
			'texts'          => __( 'Texts left as written', 'tarkva-ai-translations' ),
			'elements'       => __( 'Page elements left as written', 'tarkva-ai-translations' ),
			'elements_auto'  => __( 'Page elements only you translate', 'tarkva-ai-translations' ),
			'paths'          => __( 'Addresses not translated', 'tarkva-ai-translations' ),
			'only_paths'     => __( 'The only addresses translated', 'tarkva-ai-translations' ),
			'words'          => __( 'Words kept in the glossary', 'tarkva-ai-translations' ),
			'elements_other' => __( 'Not imported: they depend on neighbouring elements or on a state such as hover', 'tarkva-ai-translations' ),
		);
		echo '<h3>' . esc_html__( 'Exclusions', 'tarkva-ai-translations' ) . '</h3>';
		foreach ( $labels as $key => $label ) {
			$this->list_open( $label, array_map( 'strval', (array) ( $found[ $key ] ?? array() ) ) );
		}
	}

	/** @param array<string, mixed> $a */
	private function feeds( array $a ): void {
		$feeds = array_filter( (array) ( $a['sections']['feeds'] ?? array() ) );
		if ( ! $feeds ) {
			return;
		}
		echo '<h3>' . esc_html__( 'Product feeds', 'tarkva-ai-translations' ) . '</h3>';
		$this->list_open( __( 'Stay in their language', 'tarkva-ai-translations' ), array_map( 'strval', (array) ( $feeds['kept'] ?? array() ) ) );
		$this->list_open( __( 'Add these languages first: until then these feeds are in the default language', 'tarkva-ai-translations' ), array_map( 'strval', (array) ( $feeds['unknown'] ?? array() ) ) );
	}

	/** @param string[] $values */
	private function list_open( string $label, array $values ): void {
		if ( $values ) {
			echo '<details class="tarkva-ait-list-open"><summary>' . esc_html( $label ) . ': <strong>' . esc_html( number_format_i18n( count( $values ) ) ) . '</strong></summary><ol data-tarkva-ait-paged="' . esc_attr( (string) self::PER_PAGE ) . '">';
			foreach ( $values as $value ) {
				echo '<li>' . esc_html( $value ) . '</li>';
			}
			echo '</ol><p class="tarkva-ait-pager" hidden><button type="button" class="button button-small" data-go="-1">' . esc_html__( 'Previous', 'tarkva-ai-translations' ) . '</button> <span></span> <button type="button" class="button button-small" data-go="1">' . esc_html__( 'Next', 'tarkva-ai-translations' ) . '</button></p></details>';
		}
	}

	public function run(): void {
		check_admin_referer( 'tarkva_ait_import' );
		AdminModule::allowed();
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked above
		$source = sanitize_key( wp_unslash( $_POST['source'] ?? '' ) );
		$dry    = 'real' !== sanitize_key( wp_unslash( $_POST['mode'] ?? 'dry' ) );
		$force  = ! empty( $_POST['force'] );
		// phpcs:enable
		if ( 'running' === self::state() ) {
			AdminModule::back( 'tarkva-ait-import', __( 'An import is already running.', 'tarkva-ai-translations' ), 'error' );
		}
		update_option( self::STATE, array( 'seen' => time(), 'dry' => $dry, 'step' => '' ), false );
		wp_schedule_single_event( time(), self::HOOK, array( $source, $dry, $force ) );
		spawn_cron();
		AdminModule::back( 'tarkva-ait-import', __( 'Started. It runs in the background, so you can leave this page.', 'tarkva-ai-translations' ), 'success' );
	}

	public function background( mixed $source, mixed $dry = true, mixed $force = false ): void {
		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( 0 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- long imports
		}
		ignore_user_abort( true );
		$dry = (bool) $dry;
		try {
			$opts     = ImportOptions::from_array( array( 'dry_run' => $dry, 'force' => (bool) $force ) );
			$progress = self::progress( $dry );
			$report   = $dry ? $this->plugin->get( 'import' )->plan( (string) $source, $opts, $progress ) : $this->plugin->get( 'import' )->run( (string) $source, $opts, $progress );
			update_option( self::LAST, $report->to_array(), false );
			delete_option( self::STATE );
		} catch ( \Throwable $e ) {
			update_option( self::STATE, array( 'seen' => 0, 'dry' => $dry, 'step' => '', 'error' => $e->getMessage() ), false );
		}
	}

	private static function state(): string {
		$state = get_option( self::STATE );
		if ( ! is_array( $state ) ) {
			return '';
		}
		return (int) ( $state['seen'] ?? 0 ) > time() - self::SILENT ? 'running' : 'stopped';
	}

	/** @return callable(string, int=, int=): void */
	private static function progress( bool $dry ): callable {
		return static function ( string $step, int $done = 0, int $total = 0 ) use ( $dry ): void {
			update_option( self::STATE, array( 'seen' => time(), 'dry' => $dry, 'step' => $step, 'done' => $done, 'total' => $total ), false );
		};
	}

	private static function step_label( string $step ): string {
		$parts = explode( ':', $step );
		$label = match ( $parts[0] ) {
			'dictionary' => __( 'Translations', 'tarkva-ai-translations' ),
			'gettext'    => __( 'Interface texts', 'tarkva-ai-translations' ),
			'sync'       => __( 'Reading your content', 'tarkva-ai-translations' ),
			'units'      => __( 'Reading the file', 'tarkva-ai-translations' ),
			''           => __( 'Starting', 'tarkva-ai-translations' ),
			default      => $parts[0],
		};
		return isset( $parts[1] ) && 'dictionary' === $parts[0] ? $label . ': ' . $parts[1] : $label;
	}

	/** @return array{state: string, title: string, step: string, done: int, total: int, count: string} */
	private static function status_data(): array {
		$state = (array) get_option( self::STATE, array() );
		$done  = (int) ( $state['done'] ?? 0 );
		$total = (int) ( $state['total'] ?? 0 );
		return array(
			'state' => self::state(),
			'title' => ! empty( $state['dry'] ) ? __( 'Preview running', 'tarkva-ai-translations' ) : __( 'Import running', 'tarkva-ai-translations' ),
			'step'  => esc_html( self::step_label( (string) ( $state['step'] ?? '' ) ) ),
			'done'  => $done,
			'total' => $total,
			/* translators: 1: items done, 2: items in all */
			'count' => $total > 0 ? sprintf( __( '%1$s of %2$s', 'tarkva-ai-translations' ), number_format_i18n( $done ), number_format_i18n( $total ) ) : '',
		);
	}

	public function status_json(): void {
		check_ajax_referer( 'tarkva_ait_admin', 'nonce' );
		if ( ! current_user_can( AdminModule::CAP ) ) {
			wp_send_json_error();
		}
		wp_send_json_success( self::status_data() + array( 'export' => self::export_running() ) );
	}

	private static function export_running(): bool {
		$state = (array) get_option( self::EXPORT, array() );
		return (bool) $state && empty( $state['file'] ) && empty( $state['error'] );
	}

	private function status(): void {
		$data  = self::status_data();
		$state = (array) get_option( self::STATE, array() );
		if ( 'running' === $data['state'] ) {
			echo '<div class="tarkva-ait-card tarkva-ait-status tarkva-ait-progress" data-tarkva-ait-progress="1"><p><strong>' . esc_html( $data['title'] ) . '</strong> <span class="tarkva-ait-progress-step">' . esc_html( $data['step'] ) . '</span> <span class="tarkva-ait-progress-count">' . esc_html( $data['count'] ) . '</span></p>';
			echo '<progress max="' . esc_attr( (string) max( 1, $data['total'] ) ) . '" value="' . esc_attr( (string) $data['done'] ) . '"></progress>';
			echo '<p class="description">' . esc_html__( 'This page updates by itself, and the work goes on if you leave it.', 'tarkva-ai-translations' ) . '</p></div>';
			return;
		}
		if ( 'stopped' === $data['state'] ) {
			echo '<div class="tarkva-ait-card tarkva-ait-status is-stopped"><p>' . esc_html( ! empty( $state['error'] ) ? (string) $state['error'] : __( 'The import stopped before it finished. Importing again is safe: your edits are kept.', 'tarkva-ai-translations' ) ) . '</p></div>';
			return;
		}
		$last = get_option( self::LAST );
		if ( is_array( $last ) && ! empty( $last['finished_at'] ) ) {
			$text = ! empty( $last['dry_run'] ) ? __( 'Preview finished. Nothing was changed.', 'tarkva-ai-translations' ) : __( 'Import finished.', 'tarkva-ai-translations' );
			echo '<div class="tarkva-ait-card tarkva-ait-status is-done"><p><strong>' . esc_html( $text ) . '</strong> ' . esc_html( Ui::utc_date( (string) $last['finished_at'] ) ) . ' · <a href="#tarkva-ait-report">' . esc_html__( 'See the report', 'tarkva-ai-translations' ) . '</a></p>';
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			wp_nonce_field( 'tarkva_ait_clear_report' );
			echo '<input type="hidden" name="action" value="tarkva_ait_clear_report"><button class="button">' . esc_html__( 'Remove the report', 'tarkva-ai-translations' ) . '</button></form></div>';
		}
	}

	public function clear_report(): void {
		check_admin_referer( 'tarkva_ait_clear_report' );
		AdminModule::allowed();
		if ( 'running' !== self::state() ) {
			delete_option( self::LAST );
		}
		AdminModule::back( 'tarkva-ait-import', __( 'Report removed.', 'tarkva-ai-translations' ) );
	}

	public function export_all(): void {
		check_admin_referer( 'tarkva_ait_export_all' );
		AdminModule::allowed();
		self::forget_export();
		update_option( self::EXPORT, array( 'seen' => time() ), false );
		wp_schedule_single_event( time(), self::EXPORT_HOOK );
		spawn_cron();
		AdminModule::back( 'tarkva-ait-import', __( 'Started. It runs in the background, so you can leave this page.', 'tarkva-ai-translations' ), 'success' );
	}

	private static function forget_export(): void {
		$state = (array) get_option( self::EXPORT, array() );
		if ( ! empty( $state['file'] ) && \TarkvaAit\Export\Package::owns( (string) $state['file'] ) ) {
			wp_delete_file( (string) $state['file'] );
		}
		delete_option( self::EXPORT );
	}

	public function export_background(): void {
		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( 0 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- long exports
		}
		ignore_user_abort( true );
		try {
			$file = ( new \TarkvaAit\Export\Package( $this->plugin ) )->build( static function ( string $step ): void {
				update_option( self::EXPORT, array( 'seen' => time(), 'step' => $step ), false );
			} );
			update_option( self::EXPORT, array( 'file' => $file ), false );
			wp_schedule_single_event( time() + DAY_IN_SECONDS, self::EXPORT_HOOK . '_end' );
		} catch ( \Throwable $e ) {
			update_option( self::EXPORT, array( 'error' => $e->getMessage() ), false );
		}
	}

	public function export_end(): void {
		self::forget_export();
	}

	public function export_download(): void {
		check_admin_referer( 'tarkva_ait_export_download' );
		if ( ! current_user_can( AdminModule::CAP ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'tarkva-ai-translations' ) );
		}
		$state = (array) get_option( self::EXPORT, array() );
		$file  = (string) ( $state['file'] ?? '' );
		if ( '' === $file || ! \TarkvaAit\Export\Package::owns( $file ) || ! is_readable( $file ) ) {
			AdminModule::back( 'tarkva-ait-import', __( 'The export is gone. Export again.', 'tarkva-ai-translations' ), 'error' );
		}
		nocache_headers();
		header( 'Content-Type: application/zip' );
		header( 'Content-Disposition: attachment; filename="' . sanitize_file_name( 'translations-' . gmdate( 'Ymd-His' ) . '.zip' ) . '"' );
		header( 'Content-Length: ' . (string) filesize( $file ) );
		header( 'X-Content-Type-Options: nosniff' );
		readfile( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- file download
		exit;
	}

	public function package_background( mixed $path, mixed $dry = true, mixed $force = false ): void {
		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( 0 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- long imports
		}
		ignore_user_abort( true );
		$dry = (bool) $dry;
		if ( ! \TarkvaAit\Export\Package::owns( (string) $path ) ) {
			update_option( self::STATE, array( 'seen' => 0, 'dry' => $dry, 'step' => '', 'error' => __( 'The uploaded file was not found.', 'tarkva-ai-translations' ) ), false );
			return;
		}
		try {
			$report = ( new \TarkvaAit\Export\Package( $this->plugin ) )->import(
				(string) $path,
				$dry,
				(bool) $force,
				self::progress( $dry )
			);
			update_option( self::LAST, $report->to_array(), false );
			delete_option( self::STATE );
		} catch ( \Throwable $e ) {
			update_option( self::STATE, array( 'seen' => 0, 'dry' => $dry, 'step' => '', 'error' => $e->getMessage() ), false );
		}
		wp_delete_file( (string) $path );
	}

	/** @param array<string, mixed> $a */
	private function package_report( array $a ): void {
		$labels = array(
			'languages'          => __( 'Languages', 'tarkva-ai-translations' ),
			'post_types'         => __( 'Content types left as written', 'tarkva-ai-translations' ),
			'taxonomies'         => __( 'Names left as written', 'tarkva-ai-translations' ),
			'texts'              => __( 'Texts left as written', 'tarkva-ai-translations' ),
			'elements'           => __( 'Page elements left as written', 'tarkva-ai-translations' ),
			'elements_auto'      => __( 'Page elements only you translate', 'tarkva-ai-translations' ),
			'paths'              => __( 'Addresses not translated', 'tarkva-ai-translations' ),
			'only_paths'         => __( 'The only addresses translated', 'tarkva-ai-translations' ),
			'text_domains'       => __( 'Excluded text domains', 'tarkva-ai-translations' ),
			'source_domains'     => __( 'Themes or plugins not written in English', 'tarkva-ai-translations' ),
			'glossary'           => __( 'Glossary', 'tarkva-ai-translations' ),
			'overrides'          => __( 'Interface texts you edited', 'tarkva-ai-translations' ),
			'feeds'              => __( 'Feed languages', 'tarkva-ai-translations' ),
			'feed_copies'        => __( 'Other product feeds', 'tarkva-ai-translations' ),
			'category_languages' => __( 'Limited product categories', 'tarkva-ai-translations' ),
			'visitor_language'   => __( 'Automatic language', 'tarkva-ai-translations' ),
			'values'             => __( 'Other settings', 'tarkva-ai-translations' ),
		);
		foreach ( (array) ( $a['sections']['settings'] ?? array() ) as $key => $values ) {
			$this->list_open( (string) ( $labels[ $key ] ?? $key ), array_map( 'strval', (array) $values ) );
		}
		foreach ( (array) ( $a['errors'] ?? array() ) as $error ) {
			echo '<p class="notice notice-error">' . esc_html( (string) $error ) . '</p>';
		}
	}
}
