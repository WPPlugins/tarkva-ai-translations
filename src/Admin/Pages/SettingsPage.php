<?php

namespace TarkvaAit\Admin\Pages;

use TarkvaAit\Admin\AdminModule;
use TarkvaAit\Admin\Ui;
use TarkvaAit\Core\Lifecycle;
use TarkvaAit\Gettext\GettextLayer;
use TarkvaAit\Html\PageCapture;
use TarkvaAit\Plugin;

defined( 'ABSPATH' ) || exit;

final class SettingsPage {

	public function __construct( private readonly Plugin $plugin ) {}

	public function title(): string {
		return __( 'Advanced', 'tarkva-ai-translations' );
	}

	public function register_actions(): void {
		add_action( 'admin_post_tarkva_ait_save_settings', array( $this, 'save' ) );
		add_action( 'admin_post_tarkva_ait_scan', array( $this, 'scan' ) );
	}

	public function render(): void {
		Ui::page_open( __( 'Advanced', 'tarkva-ai-translations' ) );
		AdminModule::notice();
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'tarkva_ait_save_settings' );
		echo '<input type="hidden" name="action" value="tarkva_ait_save_settings"><table class="form-table">';
		$this->lines( 'excluded', __( 'Excluded text domains', 'tarkva-ai-translations' ), (array) get_option( GettextLayer::OPTION_EXCLUDED, array() ), __( 'Never translated. One text domain per line.', 'tarkva-ai-translations' ) );
		$this->lines( 'source_domains', __( 'Themes or plugins not written in English', 'tarkva-ai-translations' ), (array) get_option( GettextLayer::OPTION_SOURCE_DOMAINS, array() ), __( 'The built-in texts of themes and plugins are normally written in English, whatever language your site is in. If one of yours has them in your default language instead, add its text domain here, one per line, so they are translated correctly. If your default language is English, leave this empty.', 'tarkva-ai-translations' ) );
		$kept = \TarkvaAit\Store\Exclusions::class;
		$this->lines( 'kept_post_types', __( 'Content types left as written', 'tarkva-ai-translations' ), $kept::list( $kept::POST_TYPES ), __( 'Content types that are not translated. One per line, for example product.', 'tarkva-ai-translations' ) );
		$this->lines( 'kept_taxonomies', __( 'Names left as written', 'tarkva-ai-translations' ), $kept::list( $kept::TAXONOMIES ), __( 'Taxonomies whose names are not translated, such as brands. One per line, for example product_brand.', 'tarkva-ai-translations' ) );
		$this->lines( 'kept_texts', __( 'Texts left as written', 'tarkva-ai-translations' ), $kept::list( $kept::TEXTS ), __( 'Single texts of themes and plugins that are never translated. One per line, exactly as written. To limit one to a theme or plugin, put its text domain first, for example [woocommerce] Sale!', 'tarkva-ai-translations' ) );
		$this->lines( 'kept_elements', __( 'Page elements left as written', 'tarkva-ai-translations' ), $kept::list( $kept::ELEMENTS ), __( 'Elements whose text is never translated. One CSS selector per line, for example .brand-name, #legal or .notes > p.', 'tarkva-ai-translations' ) );
		$this->lines( 'kept_elements_auto', __( 'Page elements only you translate', 'tarkva-ai-translations' ), $kept::list( $kept::ELEMENTS_AUTO ), __( 'Never sent to AI, but a translation you write or import is shown. One CSS selector per line.', 'tarkva-ai-translations' ) );
		$this->lines( 'kept_paths', __( 'Addresses not translated', 'tarkva-ai-translations' ), $kept::list( $kept::PATHS ), __( 'These pages exist only in the default language. One per line, for example /terms/, / for the homepage, or /blog/* for everything under it.', 'tarkva-ai-translations' ) );
		$this->lines( 'only_paths', __( 'Translate only these addresses', 'tarkva-ai-translations' ), $kept::list( $kept::ONLY_PATHS ), __( 'Leave empty to translate every address. Written the same way as above; everything else stays in the default language.', 'tarkva-ai-translations' ) );
		echo '<tr><th>' . esc_html__( 'Other text on pages', 'tarkva-ai-translations' ) . '</th><td><label><input type="checkbox" name="page_capture" value="1"' . checked( PageCapture::enabled(), true, false ) . '> ' . esc_html__( 'Translate all other text visitors see (recommended)', 'tarkva-ai-translations' ) . '</label><p class="description">' . esc_html__( 'Text printed by themes, page builders, snippets and plugins that is not stored content or a translatable interface text. Only text that also appears on the page in your default language is picked up; links, form values and scripts are never changed. To keep a part of a page untranslated, add notranslate to its CSS class field (block editor: Block → Advanced → Additional CSS class; Elementor: Advanced → CSS Classes). To keep single words or names, use Glossary → Keep unchanged.', 'tarkva-ai-translations' ) . '</p></td></tr>';
		if ( class_exists( 'WooCommerce' ) ) {
			echo '<tr><th>' . esc_html__( 'Customer emails', 'tarkva-ai-translations' ) . '</th><td><label><input type="checkbox" name="translate_emails" value="1"' . checked( '0' !== (string) get_option( \TarkvaAit\Compat\WooCommerce\WooCommerceModule::OPTION_EMAILS, '1' ), true, false ) . '> ' . esc_html__( 'Send order and account emails in the customer\'s language', 'tarkva-ai-translations' ) . '</label></td></tr>';
			$copies = \TarkvaAit\Compat\ProductFeeds\FeedCopies::class;
			$this->lines( 'feed_copies', __( 'Other product feeds', 'tarkva-ai-translations' ), (array) get_option( $copies::OPTION, array() ), __( 'For a feed plugin without its own language setting. One per line: the language\'s address code, then the feed\'s address, for example de https://example.com/feed.xml. A translated copy is kept up to date. Translations you already have are reused, and text without one is listed under Translations.', 'tarkva-ai-translations' ) );
			$this->feed_copies();
		}
		if ( function_exists( 'WPO_WCPDF' ) ) {
			echo '<tr><th>' . esc_html__( 'PDF invoices', 'tarkva-ai-translations' ) . '</th><td><label><input type="checkbox" name="translate_invoices" value="1"' . checked( '0' !== (string) get_option( \TarkvaAit\Compat\PdfInvoices\PdfInvoicesModule::OPTION_TRANSLATE, '1' ), true, false ) . '> ' . esc_html__( 'Create invoices and packing slips in the order\'s language', 'tarkva-ai-translations' ) . '</label></td></tr>';
		}
		echo '<tr><th>' . esc_html__( 'Image text', 'tarkva-ai-translations' ) . '</th><td><label><input type="checkbox" name="translate_media" value="1"' . checked( \TarkvaAit\Store\FieldRegistry::media_enabled(), true, false ) . '> ' . esc_html__( 'Translate the alt text and captions of images in your media library', 'tarkva-ai-translations' ) . '</label><p class="description">' . esc_html__( 'Helps in image search. On a shop with many product images this can use a lot of words.', 'tarkva-ai-translations' ) . '</p></td></tr>';
		echo '<tr><th>' . esc_html__( 'Advanced SEO', 'tarkva-ai-translations' ) . ' ';
		\TarkvaAit\Admin\Ui::pro_tag();
		echo '</th><td>';
		if ( has_action( 'tarkva_ait_seo_setting' ) ) {
			do_action( 'tarkva_ait_seo_setting' );
		} else {
			echo '<p>' . esc_html__( 'Category SEO texts, SEO texts built from templates and structured data in every language. With Yoast SEO, Rank Math, SEOPress and All in One SEO, the SEO texts you set for each page are already translated.', 'tarkva-ai-translations' ) . '</p><p><a href="' . esc_url( \TarkvaAit\Admin\Ui::PRO_URL ) . '" target="_blank" rel="noopener">' . esc_html__( 'Get PRO', 'tarkva-ai-translations' ) . '</a></p>';
		}
		echo '</td></tr>';
		$level = \TarkvaAit\Core\Speed::level();
		echo '<tr><th><label for="tarkva-ait-speed">' . esc_html__( 'Translation speed', 'tarkva-ai-translations' ) . '</label></th><td><div class="tarkva-ait-speed"><input type="range" id="tarkva-ait-speed" name="speed" min="1" max="4" step="1" value="' . esc_attr( (string) $level ) . '" list="tarkva-ait-speed-levels"><datalist id="tarkva-ait-speed-levels">';
		foreach ( \TarkvaAit\Core\Speed::labels() as $n => $name ) {
			echo '<option value="' . esc_attr( (string) $n ) . '" label="' . esc_attr( $name ) . '"></option>';
		}
		echo '</datalist><div class="tarkva-ait-speed__labels">';
		foreach ( \TarkvaAit\Core\Speed::labels() as $n => $name ) {
			echo '<span' . ( $n === $level ? ' class="is-current"' : '' ) . '>' . esc_html( $name ) . '</span>';
		}
		echo '</div></div><p class="description">' . esc_html__( 'How quickly new text on your site is found and translated. Recommended: Balanced. Use higher speeds on more powerful server hardware.', 'tarkva-ai-translations' ) . '</p></td></tr>';
		$caches = \TarkvaAit\Compat\Cache\CachePurgeModule::detected();
		if ( $caches ) {
			echo '<tr><th>' . esc_html__( 'Page cache', 'tarkva-ai-translations' ) . '</th><td><input type="hidden" name="cache_purge_shown" value="1"><label><input type="checkbox" name="cache_purge" value="1"' . checked( '0' !== (string) get_option( \TarkvaAit\Compat\Cache\CachePurgeModule::OPTION, '1' ), true, false ) . '> ' . esc_html__( 'When a translation changes, clear the translated page from the page cache and load it again, so it stays fast for visitors (recommended)', 'tarkva-ai-translations' ) . '</label><p class="description">' . esc_html(
				/* translators: %s: names of page cache plugins */
				sprintf( __( 'Found: %s.', 'tarkva-ai-translations' ), implode( ', ', $caches ) )
			) . '</p></td></tr>';
		}
		echo '<tr><th>' . esc_html__( 'Uninstall', 'tarkva-ai-translations' ) . '</th><td><label><input type="checkbox" name="delete_data" value="1"' . checked( (bool) get_option( Lifecycle::OPTION_DELETE_DATA ), true, false ) . '> ' . esc_html__( 'Delete all translations and settings when the plugin is deleted', 'tarkva-ai-translations' ) . '</label></td></tr>';
		echo '</table>';
		submit_button();
		echo '</form>';

