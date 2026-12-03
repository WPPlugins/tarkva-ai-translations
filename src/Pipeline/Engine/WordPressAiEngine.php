<?php

namespace TarkvaAit\Pipeline\Engine;

use TarkvaAit\Pipeline\Prompt;
use TarkvaAit\Pipeline\TranslationRequest;
use TarkvaAit\Pipeline\TranslationResult;

defined( 'ABSPATH' ) || exit;

final class WordPressAiEngine implements EngineAdapter, UsesGlossary {
	private const TIMEOUT = 120;

	private ?bool $supported = null;

	/** @param string $provider */
	public function __construct( private readonly string $provider = '', private readonly string $name = '' ) {}

	public function id(): string {
		return '' === $this->provider ? 'wp_ai' : 'ai_' . $this->provider;
	}

	public function label(): string {
		return '' === $this->name ? __( 'WordPress AI', 'tarkva-ai-translations' ) : $this->name;
	}

	public function provider(): string {
		return $this->provider;
	}

	/** @return array<string, array{name:string, installed:bool, active:bool, key:bool, ready:bool, credentials_url:string}> */
	public static function connectors(): array {
		if ( ! function_exists( 'wp_get_connectors' ) ) {
			return array();
		}
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$plugins  = get_plugins();
		$registry = class_exists( \WordPress\AiClient\AiClient::class ) ? \WordPress\AiClient\AiClient::defaultRegistry() : null;
		$out      = array();
		foreach ( (array) wp_get_connectors() as $id => $c ) {
			if ( ! is_array( $c ) || 'ai_provider' !== ( $c['type'] ?? '' ) ) {
				continue;
			}
			$id   = (string) $id;
			$file = (string) ( $c['plugin']['file'] ?? '' );
			$auth = is_array( $c['authentication'] ?? null ) ? $c['authentication'] : array();
			$ready = false;
			try {
				$ready = $registry && $registry->hasProvider( $id ) && $registry->isProviderConfigured( $id );
			} catch ( \Throwable ) {
				$ready = false;
			}
			$out[ $id ] = array(
				'name'            => (string) ( $c['name'] ?? $id ),
				'installed'       => '' === $file || isset( $plugins[ $file ] ),
				'active'          => '' === $file || ( function_exists( 'is_plugin_active' ) ? is_plugin_active( $file ) : in_array( $file, (array) get_option( 'active_plugins', array() ), true ) ),
				'key'             => self::has_key( $auth ),
				'ready'           => $ready,
				'credentials_url' => (string) ( $auth['credentials_url'] ?? '' ),
			);
		}
		return $out;
	}

	/** @return string[] */
	public function models(): array {
		if ( '' === $this->provider || ! class_exists( \WordPress\AiClient\AiClient::class ) || ! ( self::connectors()[ $this->provider ]['ready'] ?? false ) ) {
			return array();
		}
		$key  = 'tarkva_ait_models_' . $this->id();
		$list = get_transient( $key );
		if ( ! is_array( $list ) ) {
			$list = array();
			try {
				$class     = \WordPress\AiClient\AiClient::defaultRegistry()->getProviderClassName( $this->provider );
				$directory = is_callable( array( $class, 'modelMetadataDirectory' ) ) ? call_user_func( array( $class, 'modelMetadataDirectory' ) ) : null;
				foreach ( is_object( $directory ) && is_callable( array( $directory, 'listModelMetadata' ) ) ? (array) $directory->listModelMetadata() : array() as $model ) {
					if ( is_object( $model ) && is_callable( array( $model, 'getId' ) ) && self::writes_text( $model ) ) {
						$list[] = (string) $model->getId();
					}
				}
			} catch ( \Throwable ) {
				$list = array();
			}
			sort( $list );
			set_transient( $key, $list, $list ? 12 * HOUR_IN_SECONDS : 10 * MINUTE_IN_SECONDS );
		}
		return array_values( array_filter( $list, 'is_string' ) );
	}

	private static function writes_text( object $model ): bool {
		if ( ! is_callable( array( $model, 'getSupportedCapabilities' ) ) ) {
			return true;
		}
		foreach ( (array) call_user_func( array( $model, 'getSupportedCapabilities' ) ) as $cap ) {
			if ( 'text_generation' === ( is_scalar( $cap ) || ( is_object( $cap ) && method_exists( $cap, '__toString' ) ) ? (string) $cap : '' ) ) {
				return true;
			}
		}
		return false;
	}

