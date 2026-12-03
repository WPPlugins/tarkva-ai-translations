<?php

namespace TarkvaAit\Cli;

use WP_CLI;
use TarkvaAit\Compat\Elementor\ElementorModule;
use TarkvaAit\Language\Language;
use TarkvaAit\Plugin;
use TarkvaAit\Store\Status;
use TarkvaAit\Store\TextStore;

defined( 'ABSPATH' ) || exit;

final class ElementorCommand {

	public function __construct( private readonly Plugin $plugin ) {}

	public function strings( array $args, array $assoc ): void {
		$module = $this->module();
		$rows   = array();
		foreach ( $this->langs( $assoc ) as $lang ) {
			foreach ( $module->strings_for_post( (int) $args[0], $lang->id ) as $s ) {
				$rows[] = array(
					'id'          => $s['source_id'],
					'lang'        => $lang->locale,
					'kind'        => $s['kind'],
					'format'      => 2 === $s['format'] ? 'html' : 'plain',
					'source'      => $this->short( $s['text'], $assoc ),
					'translation' => null === $s['translation'] ? '' : $this->short( $s['translation'], $assoc ),
					'status'      => null === $s['status'] ? '' : Status::label( $s['status'] ),
					'places'      => implode( ' ', $s['places'] ),
				);
			}
		}
		WP_CLI\Utils\format_items( $assoc['format'] ?? 'table', $rows, array( 'id', 'lang', 'kind', 'format', 'source', 'translation', 'status', 'places' ) );
	}

	public function sync( array $args, array $assoc ): void {
		$syncer = $this->module()->syncer();
		$ids    = ! empty( $assoc['all'] ) ? $syncer->builder_post_ids() : array_map( 'intval', $args );
		if ( ! $ids ) {
			WP_CLI::error( 'Give post IDs or --all.' );
		}
		$queued  = 0;
		$skipped = 0;
		foreach ( $ids as $id ) {
			$n = $syncer->sync_post( $id, ! empty( $assoc['force'] ) );
			if ( $n < 0 ) {
				++$skipped;
			} else {
				$queued += $n;
			}
		}
		WP_CLI::success( sprintf( 'Synced %d of %d documents (%d unchanged or not Elementor); %d jobs queued.', count( $ids ) - $skipped, count( $ids ), $skipped, $queued ) );
	}

	public function set( array $args, array $assoc ): void {
		[ $source_id, $locale, $text ] = $args;
		$lang   = $this->lang( (string) $locale );
		$status = array( 'human' => Status::HUMAN, 'locked' => Status::LOCKED, 'machine' => Status::MACHINE )[ $assoc['status'] ?? 'human' ] ?? Status::HUMAN;
		$store = $this->plugin->get( 'text_store' );
		if ( ! $store instanceof TextStore || ! $store->source( (int) $source_id ) ) {
			WP_CLI::error( "Unknown source $source_id." );
		}
		$this->module()->save_translation( (int) $source_id, $lang->id, (string) $text, $status )
			? WP_CLI::success( "Saved source $source_id [{$lang->locale}]." )
			: WP_CLI::warning( 'Not saved: a higher-trust translation exists.' );
	}

	public function fields( array $args, array $assoc ): void {
		$fields = $this->module()->fields();
		if ( ! empty( $assoc['refresh'] ) ) {
			$fields->flush();
		}
		$rows = array();
		foreach ( $fields->get() as $type => $settings ) {
			if ( isset( $args[0] ) && $args[0] !== $type ) {
				continue;
			}
			foreach ( $settings as $key => $kind ) {
				if ( is_array( $kind ) ) {
					foreach ( $kind as $sub => $sub_kind ) {
						$rows[] = array( 'type' => $type, 'setting' => $key . '[].' . $sub, 'kind' => $sub_kind );
					}
				} else {
					$rows[] = array( 'type' => $type, 'setting' => $key, 'kind' => $kind );
				}
			}
		}
		WP_CLI\Utils\format_items( 'table', $rows, array( 'type', 'setting', 'kind' ) );
	}

	private function module(): ElementorModule {
		try {
			$module = $this->plugin->get( 'elementor' );
		} catch ( \LogicException $e ) {
			$module = null;
		}
		if ( ! $module instanceof ElementorModule ) {
			WP_CLI::error( 'The Elementor module is not active (Elementor inactive, module not registered, or no languages configured).' );
		}
		return $module;
	}

	/** @return Language[] */
	private function langs( array $assoc ): array {
		return isset( $assoc['lang'] ) ? array( $this->lang( (string) $assoc['lang'] ) ) : array_values( $this->plugin->registry()->targets() );
	}

	private function lang( string $code ): Language {
		$reg  = $this->plugin->registry();
		$lang = $reg->by_locale( $code ) ?? $reg->by_url_slug( strtolower( $code ) );
		if ( ! $lang || $lang->is_source() ) {
			WP_CLI::error( "Not a configured target language: $code" );
		}
		return $lang;
	}

	private function short( string $text, array $assoc ): string {
		if ( 'table' !== ( $assoc['format'] ?? 'table' ) ) {
			return $text;
		}
		$text = (string) preg_replace( '/\s+/u', ' ', $text );
		return mb_strlen( $text ) > 60 ? mb_substr( $text, 0, 57 ) . '...' : $text;
	}
}
