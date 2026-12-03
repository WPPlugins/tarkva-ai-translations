<?php

namespace TarkvaAit\Cli;

use WP_CLI;
use TarkvaAit\Plugin;
use TarkvaAit\Store\Schema;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- plugin-owned tables (Schema::table()); values always go through $wpdb->prepare().

final class StatusCommand {

	public function __construct( private readonly Plugin $plugin ) {}

	public function __invoke(): void {
		global $wpdb;
		$reg = $this->plugin->registry();
		WP_CLI::log( 'Schema version: ' . get_option( Schema::OPTION, 'not installed' ) );
		WP_CLI::log( 'Configured: ' . ( $reg->is_configured() ? 'yes' : 'no (front end inactive)' ) );
		WP_CLI::log( 'Source: ' . ( $reg->source()->locale ?? '-' ) . '; targets: ' . implode( ', ', array_map( static fn( $l ) => $l->locale, $reg->targets() ) ) );
		$rows = array();
		foreach ( Schema::TABLES as $t ) {
			$rows[] = array( 'table' => $t, 'rows' => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', Schema::table( $t ) ) ) );
		}
		WP_CLI\Utils\format_items( 'table', $rows, array( 'table', 'rows' ) );
	}
}
