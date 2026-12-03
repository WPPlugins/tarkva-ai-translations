<?php

namespace TarkvaAit\Pipeline\Engine;

use TarkvaAit\Language\Language;

defined( 'ABSPATH' ) || exit;

final class EngineRegistry {
	public const OPTION_CHAIN = 'tarkva_ait_engine_chain';

	public const OPTION_ORDER = 'tarkva_ait_engine_order';

	public const NONE = '-';

	private const DEFAULT_ORDER = array( 'tarkva_ai', 'ai_openai', 'ai_anthropic', 'ai_google', 'deepl', 'google' );

	/** @var array<string, EngineAdapter>|null */
	private ?array $engines = null;

	/** @return array<string, EngineAdapter> */
	public function all(): array {
		if ( null === $this->engines ) {
			$list = array();
			$connectors = WordPressAiEngine::connectors();
			foreach ( $connectors as $id => $c ) {
				$list[] = new WordPressAiEngine( $id, $c['name'] );
			}
			if ( ! $connectors && function_exists( 'wp_ai_client_prompt' ) ) {
				$list[] = new WordPressAiEngine();
			}
			$list[] = new DeepLEngine();
			$list[] = new GoogleEngine();
			$list[] = new PseudoEngine();
			$list          = (array) apply_filters( 'tarkva_ait_engines', $list );
			$this->engines = array();
			foreach ( $list as $e ) {
				if ( $e instanceof EngineAdapter ) {
					$this->engines[ $e->id() ] = $e;
				}
			}
			$ranked = array();
			foreach ( self::DEFAULT_ORDER as $id ) {
				if ( isset( $this->engines[ $id ] ) ) {
					$ranked[ $id ] = $this->engines[ $id ];
				}
			}
			$this->engines = $ranked + $this->engines;
		}
		return $this->engines;
	}

	public function get( string $id ): ?EngineAdapter {
		return $this->all()[ $id ] ?? null;
	}

	/** @return string[] */
	public function ordered(): array {
		$order = array_merge( $this->expand( (array) get_option( self::OPTION_ORDER, array() ) ), $this->expand( (array) get_option( self::OPTION_CHAIN, array() ) ) );
		return array_values( array_unique( array_merge( array_intersect( $order, array_keys( $this->all() ) ), array_keys( $this->all() ) ) ) );
	}

	public function enabled( string $id ): bool {
		$chain = $this->expand( (array) get_option( self::OPTION_CHAIN, array() ) );
		return $chain ? in_array( $id, $chain, true ) : 'pseudo' !== $id;
	}

	/**
	 * @param array<int|string, mixed> $ids
	 * @return string[]
	 */
	private function expand( array $ids ): array {
		$out = array();
		foreach ( array_map( 'strval', $ids ) as $id ) {
			if ( 'wp_ai' === $id && ! isset( $this->all()['wp_ai'] ) ) {
				$out = array_merge( $out, array_values( array_filter( array_map( 'strval', array_keys( $this->all() ) ), static fn( string $k ) => str_starts_with( $k, 'ai_' ) ) ) );
			} else {
				$out[] = $id;
			}
		}
		return $out;
	}

	/** @return EngineAdapter[] */
	public function chain( Language $source, Language $target ): array {
		$ids = $this->expand( (array) $target->setting( 'engines', array() ) );
		if ( ! $ids ) {
			$ids = $this->expand( (array) get_option( self::OPTION_CHAIN, array() ) );
		}
		if ( ! $ids ) {
			$ids = array_diff( array_keys( $this->all() ), defined( 'TARKVA_AIT_PSEUDO_ENGINE' ) ? array() : array( 'pseudo' ) );
		}
		$out = array();
		foreach ( $ids as $id ) {
			$e = $this->get( (string) $id );
			if ( $e && $e->is_configured() && $e->supports( $source->locale, $target->locale ) ) {
				$out[] = $e;
			}
		}
		return $out;
	}
}
