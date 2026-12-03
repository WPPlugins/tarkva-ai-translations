<?php

namespace TarkvaAit\Pipeline\Engine;

use TarkvaAit\Language\Catalog;
use TarkvaAit\Pipeline\Placeholders;
use TarkvaAit\Pipeline\TranslationRequest;
use TarkvaAit\Pipeline\TranslationResult;

defined( 'ABSPATH' ) || exit;

final class DeepLEngine implements EngineAdapter {

	public const TIMEOUT       = 120;
	public const MAX_TEXTS     = 50;
	public const PRO_ENDPOINT  = 'https://api.deepl.com/v2/translate';
	public const FREE_ENDPOINT = 'https://api-free.deepl.com/v2/translate';

	private const TARGETS = array( 'AR', 'BG', 'CS', 'DA', 'DE', 'EL', 'EN-GB', 'EN-US', 'ES', 'ES-419', 'ET', 'FI', 'FR', 'HE', 'HU', 'ID', 'IT', 'JA', 'KO', 'LT', 'LV', 'NB', 'NL', 'PL', 'PT-BR', 'PT-PT', 'RO', 'RU', 'SK', 'SL', 'SV', 'TH', 'TR', 'UK', 'VI', 'ZH-HANS', 'ZH-HANT' );

	private const SOURCES = array( 'AR', 'BG', 'CS', 'DA', 'DE', 'EL', 'EN', 'ES', 'ET', 'FI', 'FR', 'HE', 'HU', 'ID', 'IT', 'JA', 'KO', 'LT', 'LV', 'NB', 'NL', 'PL', 'PT', 'RO', 'RU', 'SK', 'SL', 'SV', 'TH', 'TR', 'UK', 'VI', 'ZH' );

	private const ES_419 = array( 'es_419', 'es_AR', 'es_CL', 'es_CO', 'es_CR', 'es_DO', 'es_EC', 'es_GT', 'es_HN', 'es_MX', 'es_PE', 'es_PR', 'es_UY', 'es_VE' );

	public function id(): string {
		return 'deepl';
	}

	public function label(): string {
		return 'DeepL';
	}

	public function is_configured(): bool {
		return '' !== $this->setting( 'api_key' );
	}

	public function supports( string $source_locale, string $target_locale ): bool {
		$targets = array_map( 'strtoupper', (array) apply_filters( 'tarkva_ait_deepl_target_languages', self::TARGETS ) );
		$sources = array_unique( array_merge( self::SOURCES, array_map( static fn( string $t ): string => (string) strtok( $t, '-' ), $targets ) ) );
		return in_array( self::source_code( $source_locale ), $sources, true ) && in_array( self::target_code( $target_locale ), $targets, true );
	}

	public function max_batch_chars(): int {
		return 30000;
	}

	public function estimate_cost_micros( int $chars ): int {
		return (int) round( max( 0, $chars ) * $this->price_per_char() );
	}

	public function translate( TranslationRequest $request ): TranslationResult {
		$result = new TranslationResult( model: 'deepl' );
		if ( ! $request->segments ) {
			return $result;
		}
		if ( ! $this->is_configured() ) {
			return TranslationResult::failure( 'DeepL is not configured.' );
		}

		$key      = $this->setting( 'api_key' );
		$endpoint = str_ends_with( $key, ':fx' ) ? self::FREE_ENDPOINT : self::PRO_ENDPOINT;
		$billed   = 0;

		foreach ( array_chunk( $request->segments, self::MAX_TEXTS ) as $chunk ) {
			$body = array(
				'text'                   => array_map( static fn( $s ): string => Placeholders::to_markup( $s->text ), $chunk ),
				'source_lang'            => self::source_code( $request->source_locale ),
				'target_lang'            => self::target_code( $request->target_locale ),
				'tag_handling'           => 'xml',
				'ignore_tags'            => array( 'x' ),
				'preserve_formatting'    => true,
				'show_billed_characters' => true,
			);
			$formality = $this->setting( 'formality' );
			if ( '' !== $formality && 'default' !== $formality ) {
				$body['formality'] = $formality;
			}
			$model_type = $this->setting( 'model_type' );
			if ( '' !== $model_type ) {
				$body['model_type'] = $model_type;
			}

			$res = $this->post( $endpoint, $key, $body );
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
			$translations = is_array( $res['data']['translations'] ?? null ) ? array_values( $res['data']['translations'] ) : array();
			foreach ( $chunk as $i => $s ) {
				$t = $translations[ $i ] ?? null;
				if ( ! is_array( $t ) || ! is_string( $t['text'] ?? null ) ) {
					$result->errors[ $s->id ] = 'DeepL: no translation returned.';
					continue;
				}
				$result->texts[ $s->id ] = Placeholders::from_markup( $t['text'] );
				$billed                 += (int) ( $t['billed_characters'] ?? mb_strlen( $s->text ) );
			}
		}

		$result->cost_micros = (int) round( $billed * $this->price_per_char() );
		if ( ! $result->texts && $result->errors ) {
			$result->errors['*'] = (string) reset( $result->errors );
		}
		return $result;
	}

	public function settings_schema(): array {
		return array(
			'api_key'        => array(
				'label' => __( 'API key', 'tarkva-ai-translations' ),
				'type'  => 'password',
				'help'  => __( 'Free and Pro keys both work.', 'tarkva-ai-translations' ),
			),
			'formality'      => array(
				'label'   => __( 'Formality', 'tarkva-ai-translations' ),
				'type'    => 'select',
				'options' => array(
					'default'     => __( 'Default', 'tarkva-ai-translations' ),
					'prefer_more' => __( 'More formal (where supported)', 'tarkva-ai-translations' ),
					'prefer_less' => __( 'Less formal (where supported)', 'tarkva-ai-translations' ),
				),
			),
		);
	}

	public static function source_code( string $locale ): string {
		return strtoupper( self::iso( $locale ) );
	}

	public static function target_code( string $locale ): string {
		$iso = self::iso( $locale );
		$loc = (string) preg_replace( '/_(formal|informal|ao90)$/i', '', $locale );
		switch ( $iso ) {
			case 'en':
				return ( 'en' === $loc || 'en_US' === $loc ) ? 'EN-US' : 'EN-GB';
			case 'pt':
				return 'pt_BR' === $loc ? 'PT-BR' : 'PT-PT';
			case 'zh':
				return in_array( $loc, array( 'zh_TW', 'zh_HK', 'zh_MO' ), true ) ? 'ZH-HANT' : 'ZH-HANS';
			case 'es':
				return in_array( $loc, self::ES_419, true ) ? 'ES-419' : 'ES';
		}
		return strtoupper( $iso );
	}

	private static function iso( string $locale ): string {
		$iso = Catalog::get( $locale )['iso'];
		return strtolower( '' !== $iso ? $iso : (string) strtok( $locale, '_' ) );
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
					'Authorization' => 'DeepL-Auth-Key ' . $key,
					'Content-Type'  => 'application/json',
				),
				'body'    => (string) wp_json_encode( $body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ),
			)
		);
		if ( is_wp_error( $response ) ) {
			return array(
				'data'        => array(),
				'error'       => 'DeepL: ' . $response->get_error_message(),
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
			$msg = is_string( $data['message'] ?? null ) ? $data['message'] : mb_substr( wp_strip_all_tags( $raw ), 0, 200 );
			if ( 456 === $code ) {
				$msg = 'quota exceeded. ' . $msg;
			}
			return array(
				'data'        => $data,
				'error'       => sprintf( 'DeepL: HTTP %d: %s', $code, $msg ),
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