	/** @param array<string, mixed> $auth */
	private static function has_key( array $auth ): bool {
		$env = (string) ( $auth['env_var_name'] ?? '' );
		if ( '' !== $env && is_string( getenv( $env ) ) && '' !== getenv( $env ) ) {
			return true;
		}
		$const = (string) ( $auth['constant_name'] ?? '' );
		if ( '' !== $const && defined( $const ) && '' !== (string) constant( $const ) ) {
			return true;
		}
		$setting = (string) ( $auth['setting_name'] ?? '' );
		return '' !== $setting && '' !== (string) get_option( $setting, '' );
	}

	public function is_configured(): bool {
		if ( null === $this->supported ) {
			$this->supported = false;
			if ( function_exists( 'wp_ai_client_prompt' ) && function_exists( 'wp_supports_ai' ) && wp_supports_ai() ) {
				try {
					$this->supported = (bool) $this->builder( 'test' )->is_supported_for_text_generation();
					if ( $this->supported && '' !== $this->provider ) {
						$this->supported = (bool) ( self::connectors()[ $this->provider ]['ready'] ?? false );
					}
				} catch ( \Throwable ) {
					$this->supported = false;
				}
			}
		}
		return $this->supported;
	}

	public function supports( string $source_locale, string $target_locale ): bool {
		return true;
	}

	public function max_batch_chars(): int {
		return 12000;
	}

	public function estimate_cost_micros( int $chars ): int {
		$in  = (float) EngineSettings::get( $this->id(), 'price_in_per_mtok', 0 );
		$out = (float) EngineSettings::get( $this->id(), 'price_out_per_mtok', 0 );
		$tok = $chars / 3;
		return (int) round( $tok * ( $in + $out * 1.2 ) );
	}

	public function translate( TranslationRequest $request ): TranslationResult {
		$timeout = static fn(): int => self::TIMEOUT;
		add_filter( 'wp_ai_client_default_request_timeout', $timeout );
		try {
			$builder = $this->builder( Prompt::user( $request ) )->using_system_instruction( Prompt::system( $request ) )->as_json_response();
			$model   = trim( (string) EngineSettings::get( $this->id(), 'model', '' ) );
			if ( '' !== $model ) {
				$builder = $builder->using_model_preference( $model );
			}
			$result = $builder->generate_text_result();
		} catch ( \Throwable $e ) {
			$message = $this->label() . ': ' . $e->getMessage();
			return TranslationResult::timed_out( $message ) ? TranslationResult::rejected( $message ) : TranslationResult::failure( $message );
		} finally {
			remove_filter( 'wp_ai_client_default_request_timeout', $timeout );
		}
		if ( is_wp_error( $result ) ) {
			$message = $this->label() . ': ' . $result->get_error_message();
			return TranslationResult::timed_out( $message ) ? TranslationResult::rejected( $message ) : TranslationResult::failure( $message );
		}
		$raw   = (string) $result->toText();
		$texts = Prompt::parse( $raw );
		$out   = new TranslationResult( raw: $raw );
		try {
			$usage            = $result->getTokenUsage();
			$out->tokens_in   = (int) $usage->getPromptTokens();
			$out->tokens_out  = (int) $usage->getCompletionTokens() + (int) $usage->getThoughtTokens();
			$out->model       = (string) $result->getModelMetadata()->getId();
			$in               = (float) EngineSettings::get( $this->id(), 'price_in_per_mtok', 0 );
			$out_price        = (float) EngineSettings::get( $this->id(), 'price_out_per_mtok', 0 );
			$out->cost_micros = (int) round( $out->tokens_in * $in + $out->tokens_out * $out_price );
		} catch ( \Throwable ) {
		}
		if ( ! $texts ) {
			$out->errors['*'] = 'Reply is not the expected JSON.';
			return $out;
		}
		foreach ( $request->segments as $s ) {
			if ( isset( $texts[ $s->id ] ) ) {
				$out->texts[ $s->id ] = $texts[ $s->id ];
			} else {
				$out->errors[ $s->id ] = 'Segment missing from the reply.';
			}
		}
		return $out;
	}

	public function settings_schema(): array {
		return array(
			'model'              => array( 'label' => __( 'Model', 'tarkva-ai-translations' ), 'type' => 'text', 'help' => __( 'Empty: the provider\'s default model.', 'tarkva-ai-translations' ) ),
		);
	}

	private function builder( string $prompt ): \WP_AI_Client_Prompt_Builder {
		$builder = wp_ai_client_prompt( $prompt );
		return '' === $this->provider ? $builder : call_user_func( array( $builder, 'using_provider' ), $this->provider );
	}
}
