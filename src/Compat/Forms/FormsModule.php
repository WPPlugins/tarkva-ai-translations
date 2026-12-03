<?php

namespace TarkvaAit\Compat\Forms;

use TarkvaAit\Core\Module;
use TarkvaAit\Plugin;

defined( 'ABSPATH' ) || exit;

final class FormsModule implements Module {

	private Plugin $plugin;

	public function register( Plugin $plugin ): void {
		$this->plugin = $plugin;
		if ( $plugin->registry()->is_configured() ) {
			add_action( 'plugins_loaded', array( $this, 'init' ), 20 );
		}
	}

	public function init(): void {
		if ( defined( 'WPCF7_VERSION' ) ) {
			add_filter( 'wpcf7_form_elements', fn( mixed $html ): mixed => $this->translate( $this->cf7_messages( $html ), 'form:cf7' ) );
			add_filter( 'wpcf7_display_message', fn( mixed $message, mixed $status = '' ): mixed => $this->translate( $message, 'form:cf7', self::cf7_message_as_written( $message, $status ) ), 10, 2 );
		}
		if ( defined( 'WPFORMS_VERSION' ) ) {
			add_action( 'wpforms_frontend_output_before', array( $this, 'wpforms_confirmations' ), 0, 1 );
			add_filter( 'do_shortcode_tag', array( $this, 'wpforms_shortcode' ), 20, 2 );
			add_filter( 'render_block', array( $this, 'wpforms_block' ), 20, 2 );
			add_filter( 'wpforms_frontend_confirmation_message', fn( mixed $message, mixed $form_data = array() ): mixed => $this->translate( $message, 'form:wpforms', self::wpforms_confirmation_fixed( $form_data ) ), 20, 2 );
		}
	}

	private static function cf7_message_as_written( mixed $message, mixed $status ): bool {
		$form = class_exists( 'WPCF7_ContactForm' ) ? \WPCF7_ContactForm::get_current() : null;
		return $form && $message === $form->message( (string) $status, false );
	}

	private static function wpforms_confirmation_fixed( mixed $form_data ): bool {
		$all = (array) ( ( (array) $form_data )['settings']['confirmations'] ?? array() );
		foreach ( $all as $confirmation ) {
			if ( str_contains( (string) ( $confirmation['message'] ?? '' ), '{' ) ) {
				return false;
			}
		}
		return (bool) $all;
	}

	private function translate( mixed $html, string $region, ?bool $record = null ): mixed {
		$lang = $this->plugin->context()->current();
		if ( ! is_string( $html ) || '' === $html || ! $lang || $lang->is_source() ) {
			return $html;
		}
		return $this->plugin->get( 'html_fallback' )->translate( $html, $region, $record );
	}

	private function cf7_messages( mixed $html ): mixed {
		$form = class_exists( 'WPCF7_ContactForm' ) ? \WPCF7_ContactForm::get_current() : null;
		if ( ! $form ) {
			return $html;
		}
		$keys    = array( 'mail_sent_ok', 'mail_sent_ng', 'validation_error', 'spam', 'invalid_required' );
		$by_type = array( 'email' => 'invalid_email', 'url' => 'invalid_url', 'tel' => 'invalid_tel', 'number' => 'invalid_number', 'range' => 'invalid_number', 'date' => 'invalid_date', 'acceptance' => 'accept_terms', 'quiz' => 'quiz_answer_not_correct' );
		foreach ( (array) $form->scan_form_tags() as $tag ) {
			$type = is_object( $tag ) ? (string) ( $tag->basetype ?? '' ) : '';
			if ( isset( $by_type[ $type ] ) ) {
				$keys[] = $by_type[ $type ];
			}
		}
		$messages = (array) $form->prop( 'messages' );
		foreach ( array_unique( $keys ) as $key ) {
			$message = $messages[ $key ] ?? '';
			if ( is_string( $message ) && '' !== trim( $message ) ) {
				$this->translate( $message, 'form:cf7', true );
			}
		}
		return $html;
	}

	public function wpforms_confirmations( mixed $form_data = array() ): void {
		$lang = $this->plugin->context()->current();
		if ( ! $lang || $lang->is_source() ) {
			return;
		}
		if ( self::wpforms_confirmation_fixed( $form_data ) ) {
			foreach ( (array) ( ( (array) $form_data )['settings']['confirmations'] ?? array() ) as $confirmation ) {
				$message = (string) ( $confirmation['message'] ?? '' );
				if ( '' !== trim( $message ) ) {
					$this->translate( $message, 'form:wpforms', true );
				}
			}
		}
	}

	public function wpforms_shortcode( mixed $output, mixed $tag = '' ): mixed {
		return 'wpforms' === $tag ? $this->wpforms_html( $output ) : $output;
	}

	public function wpforms_block( mixed $html, mixed $block = array() ): mixed {
		return is_array( $block ) && 'wpforms/form-selector' === ( $block['blockName'] ?? '' ) ? $this->wpforms_html( $html ) : $html;
	}

	private function wpforms_html( mixed $html ): mixed {
		$lang = $this->plugin->context()->current();
		if ( ! is_string( $html ) || '' === $html || ! $lang || $lang->is_source() ) {
			return $html;
		}
		return $this->button_texts( (string) $this->translate( $html, 'form:wpforms' ) );
	}

	private function button_texts( string $html ): string {
		return (string) preg_replace_callback(
			'/(\sdata-(?:alt-text|submit-text)=")([^"]*)(")/',
			fn( array $m ): string => $m[1] . esc_attr( (string) $this->translate( html_entity_decode( $m[2], ENT_QUOTES, 'UTF-8' ), 'form:wpforms' ) ) . $m[3],
			$html
		);
	}
}
