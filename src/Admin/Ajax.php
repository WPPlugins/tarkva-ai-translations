<?php

namespace TarkvaAit\Admin;

use TarkvaAit\Plugin;
use TarkvaAit\Store\Status;

defined( 'ABSPATH' ) || exit;

final class Ajax {

	public function __construct( private readonly Plugin $plugin ) {}

	public function translate_now(): void {
		check_ajax_referer( 'tarkva_ait_admin', 'nonce' );
		if ( ! current_user_can( AdminModule::CAP ) ) {
			wp_send_json_error( array( 'message' => 'forbidden' ), 403 );
		}
		$source_id = absint( $_POST['source'] ?? 0 );
		$lang      = $this->plugin->registry()->by_id( absint( $_POST['lang'] ?? 0 ) );
		$store     = $this->plugin->get( 'text_store' );
		if ( ! $lang || $lang->is_source() || ! $store->source( $source_id ) ) {
			wp_send_json_error( array( 'message' => 'bad request' ), 400 );
		}
		$stats = $this->plugin->get( 'worker' )->translate_now( $source_id, $lang->id );
		$row   = $store->translation( $source_id, $lang->id );
		if ( ! $stats['translated'] || ! $row ) {
			global $wpdb;
			$error = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT last_error FROM %i WHERE source_id = %d AND lang_id = %d ORDER BY updated_at DESC LIMIT 1', \TarkvaAit\Store\Schema::table( 'queue' ), $source_id, $lang->id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- plugin-owned queue table, read once per click
			$why   = $stats['deferred'] ? __( 'Daily or monthly word limit reached.', 'tarkva-ai-translations' ) : ( '' !== $error ? $error : __( 'No engine is set up, or the engine returned no usable translation.', 'tarkva-ai-translations' ) );
			wp_send_json_error( array( 'message' => esc_html( $why ) ) );
		}
		wp_send_json_success( array( 'text' => \TarkvaAit\Store\Kses::script( (string) $row->text, (string) ( $store->source( $source_id )->text ?? '' ) ), 'status' => esc_html( \TarkvaAit\Store\Status::label( (int) $row->status ) . ' · ' . implode( ', ', array_keys( (array) $stats['engines'] ) ) ) ) );
	}

	public function save_translation(): void {
		check_ajax_referer( 'tarkva_ait_admin', 'nonce' );
		if ( ! current_user_can( AdminModule::CAP ) ) {
			wp_send_json_error( array( 'message' => 'forbidden' ), 403 );
		}
		$source_id = absint( $_POST['source'] ?? 0 );
		$lang      = $this->plugin->registry()->by_id( absint( $_POST['lang'] ?? 0 ) );
		$lock      = ! empty( $_POST['lock'] );
		$store  = $this->plugin->get( 'text_store' );
		$source = $store->source( $source_id );
		if ( ! $lang || ! $source || $lang->is_source() ) {
			wp_send_json_error( array( 'message' => 'bad request' ), 400 );
		}
		$has_markup = \TarkvaAit\Store\Text::FORMAT_HTML === (int) $source->format || \TarkvaAit\Store\Text::FORMAT_HTML === \TarkvaAit\Store\Text::format_of( (string) $source->text );
		$text       = $has_markup
			? trim( str_replace( '&amp;', '&', wp_kses( wp_unslash( $_POST['text'] ?? '' ), \TarkvaAit\Store\Kses::allowed( (string) $source->text ) ) ) )
			: sanitize_textarea_field( wp_unslash( $_POST['text'] ?? '' ) );
		if ( '' === trim( $text ) ) {
			$store->delete_translation( $source_id, $lang->id );
			wp_send_json_success( array( 'deleted' => true, 'status' => esc_html__( 'Untranslated', 'tarkva-ai-translations' ) ) );
		}
		if ( ! \TarkvaAit\Store\Text::printf_safe( (string) $source->text, $text ) ) {
			/* translators: %s and %% are not filled in: they are shown as the codes the person must keep. */
			wp_send_json_error( array( 'message' => esc_html__( 'Nothing saved: keep the codes such as %s exactly as in the original, and write a percent sign as %%.', 'tarkva-ai-translations' ) ) );
		}
		$store->save_translation( $source_id, $lang->id, $text, $lock ? Status::LOCKED : Status::HUMAN, 'manual' );
		$this->plugin->get( 'queue' )->close_text( $source_id, $lang->id );
		wp_send_json_success( array( 'status' => esc_html( Status::label( $lock ? Status::LOCKED : Status::HUMAN ) ) ) );
	}

}
