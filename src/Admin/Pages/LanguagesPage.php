<?php

namespace TarkvaAit\Admin\Pages;

use TarkvaAit\Admin\AdminModule;
use TarkvaAit\Admin\Ui;
use TarkvaAit\Language\Catalog;
use TarkvaAit\Language\Language;
use TarkvaAit\Pipeline\Brief;
use TarkvaAit\Plugin;

defined( 'ABSPATH' ) || exit;

final class LanguagesPage {

	private const IMPORT_HIDDEN = 'tarkva_ait_import_hidden';

	public function __construct( private readonly Plugin $plugin ) {}

	public function title(): string {
		return __( 'Languages', 'tarkva-ai-translations' );
	}

	public function register_actions(): void {
		add_action( 'admin_post_tarkva_ait_add_languages', array( $this, 'add' ) );
		add_action( 'admin_post_tarkva_ait_save_languages', array( $this, 'save' ) );
		add_action( 'admin_post_tarkva_ait_hide_import', array( $this, 'hide_import' ) );
		add_action( 'wp_ajax_tarkva_ait_language_order', array( $this, 'order' ) );
	}

	public function hide_import(): void {
		check_admin_referer( 'tarkva_ait_hide_import' );
		AdminModule::allowed();
		update_option( self::IMPORT_HIDDEN, '1', false );
		AdminModule::back( AdminModule::SLUG, __( 'Closed. You can still import any time under Translation → Import & export.', 'tarkva-ai-translations' ) );
	}

