<?php

namespace TarkvaAit\Admin\Pages;

use TarkvaAit\Admin\AdminModule;
use TarkvaAit\Admin\Ui;
use TarkvaAit\Plugin;
use TarkvaAit\Store\Schema;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- plugin-owned tables (Schema::table()); values always go through $wpdb->prepare().

final class GlossaryPage {

	public function __construct( private readonly Plugin $plugin ) {}

	public function register_actions(): void {
		add_action( 'admin_post_tarkva_ait_glossary_add', array( $this, 'add' ) );
		add_action( 'admin_post_tarkva_ait_glossary_delete', array( $this, 'delete' ) );
	}

	public function content(): void {
		$reg    = $this->plugin->registry();
		$source = $reg->source();
		if ( ! $source ) {
			echo '<p>' . esc_html__( 'Add your default language first.', 'tarkva-ai-translations' ) . '</p>';
			return;
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'tarkva_ait_glossary_add' );
		echo '<input type="hidden" name="action" value="tarkva_ait_glossary_add">';
		Ui::card_open( __( 'Add to the glossary', 'tarkva-ai-translations' ) );
		echo '<p>' . esc_html__( 'Words the translation must treat the same way every time, such as brand names or your own product terms.', 'tarkva-ai-translations' ) . '</p>';
		/* translators: %s: main language */
		Ui::row_open( sprintf( __( 'Word or name in %s', 'tarkva-ai-translations' ), $source->name ), 'tarkva-ait-term' );
		echo '<input id="tarkva-ait-term" name="term" class="regular-text" required>';
		Ui::row_close();
		Ui::row_open( __( 'In other languages', 'tarkva-ai-translations' ) );
		echo '<div class="tarkva-ait-choices"><label><input type="radio" name="mode" value="keep" checked data-tarkva-ait-hide="tarkva-ait-gloss-fixed"> ' . esc_html__( 'Keep it unchanged', 'tarkva-ai-translations' ) . '</label>';
		echo '<label><input type="radio" name="mode" value="fixed" data-tarkva-ait-show="tarkva-ait-gloss-fixed"> ' . esc_html__( 'Always translate it as…', 'tarkva-ai-translations' ) . '</label></div>';
		echo '<div id="tarkva-ait-gloss-fixed" hidden><div class="tarkva-ait-gloss-langs">';
		foreach ( $reg->targets() as $t ) {
			printf( '<div><label for="tarkva-ait-term-%1$s">%2$s</label><input type="text" id="tarkva-ait-term-%1$s" name="targets[%1$s]" dir="%3$s"></div>', esc_attr( $t->locale ), esc_html( $t->name ), esc_attr( $t->rtl ? 'rtl' : 'ltr' ) );
		}
		echo '</div><p class="description">' . esc_html__( 'Leave a language empty to let the AI choose the wording there.', 'tarkva-ai-translations' ) . '</p></div>';
		Ui::row_close();
		Ui::row_open( __( 'Note', 'tarkva-ai-translations' ), 'tarkva-ait-term-note' );
		echo '<input id="tarkva-ait-term-note" name="note" class="regular-text" placeholder="' . esc_attr__( 'Optional, e.g. product name', 'tarkva-ai-translations' ) . '">';
		Ui::row_close( __( 'Also sent to the AI, as a hint.', 'tarkva-ai-translations' ) );
		echo '<div class="tarkva-ait-actions">';
		submit_button( __( 'Add to the glossary', 'tarkva-ai-translations' ), 'primary', 'submit', false );
		echo '</div>';
		Ui::card_close();
		echo '</form>';

		$rows = $this->plugin->get( 'glossary' )->all( $source->id );
		Ui::card_open( __( 'Glossary', 'tarkva-ai-translations' ) );
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html( $source->name ) . '</th><th>' . esc_html__( 'In other languages', 'tarkva-ai-translations' ) . '</th><th>' . esc_html__( 'Note', 'tarkva-ai-translations' ) . '</th><th></th></tr></thead><tbody>';
		foreach ( $rows as $r ) {
			$names = array();
			foreach ( (array) $r->targets as $locale => $text ) {
				$l       = $reg->by_locale( (string) $locale );
				$names[] = ( $l ? $l->name : (string) $locale ) . ': ' . (string) $text;
			}
			$how = (int) $r->dnt ? __( 'Kept unchanged', 'tarkva-ai-translations' ) : implode( ' · ', $names );
			echo '<tr><td><strong>' . esc_html( (string) $r->term ) . '</strong></td><td>' . esc_html( $how ) . '</td><td>' . esc_html( (string) $r->note ) . '</td><td>';
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			wp_nonce_field( 'tarkva_ait_glossary_delete' );
			echo '<input type="hidden" name="action" value="tarkva_ait_glossary_delete"><input type="hidden" name="id" value="' . (int) $r->id . '">';
			submit_button( __( 'Delete', 'tarkva-ai-translations' ), 'small delete', 'submit', false );
			echo '</form></td></tr>';
		}
		if ( ! $rows ) {
			echo '<tr><td colspan="4">' . esc_html__( 'Nothing in the glossary yet.', 'tarkva-ai-translations' ) . '</td></tr>';
		}
		echo '</tbody></table>';
		Ui::card_close();
	}

