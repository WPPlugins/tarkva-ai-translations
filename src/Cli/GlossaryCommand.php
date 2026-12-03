<?php

namespace TarkvaAit\Cli;

use WP_CLI;
use TarkvaAit\Plugin;

defined( 'ABSPATH' ) || exit;

final class GlossaryCommand {

	public function __construct( private readonly Plugin $plugin ) {}

	public function add( array $args, array $assoc ): void {
		$source = $this->plugin->registry()->source() ?? WP_CLI::error( 'No source language configured.' );
		$targets = array();
		foreach ( array_filter( explode( ',', (string) ( $assoc['target'] ?? '' ) ) ) as $pair ) {
			[ $k, $v ]             = array_map( 'trim', explode( '=', $pair, 2 ) + array( '', '' ) );
			$targets[ $k ]         = $v;
		}
		$this->plugin->get( 'glossary' )->add( $source->id, $args[0], isset( $assoc['dnt'] ), $targets, (string) ( $assoc['note'] ?? '' ) );
		WP_CLI::success( "Added \"{$args[0]}\"." );
	}

	public function import( array $args ): void {
		$source = $this->plugin->registry()->source() ?? WP_CLI::error( 'No source language configured.' );
		$data   = json_decode( (string) file_get_contents( $args[0] ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- WP-CLI reads a local file given by the administrator
		if ( ! is_array( $data ) ) {
			WP_CLI::error( 'Not a JSON file.' );
		}
		$n = 0;
		foreach ( (array) ( $data['dnt'] ?? $data['do_not_translate'] ?? array() ) as $t ) {
			$this->plugin->get( 'glossary' )->add( $source->id, is_array( $t ) ? (string) ( $t['term'] ?? '' ) : (string) $t, true, array(), is_array( $t ) ? (string) ( $t['note'] ?? '' ) : '' );
			++$n;
		}
		foreach ( (array) ( $data['terms'] ?? $data['fixed_terms'] ?? array() ) as $t ) {
			$this->plugin->get( 'glossary' )->add( $source->id, (string) ( $t['term'] ?? $t['source'] ?? '' ), false, (array) ( $t['targets'] ?? array() ), (string) ( $t['note'] ?? '' ) );
			++$n;
		}
		WP_CLI::success( "Imported $n entries." );
	}
}
