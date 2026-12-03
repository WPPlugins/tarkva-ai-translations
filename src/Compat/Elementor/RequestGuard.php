<?php

namespace TarkvaAit\Compat\Elementor;

use TarkvaAit\Language\Context;
use TarkvaAit\Language\Language;

defined( 'ABSPATH' ) || exit;

final class RequestGuard {
	private int $saving = 0;

	private ?bool $request_ok = null;

	public function __construct( private readonly Context $context ) {}

	public function begin_save(): void {
		++$this->saving;
	}

	public function end_save(): void {
		$this->saving = max( 0, $this->saving - 1 );
	}

	public function is_saving(): bool {
		return $this->saving > 0;
	}

	public function render_language(): ?Language {
		if ( $this->saving > 0 ) {
			return null;
		}
		$lang = $this->context->current();
		if ( ! $lang || $lang->is_source() ) {
			return null;
		}
		$this->request_ok ??= $this->request_allows();
		if ( ! $this->request_ok ) {
			return $this->explicitly_switched( $lang ) && ! wp_doing_cron() ? $lang : null;
		}
		return $lang;
	}

	private function explicitly_switched( Language $lang ): bool {
		return defined( 'WP_CLI' ) && WP_CLI && $lang !== $this->context->request_language();
	}

	// phpcs:disable WordPress.Security.NonceVerification -- read-only request classification.
	private function request_allows(): bool {
		if ( wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return false;
		}
		if ( wp_doing_ajax() ) {
			$action = isset( $_REQUEST['action'] ) && is_string( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : '';
			if ( '' === $action || str_starts_with( $action, 'elementor' ) || 'heartbeat' === $action ) {
				return false;
			}
		} elseif ( is_admin() ) {
			return false;
		}
		if ( $this->is_rest() ) {
			$method = \TarkvaAit\Core\Request::method( 'GET' );
			if ( ! in_array( $method, array( 'GET', 'HEAD' ), true ) || str_contains( $this->rest_route(), '/elementor' ) ) {
				return false;
			}
		}
		if ( isset( $_GET['elementor-preview'] ) || isset( $_GET['elementor_preview'] ) || ( isset( $_GET['action'] ) && 'elementor' === sanitize_key( wp_unslash( $_GET['action'] ) ) ) ) {
			return false;
		}
		if ( isset( $_GET['preview'] ) || isset( $_GET['preview_id'] ) || isset( $_GET['preview_nonce'] ) ) {
			return false;
		}
		return true;
	}

	private function is_rest(): bool {
		if ( function_exists( 'wp_is_serving_rest_request' ) && wp_is_serving_rest_request() ) {
			return true;
		}
		return ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || isset( $_GET['rest_route'] ) || str_contains( $this->request_uri(), '/' . rest_get_url_prefix() . '/' );
	}

	private function rest_route(): string {
		if ( isset( $_GET['rest_route'] ) && is_string( $_GET['rest_route'] ) ) {
			return sanitize_text_field( wp_unslash( $_GET['rest_route'] ) );
		}
		return $this->request_uri();
	}
	// phpcs:enable

	private function request_uri(): string {
		return \TarkvaAit\Core\Request::uri();
	}
}