	public function add(): void {
		check_admin_referer( 'tarkva_ait_glossary_add' );
		AdminModule::allowed();
		$source = $this->plugin->registry()->source();
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce and capability checked by AdminModule::check() above
		$term = sanitize_text_field( wp_unslash( $_POST['term'] ?? '' ) );
		if ( ! $source || '' === $term ) {
			AdminModule::back( EnginesPage::SLUG, __( 'Enter a word or name.', 'tarkva-ai-translations' ), 'error', array( 'tab' => 'glossary' ) );
		}
		$keep    = 'fixed' !== sanitize_key( wp_unslash( $_POST['mode'] ?? 'keep' ) );
		$targets = $keep ? array() : array_filter( array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['targets'] ?? array() ) ) );
		if ( ! $keep && ! $targets ) {
			AdminModule::back( EnginesPage::SLUG, __( 'Enter the translation for at least one language, or choose "Keep it unchanged".', 'tarkva-ai-translations' ), 'error', array( 'tab' => 'glossary' ) );
		}
		$glossary = $this->plugin->get( 'glossary' );
		$known    = array_map( 'mb_strtolower', array_column( $glossary->all( $source->id ), 'term' ) );
		if ( ! in_array( mb_strtolower( $term ), $known, true ) ) {
			$glossary->add( $source->id, $term, $keep, $targets, sanitize_text_field( wp_unslash( $_POST['note'] ?? '' ) ) );
		}
		// phpcs:enable
		if ( $keep ) {
			wp_schedule_single_event( time(), \TarkvaAit\Pipeline\Glossary::KEEP_HOOK, array( $term ) );
			spawn_cron();
			AdminModule::back( EnginesPage::SLUG, __( 'Added to the glossary. Existing translations are being updated in the background.', 'tarkva-ai-translations' ), 'success', array( 'tab' => 'glossary' ) );
		}
		AdminModule::back( EnginesPage::SLUG, __( 'Added to the glossary.', 'tarkva-ai-translations' ), 'success', array( 'tab' => 'glossary' ) );
	}

	public function delete(): void {
		check_admin_referer( 'tarkva_ait_glossary_delete' );
		AdminModule::allowed();
		global $wpdb;
		$wpdb->delete( Schema::table( 'glossary' ), array( 'id' => intval( $_POST['id'] ?? 0 ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.DB.DirectDatabaseQuery -- nonce checked in AdminModule::check(); plugin-owned table.
		AdminModule::back( EnginesPage::SLUG, __( 'Removed from the glossary.', 'tarkva-ai-translations' ), 'success', array( 'tab' => 'glossary' ) );
	}
}
