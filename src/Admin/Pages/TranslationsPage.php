<?php

namespace TarkvaAit\Admin\Pages;

use TarkvaAit\Admin\AdminModule;
use TarkvaAit\Admin\TranslationsTable;
use TarkvaAit\Admin\Ui;
use TarkvaAit\Gettext\Overrides;
use TarkvaAit\Plugin;

defined( 'ABSPATH' ) || exit;

final class TranslationsPage {

	public function __construct( private readonly Plugin $plugin ) {}

	public function title(): string {
		return __( 'Translations', 'tarkva-ai-translations' );
	}

	public function register_actions(): void {
		add_action( 'admin_post_tarkva_ait_override_save', array( $this, 'save_override' ) );
		add_action( 'admin_post_tarkva_ait_override_remove', array( $this, 'remove_override' ) );
	}

	private function replacements(): void {
		$reg       = $this->plugin->registry();
		$overrides = ( new Overrides( $this->plugin ) )->all();
		$open      = ! empty( $_GET['replace'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display state only
		$per_page  = 50;
		$pages     = max( 1, (int) ceil( count( $overrides ) / $per_page ) );
		$current   = min( $pages, max( 1, intval( $_GET['opage'] ?? 1 ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display state only
		$shown     = array_slice( $overrides, ( $current - 1 ) * $per_page, $per_page );
		/* translators: %s: number of changed texts */
		$count = $overrides ? ' <span class="description">' . esc_html( sprintf( _n( '%s change', '%s changes', count( $overrides ), 'tarkva-ai-translations' ), number_format_i18n( count( $overrides ) ) ) ) . '</span>' : '';
		printf( '<details class="tarkva-ait-card" id="tarkva-ait-replace"%s><summary><h2>%s%s</h2></summary>', $open ? ' open' : '', esc_html__( 'Change a theme or plugin text', 'tarkva-ai-translations' ), wp_kses_post( $count ) );
		echo '<p>' . esc_html__( 'Replace a button, label or message from your theme or plugins in any language, your default language included. Type the text as it appears on your site.', 'tarkva-ai-translations' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="tarkva-ait-actions">';
		wp_nonce_field( 'tarkva_ait_override_save' );
		echo '<input type="hidden" name="action" value="tarkva_ait_override_save"><select name="lang" aria-label="' . esc_attr__( 'Language', 'tarkva-ai-translations' ) . '">';
		foreach ( $reg->all() as $l ) {
			printf( '<option value="%d">%s</option>', (int) $l->id, esc_html( $l->name ) );
		}
		echo '</select> <input name="shown" class="regular-text" required placeholder="' . esc_attr__( 'Current text', 'tarkva-ai-translations' ) . '" aria-label="' . esc_attr__( 'Current text', 'tarkva-ai-translations' ) . '"> → <input name="new" class="regular-text" required placeholder="' . esc_attr__( 'New text', 'tarkva-ai-translations' ) . '" aria-label="' . esc_attr__( 'New text', 'tarkva-ai-translations' ) . '"> ';
		submit_button( __( 'Replace', 'tarkva-ai-translations' ), 'primary', 'submit', false );
		echo '</form>';
		if ( $overrides ) {
			echo '<table class="widefat striped" style="margin-top:12px"><thead><tr><th>' . esc_html__( 'Language', 'tarkva-ai-translations' ) . '</th><th>' . esc_html__( 'Original', 'tarkva-ai-translations' ) . '</th><th>' . esc_html__( 'New text', 'tarkva-ai-translations' ) . '</th><th>' . esc_html__( 'Text domain', 'tarkva-ai-translations' ) . '</th><th></th></tr></thead><tbody>';
			foreach ( $shown as $o ) {
				$l = $reg->by_id( (int) $o->lang_id );
				echo '<tr><td>' . esc_html( $l ? $l->name : (string) $o->lang_id ) . '</td><td>' . esc_html( (string) $o->msgid ) . '</td><td>' . esc_html( (string) $o->text ) . '</td><td><code>' . esc_html( '' === (string) $o->domain ? __( 'any', 'tarkva-ai-translations' ) : (string) $o->domain ) . '</code></td><td>';
				echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
				wp_nonce_field( 'tarkva_ait_override_remove' );
				echo '<input type="hidden" name="action" value="tarkva_ait_override_remove"><input type="hidden" name="source" value="' . (int) $o->source_id . '"><input type="hidden" name="lang" value="' . (int) $o->lang_id . '">';
				submit_button( __( 'Remove', 'tarkva-ai-translations' ), 'small', 'submit', false );
				echo '</form></td></tr>';
			}
			echo '</tbody></table>';
			if ( $pages > 1 ) {
				echo '<div class="tablenav"><div class="tablenav-pages">' . wp_kses_post(
					(string) paginate_links(
						array(
							'base'    => add_query_arg( array( 'opage' => '%#%', 'replace' => 1 ) ) . '#tarkva-ait-replace',
							'format'  => '',
							'current' => $current,
							'total'   => $pages,
						)
					)
				) . '</div></div>';
			}
		}
		echo '</details>';
	}

	public function save_override(): void {
		check_admin_referer( 'tarkva_ait_override_save' );
		AdminModule::allowed();
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked above
		$lang  = $this->plugin->registry()->by_id( intval( $_POST['lang'] ?? 0 ) );
		$shown = sanitize_text_field( wp_unslash( $_POST['shown'] ?? '' ) );
		$new   = sanitize_text_field( wp_unslash( $_POST['new'] ?? '' ) );
		// phpcs:enable
		if ( ! $lang ) {
			AdminModule::back( 'tarkva-ait-translations', __( 'Choose a language.', 'tarkva-ai-translations' ), 'error', array( 'replace' => 1 ) );
		}
		$overrides = new Overrides( $this->plugin );
		$found     = count( $overrides->find( $shown, $lang ) );
		$n         = $overrides->set( $lang, $shown, $new );
		if ( ! $n ) {
			AdminModule::back( 'tarkva-ait-translations', __( 'Enter both texts.', 'tarkva-ai-translations' ), 'error', array( 'replace' => 1 ) );
		}
		AdminModule::back(
			'tarkva-ait-translations',
			$found
				/* translators: %d: number of places */
				? sprintf( _n( 'Replaced in %d place.', 'Replaced in %d places.', $n, 'tarkva-ai-translations' ), $n )
				: __( 'Not found in the language files. It will be replaced wherever this exact text appears.', 'tarkva-ai-translations' ),
			$found ? 'success' : 'warning',
			array( 'replace' => 1 )
		);
	}

	public function remove_override(): void {
		check_admin_referer( 'tarkva_ait_override_remove' );
		AdminModule::allowed();
		( new Overrides( $this->plugin ) )->remove( intval( $_POST['source'] ?? 0 ), intval( $_POST['lang'] ?? 0 ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce and capability checked by AdminModule::check() above
		AdminModule::back( 'tarkva-ait-translations', __( 'Removed.', 'tarkva-ai-translations' ), 'success', array( 'replace' => 1 ) );
	}

	public function render(): void {
		$reg     = $this->plugin->registry();
		$targets = $reg->targets();
		Ui::page_open( __( 'Translations', 'tarkva-ai-translations' ) );
		AdminModule::notice();
		if ( ! $reg->source() || ! $targets ) {
			/* translators: %s: URL of the Languages screen */
			echo '<p>' . wp_kses( sprintf( __( '<a href="%s">Add a language</a> to translate into first.', 'tarkva-ai-translations' ), esc_url( admin_url( 'admin.php?page=' . AdminModule::SLUG ) ) ), array( 'a' => array( 'href' => true ) ) ) . '</p></div>';
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only filters
		$filters = array(
			'langs'       => array_values( $targets ),
			'status'      => sanitize_key( wp_unslash( $_GET['status'] ?? '' ) ),
			'kind'        => sanitize_key( wp_unslash( $_GET['kind'] ?? '' ) ),
			's'           => sanitize_text_field( wp_unslash( $_GET['s'] ?? '' ) ),
			'object_type' => sanitize_key( wp_unslash( $_GET['object_type'] ?? '' ) ),
			'object_id'   => intval( $_GET['object_id'] ?? 0 ),
		);
		// phpcs:enable

		$table = new TranslationsTable( $filters );
		$table->prepare_items();
		echo '<div class="tarkva-ait-card tarkva-ait-texts"><h2>' . esc_html__( 'Translations', 'tarkva-ai-translations' );
		/* translators: %s: number of texts */
		echo ' <span class="tarkva-ait-count">' . esc_html( sprintf( _n( '%s text', '%s texts', $table->total(), 'tarkva-ai-translations' ), number_format_i18n( $table->total() ) ) ) . '</span></h2>';
		echo '<p class="tarkva-ait-intro">' . esc_html__( 'Every text found on your site, with its translations. Click a text or "Edit" to change its translations, or use "Translate all languages" to fill in the missing ones.', 'tarkva-ai-translations' ) . '</p>';
		echo '<form method="get" class="tarkva-ait-filters"><input type="hidden" name="page" value="tarkva-ait-translations">';
		if ( $filters['object_id'] ) {
			echo '<input type="hidden" name="object_type" value="' . esc_attr( $filters['object_type'] ) . '"><input type="hidden" name="object_id" value="' . (int) $filters['object_id'] . '">';
			echo '<span class="tarkva-ait-chip">' . esc_html( sprintf( /* translators: 1: object type, 2: id */ __( 'Only %1$s #%2$d', 'tarkva-ai-translations' ), $filters['object_type'], $filters['object_id'] ) ) . ' <a href="' . esc_url( remove_query_arg( array( 'object_type', 'object_id' ) ) ) . '">×</a></span> ';
		}
		echo '<select name="status" aria-label="' . esc_attr__( 'Status', 'tarkva-ai-translations' ) . '">';
		foreach ( array( '' => __( 'All statuses', 'tarkva-ai-translations' ), 'untranslated' => __( 'Untranslated in a language', 'tarkva-ai-translations' ), 'machine' => __( 'Machine', 'tarkva-ai-translations' ), 'human' => __( 'Human', 'tarkva-ai-translations' ), 'locked' => __( 'Locked', 'tarkva-ai-translations' ), 'imported' => __( 'Imported', 'tarkva-ai-translations' ), 'review' => __( 'Needs review', 'tarkva-ai-translations' ) ) as $v => $label ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $v ), selected( $filters['status'], $v, false ), esc_html( $label ) );
		}
		echo '</select> <select name="kind" aria-label="' . esc_attr__( 'Content', 'tarkva-ai-translations' ) . '">';
		foreach ( array( '' => __( 'All content', 'tarkva-ai-translations' ), 'post' => __( 'Posts, pages and products', 'tarkva-ai-translations' ), 'term' => __( 'Categories and tags', 'tarkva-ai-translations' ), 'builder' => __( 'Page builder', 'tarkva-ai-translations' ), 'gettext' => __( 'Theme and plugin texts', 'tarkva-ai-translations' ) ) as $v => $label ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $v ), selected( $filters['kind'], $v, false ), esc_html( $label ) );
		}
		echo '</select> <input type="search" name="s" value="' . esc_attr( $filters['s'] ) . '" placeholder="' . esc_attr__( 'Search original or translation', 'tarkva-ai-translations' ) . '" aria-label="' . esc_attr__( 'Search', 'tarkva-ai-translations' ) . '"> ';
		submit_button( __( 'Filter', 'tarkva-ai-translations' ), 'secondary', '', false );
		if ( '' !== $filters['status'] || '' !== $filters['kind'] || '' !== $filters['s'] ) {
			echo ' <a class="button-link" href="' . esc_url( admin_url( 'admin.php?page=tarkva-ait-translations' ) ) . '">' . esc_html__( 'Clear filters', 'tarkva-ai-translations' ) . '</a>';
		}
		echo '</form>';
		echo '<p class="tarkva-ait-legend"><span class="tarkva-ait-lang-chip is-done">EN</span> ' . esc_html__( 'Translated', 'tarkva-ai-translations' ) . ' <span class="tarkva-ait-lang-chip is-done is-locked">EN</span> ' . esc_html__( 'Locked', 'tarkva-ai-translations' ) . ' <span class="tarkva-ait-lang-chip is-review">EN</span> ' . esc_html__( 'Needs review', 'tarkva-ai-translations' ) . ' <span class="tarkva-ait-lang-chip is-open">EN</span> ' . esc_html__( 'Missing', 'tarkva-ai-translations' ) . '</p>';

		echo '<form method="get"><input type="hidden" name="page" value="tarkva-ait-translations">';
		foreach ( array( 'status', 'kind', 's', 'object_type', 'object_id' ) as $k ) {
			if ( '' !== (string) $filters[ $k ] && 0 !== $filters[ $k ] ) {
				echo '<input type="hidden" name="' . esc_attr( $k ) . '" value="' . esc_attr( (string) $filters[ $k ] ) . '">';
			}
		}
		$table->display();
		echo '</form></div>';
		$this->replacements();
		echo '</div>';
	}
}
