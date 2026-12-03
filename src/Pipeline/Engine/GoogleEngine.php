<?php

namespace TarkvaAit\Pipeline\Engine;

use TarkvaAit\Language\Catalog;
use TarkvaAit\Pipeline\Placeholders;
use TarkvaAit\Pipeline\TranslationRequest;
use TarkvaAit\Pipeline\TranslationResult;

defined( 'ABSPATH' ) || exit;

final class GoogleEngine implements EngineAdapter {

	public const TIMEOUT          = 120;
	public const MAX_TEXTS        = 128;
	public const DEFAULT_ENDPOINT = 'https://translation.googleapis.com/language/translate/v2';

	public function id(): string {
		return 'google';
	}

	public function label(): string {
		return 'Google Translate';
	}

	public function is_configured(): bool {
		return '' !== $this->setting( 'api_key' );
	}

	public function supports( string $source_locale, string $target_locale ): bool {
		return '' !== self::code( $source_locale ) && '' !== self::code( $target_locale ) && self::code( $source_locale ) !== self::code( $target_locale );
	}

	public function max_batch_chars(): int {
		return 30000;
	}

	public function estimate_cost_micros( int $chars ): int {
		return (int) round( max( 0, $chars ) * $this->price_per_char() );
	}

	public function translate( TranslationRequest $request ): TranslationResult {
		$result = new TranslationResult( model: 'google-nmt' );
		if ( ! $request->segments ) {
			return $result;
		}
		if ( ! $this->is_configured() ) {
			return TranslationResult::failure( 'Google Cloud Translation is not configured.' );
		}

		$url   = defined( 'TARKVA_AIT_GOOGLE_ENDPOINT' ) ? (string) TARKVA_AIT_GOOGLE_ENDPOINT : self::DEFAULT_ENDPOINT;
		$key   = $this->setting( 'api_key' );
		$chars = 0;

		foreach ( array_chunk( $request->segments, self::MAX_TEXTS ) as $chunk ) {
			$body = array(
				'q'      => array_map( static fn( $s ): string => Placeholders::to_markup( $s->text, true ), $chunk ),
				'source' => self::code( $request->source_locale ),
				'target' => self::code( $request->target_locale ),
				'format' => 'html',
			);
			$model = $this->setting( 'model' );
			if ( '' !== $model ) {
				$body['model'] = $model;
			}

			$res = $this->post( $url, $key, $body );
			$result->raw .= $res['raw'];
			if ( '' !== $res['error'] ) {
				foreach ( $chunk as $s ) {
					$result->errors[ $s->id ] = $res['error'];
				}
				if ( ! empty( $res['unavailable'] ) ) {
					$result->unavailable = true;
					$result->retry_after = (int) $res['retry_after'];
					break;
				}
				continue;
			}
			$translations = is_array( $res['data']['data']['translations'] ?? null ) ? array_values( $res['data']['data']['translations'] ) : array();
			foreach ( $chunk as $i => $s ) {
				$t = $translations[ $i ] ?? null;
				if ( ! is_array( $t ) || ! is_string( $t['translatedText'] ?? null ) ) {
					$result->errors[ $s->id ] = 'Google: no translation returned.';
					continue;
				}
				$result->texts[ $s->id ] = Placeholders::from_markup( $t['translatedText'] );
				$chars                  += mb_strlen( $body['q'][ $i ] );
			}
		}

		$result->cost_micros = (int) round( $chars * $this->price_per_char() );
		if ( ! $result->texts && $result->errors ) {
			$result->errors['*'] = (string) reset( $result->errors );
		}
		return $result;
	}

	public function settings_schema(): array {
		return array(
			'api_key'         => array(
				'label' => __( 'API key', 'tarkva-ai-translations' ),
				'type'  => 'password',
				'help'  => __( 'A Google Cloud key with the Cloud Translation API enabled.', 'tarkva-ai-translations' ),
			),
		);
	}

	public static function code( string $locale ): string {
		$all  = Catalog::all();
		$base = (string) preg_replace( '/_(formal|informal|ao90)$/i', '', $locale );
		foreach ( array( $locale, $base ) as $l ) {
			if ( isset( $all[ $l ]['google'] ) && is_string( $all[ $l ]['google'] ) && '' !== $all[ $l ]['google'] ) {
				return $all[ $l ]['google'];
			}
		}
		return strtolower( Catalog::get( $locale )['iso'] );
	}

	private function setting( string $key ): string {
		$v = EngineSettings::get( $this->id(), $key, '' );
		return is_scalar( $v ) ? trim( (string) $v ) : '';
	}

	private function price_per_char(): float {
		return max( 0.0, (float) str_replace( ',', '.', $this->setting( 'price_per_mchar' ) ) );
	}

	/**
	 * @param array<string, mixed> $body
	 * @return array{data: array<mixed>, error: string, raw: string, unavailable?: bool, retry_after?: int}
	 */
	private function post( string $url, string $key, array $body ): array {
		$response = wp_remote_post(
			$url,
			array(
				'timeout' => self::TIMEOUT,
				'headers' => array(
					'Content-Type'   => 'application/json',
					'X-goog-api-key' => $key,
				),
				'body'    => (string) wp_json_encode( $body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ),
			)
		);
		if ( is_wp_error( $response ) ) {
			return array(
				'data'        => array(),
				'error'       => 'Google: ' . $response->get_error_message(),
				'raw'         => '',
				'unavailable' => true,
				'retry_after' => 0,
			);
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$raw  = (string) wp_remote_retrieve_body( $response );
		$data = json_decode( $raw, true );
		$data = is_array( $data ) ? $data : array();
		if ( $code < 200 || $code >= 300 ) {
			$err = $data['error'] ?? null;
			$msg = is_array( $err ) && is_string( $err['message'] ?? null ) ? $err['message'] : mb_substr( wp_strip_all_tags( $raw ), 0, 200 );
			return array(
				'data'        => $data,
				'error'       => sprintf( 'Google: HTTP %d: %s', $code, $msg ),
				'raw'         => $raw,
				'unavailable' => TranslationResult::is_unavailable_status( $code ),
				'retry_after' => (int) wp_remote_retrieve_header( $response, 'retry-after' ),
			);
		}
		return array(
			'data'  => $data,
			'error' => '',
			'raw'   => $raw,
		);
	}
}