		echo '<h2>' . esc_html__( 'Content scan', 'tarkva-ai-translations' ) . '</h2><p>' . esc_html__( 'Not needed in normal use: content is picked up when it is saved, and changes made around WordPress (such as direct database imports) are checked every hour. Run it to check all content now.', 'tarkva-ai-translations' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'tarkva_ait_scan' );
		echo '<input type="hidden" name="action" value="tarkva_ait_scan">';
		submit_button( __( 'Scan now', 'tarkva-ai-translations' ), 'secondary', 'submit', false );
		echo '</form>';
		do_action( 'tarkva_ait_settings_page', $this->plugin );
		echo '</div>';
	}

	/** @param string[] $values */
	private function lines( string $name, string $label, array $values, string $help, string $placeholder = '' ): void {
		echo '<tr><th><label for="tarkva-ait-' . esc_attr( $name ) . '">' . esc_html( $label ) . '</label></th><td><textarea id="tarkva-ait-' . esc_attr( $name ) . '" name="' . esc_attr( $name ) . '" rows="4" class="large-text code" placeholder="' . esc_attr( $placeholder ) . '">' . esc_textarea( implode( "\n", array_map( 'strval', $values ) ) ) . '</textarea><p class="description">' . esc_html( $help ) . '</p></td></tr>';
	}

	private function feed_copies(): void {
		$copies = \TarkvaAit\Compat\ProductFeeds\FeedCopies::class;
		$lines  = (array) get_option( $copies::OPTION, array() );
		if ( ! $lines ) {
			return;
		}
		$state = $copies::state();
		echo '<tr><th>' . esc_html__( 'Translated feed addresses', 'tarkva-ai-translations' ) . '</th><td>';
		foreach ( $lines as $line ) {
			$parts = preg_split( '/\s+/', trim( (string) $line ), 2 ) ?: array();
			if ( isset( $parts[1] ) ) {
				$address = $copies::address( $parts[0], $parts[1] );
				$status  = (string) ( $state[ $address ]['status'] ?? '' );
				echo '<code>' . esc_html( $address ) . '</code> ' . ( '' === $status ? esc_html__( 'being made', 'tarkva-ai-translations' ) : ( 'ok' === $status ? '' : ( 'empty' === $status ? esc_html__( 'no products found in this file', 'tarkva-ai-translations' ) : esc_html__( 'could not be made: check the address of the feed', 'tarkva-ai-translations' ) ) ) ) . '<br>';
			}
		}
		echo '</td></tr>';
	}

	public function save(): void {
		check_admin_referer( 'tarkva_ait_save_settings' );
		AdminModule::allowed();
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce and capability checked by AdminModule::check() above
		$lines = static fn( string $k ) => array_values( array_filter( array_map( 'sanitize_text_field', preg_split( '/\R/', sanitize_textarea_field( wp_unslash( $_POST[ $k ] ?? '' ) ) ) ?: array() ) ) );
		update_option( GettextLayer::OPTION_EXCLUDED, $lines( 'excluded' ) );
		update_option( GettextLayer::OPTION_SOURCE_DOMAINS, $lines( 'source_domains' ) );
		$kept = \TarkvaAit\Store\Exclusions::class;
		foreach ( array( 'kept_post_types' => $kept::POST_TYPES, 'kept_taxonomies' => $kept::TAXONOMIES, 'kept_elements' => $kept::ELEMENTS, 'kept_elements_auto' => $kept::ELEMENTS_AUTO, 'kept_paths' => $kept::PATHS, 'only_paths' => $kept::ONLY_PATHS ) as $field => $option ) {
			update_option( $option, $lines( $field ) );
		}
		$texts = preg_split( '/\R/', sanitize_textarea_field( wp_unslash( $_POST['kept_texts'] ?? '' ) ) );
		update_option( $kept::TEXTS, array_values( array_filter( array_map( 'trim', $texts ?: array() ), static fn( string $t ): bool => '' !== $t ) ) );
		update_option( PageCapture::OPTION, empty( $_POST['page_capture'] ) ? '0' : '1' );
		if ( class_exists( 'WooCommerce' ) ) {
			update_option( \TarkvaAit\Compat\WooCommerce\WooCommerceModule::OPTION_EMAILS, empty( $_POST['translate_emails'] ) ? '0' : '1' );
			update_option( \TarkvaAit\Compat\ProductFeeds\FeedCopies::OPTION, array_values( array_filter( array_map( 'trim', preg_split( '/\R/', sanitize_textarea_field( wp_unslash( $_POST['feed_copies'] ?? '' ) ) ) ?: array() ) ) ) );
		}
		if ( function_exists( 'WPO_WCPDF' ) ) {
			update_option( \TarkvaAit\Compat\PdfInvoices\PdfInvoicesModule::OPTION_TRANSLATE, empty( $_POST['translate_invoices'] ) ? '0' : '1' );
		}
		$media = \TarkvaAit\Store\FieldRegistry::media_enabled();
		update_option( \TarkvaAit\Store\FieldRegistry::OPTION_MEDIA, empty( $_POST['translate_media'] ) ? '0' : '1' );
		if ( $media && empty( $_POST['translate_media'] ) ) {
			\TarkvaAit\Store\FieldRegistry::drop_media_jobs();
		} elseif ( ! $media && ! empty( $_POST['translate_media'] ) && ! wp_next_scheduled( \TarkvaAit\Data\SyncJob::HOOK ) ) {
			wp_schedule_single_event( time(), \TarkvaAit\Data\SyncJob::HOOK );
		}
		update_option( \TarkvaAit\Core\Speed::OPTION, max( 1, min( 4, absint( $_POST['speed'] ?? \TarkvaAit\Core\Speed::DEFAULT ) ) ) );
		if ( ! empty( $_POST['cache_purge_shown'] ) ) {
			update_option( \TarkvaAit\Compat\Cache\CachePurgeModule::OPTION, empty( $_POST['cache_purge'] ) ? '0' : '1' );
		}
		update_option( Lifecycle::OPTION_DELETE_DATA, ! empty( $_POST['delete_data'] ) );
		// phpcs:enable
		do_action( 'tarkva_ait_settings_saved' );
		AdminModule::back( 'tarkva-ait-settings', __( 'Settings saved.', 'tarkva-ai-translations' ) );
	}

	public function scan(): void {
		check_admin_referer( 'tarkva_ait_scan' );
		AdminModule::allowed();
		if ( wp_next_scheduled( \TarkvaAit\Data\SyncJob::HOOK ) ) {
			AdminModule::back( 'tarkva-ait-settings', __( 'A scan is already waiting to run.', 'tarkva-ai-translations' ), 'info' );
		}
		wp_schedule_single_event( time(), \TarkvaAit\Data\SyncJob::HOOK );
		AdminModule::back( 'tarkva-ait-settings', __( 'Scan started. It runs in the background.', 'tarkva-ai-translations' ) );
	}
}
