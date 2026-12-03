<?php

namespace TarkvaAit\Cli;

use WP_CLI;
use TarkvaAit\Export\Exporter;
use TarkvaAit\Export\Formats;
use TarkvaAit\Plugin;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions -- streams the export to standard output

final class ExportCommand {

	public function __construct( private readonly Plugin $plugin ) {}

	public static function register( Plugin $plugin ): void {
		WP_CLI::add_command(
			'tarkva-ait export-everything',
			array( new self( $plugin ), 'everything' ),
			array( 'shortdesc' => 'Write one file with all languages, translations, addresses, exclusions, glossary and settings.' )
		);
		\WP_CLI::add_command(
			'tarkva-ait import-everything',
			array( new self( $plugin ), 'import_everything' ),
			array(
				'shortdesc' => 'Import a file from export-everything.',
				'synopsis'  => array(
					array( 'type' => 'positional', 'name' => 'file' ),
					array( 'type' => 'flag', 'name' => 'dry-run', 'optional' => true ),
					array( 'type' => 'flag', 'name' => 'force', 'optional' => true ),
				),
			)
		);
		\WP_CLI::add_command(
			'tarkva-ait export',
			array( new self( $plugin ), 'export' ),
			array(
				'shortdesc' => 'Export translations of one language as CSV, JSON or XLIFF 2.0.',
				'synopsis'  => array(
					array( 'type' => 'assoc', 'name' => 'lang', 'optional' => false, 'description' => 'Target locale, e.g. en_GB.' ),
					array( 'type' => 'assoc', 'name' => 'format', 'optional' => true, 'default' => 'csv', 'description' => 'csv, json or xliff.' ),
					array( 'type' => 'assoc', 'name' => 'status', 'optional' => true, 'default' => 'all', 'description' => 'all, ' . implode( ', ', array_slice( Exporter::STATUSES, 1 ) ) . '.' ),
					array( 'type' => 'assoc', 'name' => 'kind', 'optional' => true, 'default' => 'all', 'description' => implode( ', ', Exporter::KINDS ) . '.' ),
					array( 'type' => 'assoc', 'name' => 'limit', 'optional' => true, 'description' => 'Stop after this many units.' ),
				),
				'longdesc'  => "## EXAMPLES\n\n    wp tarkva-ait export --lang=en_GB --format=xliff --status=machine > en.xlf\n    wp tarkva-ait export --lang=de_DE --kind=gettext > de-interface.csv",
			)
		);
	}

	/**
	 * @param array<int, string> $args
	 * @param array<string, string> $assoc
	 */
	public function export( array $args, array $assoc ): void {
		$lang   = $this->plugin->registry()->by_locale( (string) ( $assoc['lang'] ?? '' ) ) ?? WP_CLI::error( 'Unknown or unconfigured --lang. Configured: ' . implode( ', ', array_map( static fn( $l ) => $l->locale, $this->plugin->registry()->targets() ) ) );
		$format = Formats::get( (string) ( $assoc['format'] ?? 'csv' ) ) ?? WP_CLI::error( 'Unknown --format. Use: ' . implode( ', ', array_keys( Formats::all() ) ) );
		$exporter = new Exporter( $this->plugin );
		$n        = 0;
		try {
			$n = $exporter->export(
				$format,
				$lang,
				(string) ( $assoc['status'] ?? 'all' ),
				(string) ( $assoc['kind'] ?? 'all' ),
				static function ( string $chunk ): void {
					fwrite( STDOUT, $chunk );
				},
				max( 0, (int) ( $assoc['limit'] ?? 0 ) )
			);
		} catch ( \InvalidArgumentException | \RuntimeException $e ) {
			WP_CLI::error( $e->getMessage() );
		}
		$msg = sprintf( 'Exported %d units (%s, %s, status %s, kind %s).', $n, $lang->locale, $format->id(), $assoc['status'] ?? 'all', $assoc['kind'] ?? 'all' );
		fwrite( STDERR, $msg . PHP_EOL );
	}

	public function everything(): void {
		\WP_CLI::success( ( new \TarkvaAit\Export\Package( $this->plugin ) )->build( static fn( string $step ) => \WP_CLI::log( $step ) ) );
	}

	/**
	 * @param string[] $args
	 * @param array<string, mixed> $assoc
	 */
	public function import_everything( array $args, array $assoc ): void {
		$report = ( new \TarkvaAit\Export\Package( $this->plugin ) )->import( $args[0], ! empty( $assoc['dry-run'] ), ! empty( $assoc['force'] ), static fn( string $step ) => \WP_CLI::log( $step ) );
		\WP_CLI::log( (string) wp_json_encode( array_map( static fn( mixed $v ): int => count( (array) $v ), (array) $report->get( 'settings' ) ) ) );
		foreach ( $report->to_array()['languages'] as $locale => $data ) {
			\WP_CLI::log( $locale . ' ' . (string) wp_json_encode( $data['counts'] ?? array() ) );
		}
		foreach ( $report->errors() as $error ) {
			\WP_CLI::warning( (string) $error );
		}
	}
}