	public function render(): void {
		$reg = $this->plugin->registry();
		Ui::page_open( __( 'Languages', 'tarkva-ai-translations' ) );
		AdminModule::notice();
		if ( ! $reg->source() ) {
			$this->setup();
			echo '</div>';
			return;
		}

		$this->existing_translations( false );
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'tarkva_ait_save_languages' );
		echo '<input type="hidden" name="action" value="tarkva_ait_save_languages">';
		Ui::card_open( __( 'Website languages', 'tarkva-ai-translations' ) );
		echo '<div class="tarkva-ait-langlist"><div class="tarkva-ait-lang is-head"><span class="tarkva-ait-lang-grip"></span><span></span><span>' . esc_html__( 'Code', 'tarkva-ai-translations' ) . '</span><span>' . esc_html__( 'URL', 'tarkva-ai-translations' ) . '</span><span>' . esc_html__( 'Active', 'tarkva-ai-translations' ) . '</span><span></span></div>';
		foreach ( $reg->all() as $lang ) {
			$this->row( $lang );
		}
		echo '</div>';
		echo '<p class="description">' . esc_html__( 'Drag the dots to change the order in the language switcher. The new order saves by itself.', 'tarkva-ai-translations' ) . '</p>';
		echo '<div class="tarkva-ait-actions">';
		submit_button( __( 'Save changes', 'tarkva-ai-translations' ), 'primary', 'submit', false );
		echo '</div>';
		Ui::card_close();
		echo '</form>';

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'tarkva_ait_add_languages' );
		echo '<input type="hidden" name="action" value="tarkva_ait_add_languages">';
		Ui::card_open( __( 'Add languages', 'tarkva-ai-translations' ) );
		$this->picker();
		echo '<div class="tarkva-ait-actions">';
		submit_button( __( 'Add selected languages', 'tarkva-ai-translations' ), 'primary', 'submit', false );
		echo '<span class="description">' . esc_html__( 'New languages start switched off: nothing is translated or shown until you switch on Active. Switching one off later keeps its translations.', 'tarkva-ai-translations' ) . '</span></div>';
		Ui::card_close();
		echo '</form></div>';
	}

	private function setup(): void {
		$this->existing_translations();
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'tarkva_ait_add_languages' );
		echo '<input type="hidden" name="action" value="tarkva_ait_add_languages">';
		Ui::card_open( __( 'Set up your languages', 'tarkva-ai-translations' ) );
		Ui::row_open( __( 'Default language', 'tarkva-ai-translations' ), 'tarkva-ait-source' );
		echo '<select id="tarkva-ait-source" name="source" required>';
		foreach ( Catalog::all() as $locale => $data ) {
			printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( (string) $locale ), selected( get_locale(), (string) $locale, false ), esc_html( self::label( (string) $locale, $data ) ) );
		}
		echo '</select>';
		Ui::row_close( __( 'Select the language your content is written in.', 'tarkva-ai-translations' ) );
		Ui::row_open( __( 'Translate into', 'tarkva-ai-translations' ) );
		$this->picker();
		Ui::row_close();
		echo '<div class="tarkva-ait-actions">';
		submit_button( __( 'Save', 'tarkva-ai-translations' ), 'primary', 'submit', false );
		echo '</div>';
		Ui::card_close();
		echo '</form>';
	}

	private function existing_translations( bool $setup = true ): void {
		if ( get_option( self::IMPORT_HIDDEN ) ) {
			return;
		}
		$import = $this->plugin->get( 'import' );
		$found  = array_filter( $import->sources(), static fn( $s ) => 'file' !== $s->id() && $s->detect() && ! $import->runs( 1, $s->id() ) );
		$other  = $setup ? \TarkvaAit\Import\OtherPlugins::found() : array();
		if ( ! $found && ! $other ) {
			return;
		}
		Ui::card_open( __( 'Existing translations found', 'tarkva-ai-translations' ) );
		foreach ( $found as $id => $source ) {
			$info = $source->describe();
			echo '<h3>' . esc_html( $source->label() ) . '</h3>';
			if ( ! empty( $info['languages'] ) && is_array( $info['languages'] ) ) {
				echo '<p>' . esc_html__( 'Languages:', 'tarkva-ai-translations' ) . ' <code>' . esc_html( implode( ', ', array_map( 'strval', array_keys( $info['languages'] ) ) ) ) . '</code></p>';
			}
			echo '<p>' . esc_html__( 'Import sets up the same languages and URLs and brings over its translations, so they are not translated (and paid for) again.', 'tarkva-ai-translations' ) . '</p>';
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="tarkva-ait-actions">';
			wp_nonce_field( 'tarkva_ait_import' );
			echo '<input type="hidden" name="action" value="tarkva_ait_import"><input type="hidden" name="source" value="' . esc_attr( (string) $id ) . '">';
			echo '<button class="button button-primary" name="mode" value="dry">' . esc_html__( 'Preview import', 'tarkva-ai-translations' ) . '</button> ';
			echo '<button class="button" name="mode" value="real" data-tarkva-ait-confirm="' . esc_attr( __( 'Import now?', 'tarkva-ai-translations' ) ) . '">' . esc_html__( 'Import', 'tarkva-ai-translations' ) . '</button></form>';
		}
		if ( $found ) {
			echo '<p class="description">' . esc_html__( 'Importing only reads the other plugin\'s data: nothing in it is changed or deleted. To go back, deactivate this plugin and activate the other one again.', 'tarkva-ai-translations' ) . '</p>';
		}
		foreach ( $other as $o ) {
			echo '<h3>' . esc_html( $o['name'] ) . '</h3><p>' . esc_html( $o['note'] ) . '</p>';
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="tarkva-ait-actions">';
		wp_nonce_field( 'tarkva_ait_hide_import' );
		echo '<input type="hidden" name="action" value="tarkva_ait_hide_import"><button class="button">' . esc_html__( 'Close, I don\'t want to import', 'tarkva-ai-translations' ) . '</button></form>';
		Ui::card_close();
	}

	private function picker(): void {
		$configured = array_map( static fn( Language $l ) => $l->locale, $this->plugin->registry()->all() );
		echo '<input type="search" class="tarkva-ait-picker-search" data-tarkva-ait-filter="tarkva-ait-picker" placeholder="' . esc_attr__( 'Find a language…', 'tarkva-ai-translations' ) . '" aria-label="' . esc_attr__( 'Find a language', 'tarkva-ai-translations' ) . '">';
		echo '<div class="tarkva-ait-picker" id="tarkva-ait-picker">';
		$all = Catalog::all();
		uasort( $all, static fn( $a, $b ) => strcasecmp( (string) ( $a['name'] ?? '' ), (string) ( $b['name'] ?? '' ) ) );
		foreach ( $all as $locale => $data ) {
			if ( in_array( (string) $locale, $configured, true ) ) {
				continue;
			}
			printf( '<label><input type="checkbox" name="add[]" value="%1$s"> %2$s</label>', esc_attr( (string) $locale ), esc_html( self::label( (string) $locale, $data ) ) );
		}
		echo '</div>';
	}

	/** @param array<string, mixed> $data */
	private static function label( string $locale, array $data ): string {
		$name   = (string) ( $data['name'] ?? $locale );
		$native = (string) ( $data['native'] ?? '' );
		return '' !== $native && $native !== $name ? $name . ' — ' . $native : $name;
	}

	private function row( Language $l ): void {
		$id   = (int) $l->id;
		$base = 'langs[' . $id . ']';
		echo '<div class="tarkva-ait-lang"' . ( $l->is_source() ? '' : ' data-tarkva-ait-lang="' . esc_attr( (string) $id ) . '"' ) . '>';
		echo '<span class="tarkva-ait-lang-grip">' . ( $l->is_source() ? '' : '<button type="button" class="tarkva-ait-drag" aria-label="' . esc_attr__( 'Drag to change the order, or press the up and down arrow keys', 'tarkva-ai-translations' ) . '" title="' . esc_attr__( 'Drag to change the order', 'tarkva-ai-translations' ) . '"></button>' ) . '</span>';
		echo '<span><strong>' . esc_html( $l->name ) . '</strong>' . ( $l->is_source() ? ' <span class="description">' . esc_html__( 'default language', 'tarkva-ai-translations' ) . '</span>' : '' ) . '</span>';
		echo '<span class="tarkva-ait-code">' . esc_html( $l->locale ) . '</span>';
		if ( $l->is_source() ) {
			echo '<span>/</span><span><label class="tarkva-ait-toggle" title="' . esc_attr__( 'The default language is always active.', 'tarkva-ai-translations' ) . '"><input type="checkbox" checked disabled><span></span></label></span>';
		} else {
			echo '<span><input type="text" name="' . esc_attr( $base . '[url_slug]' ) . '" value="' . esc_attr( (string) $l->url_slug ) . '" pattern="[a-z0-9][a-z0-9_\-]*" aria-label="' . esc_attr__( 'URL slug', 'tarkva-ai-translations' ) . '"></span>';
			echo '<span>';
			Ui::toggle( $base . '[active]', $l->is_active() );
			echo '</span>';
		}
		echo '<span class="tarkva-ait-lang-tools">';
		echo '<button type="button" class="button-link" data-tarkva-ait-toggle="tarkva-ait-more-' . esc_attr( (string) $id ) . '">' . esc_html__( 'Settings', 'tarkva-ai-translations' ) . '</button>';
		if ( ! $l->is_source() ) {
			echo ' · <button type="submit" class="button-link button-link-delete" name="remove" value="' . esc_attr( (string) $id ) . '" formnovalidate data-tarkva-ait-confirm="' . esc_attr( __( 'Remove this language? Its translations are kept.', 'tarkva-ai-translations' ) ) . '">' . esc_html__( 'Remove', 'tarkva-ai-translations' ) . '</button>';
		}
		echo '</span>';

		echo '<div class="tarkva-ait-lang-more" id="tarkva-ait-more-' . esc_attr( (string) $id ) . '" hidden>';
		$auto = \TarkvaAit\Frontend\Flags::code( $l );
		Ui::row_open( __( 'Flag', 'tarkva-ai-translations' ), 'tarkva-ait-flag-' . $id );
		echo '<input type="text" id="tarkva-ait-flag-' . esc_attr( (string) $id ) . '" name="' . esc_attr( $base . '[flag]' ) . '" size="8" value="' . esc_attr( (string) $l->setting( \TarkvaAit\Frontend\Flags::SETTING, '' ) ) . '" placeholder="' . esc_attr( (string) ( $auto ?? '' ) ) . '">';
		Ui::row_close( __( 'Country code such as gb, us or at. Empty: automatic. "none": no flag.', 'tarkva-ai-translations' ) );
		if ( $l->is_source() ) {
			$targets = array_map( static fn( Language $t ) => $t->locale, $this->plugin->registry()->targets() );
			Ui::row_open( __( 'Default language', 'tarkva-ai-translations' ), 'tarkva-ait-source-locale' );
			echo '<select id="tarkva-ait-source-locale" name="source_locale">';
			foreach ( Catalog::all() as $locale => $data ) {
				if ( ! in_array( (string) $locale, $targets, true ) ) {
					printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( (string) $locale ), selected( $l->locale, (string) $locale, false ), esc_html( self::label( (string) $locale, $data ) ) );
				}
			}
			echo '</select><p><label><input type="checkbox" name="source_retranslate" value="1"> ' . esc_html__( 'Re-translate all strings from new language', 'tarkva-ai-translations' ) . '</label></p>';
			Ui::row_close( __( 'Select the language your content is written in. Changing it does not change your content, only what it is translated from.', 'tarkva-ai-translations' ) );
		}
		if ( ! $l->is_source() ) {
			$policy = 'keep' === $l->setting( 'slug_policy' ) ? 'keep' : 'generate';
			Ui::row_open( __( 'Page addresses', 'tarkva-ai-translations' ) );
			Ui::choices( $base . '[slug_policy]', array( 'generate' => __( 'Translate', 'tarkva-ai-translations' ), 'keep' => __( 'Keep the original', 'tarkva-ai-translations' ) ), $policy );
			Ui::row_close( __( 'For pages that have no translated address yet. Existing addresses never change.', 'tarkva-ai-translations' ) );
			Ui::row_open( __( 'Word for page numbers', 'tarkva-ai-translations' ), 'tarkva-ait-pw-' . $id );
			echo '<input type="text" id="tarkva-ait-pw-' . esc_attr( (string) $id ) . '" name="' . esc_attr( $base . '[page_word]' ) . '" value="' . esc_attr( rawurldecode( $this->plugin->get( 'links' )->page_word( $l ) ) ) . '" size="14">';
			Ui::row_close( __( 'The word in addresses such as /category/page/2/. Change it only to keep the addresses your site already has.', 'tarkva-ai-translations' ) );
			Ui::row_open( __( 'hreflang', 'tarkva-ai-translations' ), 'tarkva-ait-hl-' . $id );
			echo '<input type="text" id="tarkva-ait-hl-' . esc_attr( (string) $id ) . '" name="' . esc_attr( $base . '[hreflang]' ) . '" value="' . esc_attr( $l->hreflang ) . '" size="8"> + <input type="text" name="' . esc_attr( $base . '[aliases]' ) . '" value="' . esc_attr( implode( ',', $l->hreflang_aliases ) ) . '" size="10" placeholder="' . esc_attr__( 'also as…', 'tarkva-ai-translations' ) . '" aria-label="' . esc_attr__( 'Extra hreflang codes', 'tarkva-ai-translations' ) . '">';
			Ui::row_close( __( 'The code search engines see. Extra codes, comma-separated (e.g. de for all German speakers).', 'tarkva-ai-translations' ) );
			Ui::row_open( __( 'AI instructions', 'tarkva-ai-translations' ), 'tarkva-ait-ai-' . $id );
			echo '<textarea id="tarkva-ait-ai-' . esc_attr( (string) $id ) . '" name="' . esc_attr( $base . '[instructions]' ) . '" class="large-text" rows="2" maxlength="2000" placeholder="' . esc_attr__( 'e.g. Use the informal form of address.', 'tarkva-ai-translations' ) . '">' . esc_textarea( (string) $l->setting( Brief::LANGUAGE_SETTING, '' ) ) . '</textarea>';
			Ui::row_close( __( 'Only for this language, added to the site-wide AI instructions.', 'tarkva-ai-translations' ) );
		}
		echo '</div></div>';
	}

	public function add(): void {
		check_admin_referer( 'tarkva_ait_add_languages' );
		AdminModule::allowed();
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce and capability checked by AdminModule::check() above
		$source  = sanitize_text_field( wp_unslash( $_POST['source'] ?? '' ) );
		$locales = array_map( 'strval', (array) map_deep( wp_unslash( $_POST['add'] ?? array() ), 'sanitize_text_field' ) );
		// phpcs:enable
		$reg    = $this->plugin->registry();
		$added  = array();
		$errors = array();
		try {
			if ( '' !== $source && ! $reg->source() ) {
				$reg->add( $source, Language::ROLE_SOURCE );
			}
		} catch ( \InvalidArgumentException $e ) {
			AdminModule::back( AdminModule::SLUG, $e->getMessage(), 'error' );
		}
		foreach ( array_diff( $locales, array( $source ) ) as $locale ) {
			try {
				$added[] = $reg->add( $locale, Language::ROLE_TARGET )->name;
			} catch ( \InvalidArgumentException $e ) {
				$errors[] = $e->getMessage();
			}
		}
		flush_rewrite_rules( false );
		if ( $errors ) {
			AdminModule::back( AdminModule::SLUG, implode( ' ', $errors ), 'error' );
		}
		AdminModule::back(
			AdminModule::SLUG,
			$added
				/* translators: %s: language names */
				? sprintf( __( 'Added: %s. Switch on Active to start translating.', 'tarkva-ai-translations' ), implode( ', ', $added ) )
				: __( 'Saved.', 'tarkva-ai-translations' )
		);
	}

	private static function retranslate_machine( int $source_lang_id ): void {
		global $wpdb;
		$now = current_time( 'mysql', true );
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- plugin-owned tables; values bound through prepare()
			$wpdb->prepare(
				'INSERT INTO %i (source_id, lang_id, kind, priority, state, attempts, context, created_at, updated_at)
				 SELECT t.source_id, t.lang_id, %d, %d, 0, 0, %s, %s, %s FROM %i t JOIN %i s ON s.id = t.source_id
				 WHERE s.lang_id = %d AND t.status = %d AND t.context_id = 0 AND t.form = 0
				 ON DUPLICATE KEY UPDATE state = IF(state = 1, state, 0), attempts = 0, claimed_until = NULL, context = VALUES(context), updated_at = VALUES(updated_at)',
				\TarkvaAit\Store\Schema::table( 'queue' ),
				\TarkvaAit\Queue\QueueStore::KIND_TEXT,
				\TarkvaAit\Queue\Importance::priority( \TarkvaAit\Queue\QueueStore::PRIO_LONG, array() ),
				wp_json_encode( array( 'retranslate' => 1 ) ),
				$now,
				$now,
				\TarkvaAit\Store\Schema::table( 'translations' ),
				\TarkvaAit\Store\Schema::table( 'sources' ),
				$source_lang_id,
				\TarkvaAit\Store\Status::MACHINE
			)
		);
		do_action( 'tarkva_ait_queued' );
	}

	public function order(): void {
		check_ajax_referer( 'tarkva_ait_admin', 'nonce' );
		if ( ! current_user_can( AdminModule::CAP ) ) {
			wp_send_json_error();
		}
		$reg    = $this->plugin->registry();
		$posted = array_map( 'intval', explode( ',', sanitize_text_field( wp_unslash( $_POST['order'] ?? '' ) ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked above
		foreach ( array_values( array_intersect( $posted, array_keys( $reg->targets() ) ) ) as $position => $lang_id ) {
			$reg->update( (int) $lang_id, array( 'sort_order' => $position + 1 ) );
		}
		wp_send_json_success();
	}

	public function save(): void {
		check_admin_referer( 'tarkva_ait_save_languages' );
		AdminModule::allowed();
		$reg = $this->plugin->registry();
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce and capability checked by AdminModule::check() above
		$remove = intval( $_POST['remove'] ?? 0 );
		if ( $remove ) {
			try {
				$reg->remove( $remove );
				flush_rewrite_rules( false );
				AdminModule::back( AdminModule::SLUG, __( 'Language removed. Its translations are kept.', 'tarkva-ai-translations' ) );
			} catch ( \InvalidArgumentException $e ) {
				AdminModule::back( AdminModule::SLUG, $e->getMessage(), 'error' );
			}
		}
		$posted      = (array) map_deep( wp_unslash( $_POST['langs'] ?? array() ), 'sanitize_text_field' );
		$new_source  = sanitize_text_field( wp_unslash( $_POST['source_locale'] ?? '' ) );
		$retranslate = ! empty( $_POST['source_retranslate'] );
		// phpcs:enable
		$errors = array();
		$source = $reg->source();
		if ( $source && '' !== $new_source && $new_source !== $source->locale ) {
			try {
				$reg->relabel_source( $new_source );
				if ( $retranslate ) {
					self::retranslate_machine( $source->id );
				}
				\TarkvaAit\Store\Cache::bump();
				update_option( 'tarkva_ait_gettext_generation', (int) get_option( 'tarkva_ait_gettext_generation', 1 ) + 1 );
			} catch ( \InvalidArgumentException $e ) {
				$errors[] = $e->getMessage();
			}
		}
		foreach ( (array) $posted as $id => $in ) {
			$lang = $reg->by_id( (int) $id );
			if ( ! $lang || ! is_array( $in ) ) {
				continue;
			}
			$changes = array( 'settings' => array() );
			$changes['settings'][ \TarkvaAit\Frontend\Flags::SETTING ] = (string) preg_replace( '/[^a-z0-9-]/', '', strtolower( sanitize_text_field( (string) ( $in['flag'] ?? '' ) ) ) );
			if ( ! $lang->is_source() ) {
				$changes['url_slug']         = sanitize_key( (string) ( $in['url_slug'] ?? '' ) );
				$changes['hreflang']         = sanitize_text_field( (string) ( $in['hreflang'] ?? $lang->hreflang ) );
				$changes['hreflang_aliases'] = array_values( array_filter( array_map( 'sanitize_text_field', explode( ',', (string) ( $in['aliases'] ?? '' ) ) ) ) );
				$changes['status']                                  = ! empty( $in['active'] ) ? Language::STATUS_ACTIVE : ( Language::STATUS_DISABLED === $lang->status ? Language::STATUS_DISABLED : Language::STATUS_HIDDEN );
				$changes['settings']['slug_policy']                 = 'keep' === sanitize_key( (string) ( $in['slug_policy'] ?? '' ) ) ? 'keep' : 'generate';
				$changes['settings'][ Brief::LANGUAGE_SETTING ]     = mb_substr( sanitize_textarea_field( (string) ( $in['instructions'] ?? '' ) ), 0, 2000 );
				if ( isset( $in['page_word'] ) ) {
					global $wp_rewrite;
					$this->plugin->get( 'slugs' )->set_base( $lang->id, (string) $wp_rewrite->pagination_base, sanitize_text_field( (string) $in['page_word'] ) );
				}
			}
			try {
				$reg->update( $lang->id, $changes );
			} catch ( \InvalidArgumentException $e ) {
				$errors[] = $lang->name . ': ' . $e->getMessage();
			}
		}
		flush_rewrite_rules( false );
		AdminModule::back( AdminModule::SLUG, $errors ? implode( ' ', $errors ) : __( 'Changes saved.', 'tarkva-ai-translations' ), $errors ? 'error' : 'success' );
	}
}
