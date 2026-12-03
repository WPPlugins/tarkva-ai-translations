<?php

namespace TarkvaAit\Cli;

use WP_CLI;
use TarkvaAit\Export\CsvFormat;
use TarkvaAit\Plugin;
use TarkvaAit\Tools\HttpProbe;
use TarkvaAit\Tools\ParityCheck;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions -- reads the URL list file the operator named

final class ParityCommand {

	public function __construct( private readonly Plugin $plugin ) {}

	public static function register( Plugin $plugin ): void {
		WP_CLI::add_command(
			'tarkva-ait parity',
			array( new self( $plugin ), 'parity' ),
			array(
				'shortdesc' => 'Check that old URLs resolve on this site to the same page with an identical path.',
				'synopsis'  => array(
					array( 'type' => 'assoc', 'name' => 'urls', 'optional' => true, 'description' => 'File with one URL (or /path) per line.' ),
					array( 'type' => 'assoc', 'name' => 'sitemap', 'optional' => true, 'description' => 'Sitemap or sitemap index URL to crawl (default without --urls: this site\'s WordPress sitemap).' ),
					array( 'type' => 'assoc', 'name' => 'map-host', 'optional' => true, 'description' => 'old.host[:port]=new.host[:port]: check URLs found on the old host on this site (comma-separated for several).' ),
					array( 'type' => 'assoc', 'name' => 'resolve', 'optional' => true, 'description' => 'host[:port]=address[:port]: connect elsewhere but keep the Host header (comma-separated).' ),
					array( 'type' => 'flag', 'name' => 'hreflang', 'optional' => true, 'description' => 'Follow hreflang alternates found on pages (default on with --sitemap, off with --urls; --no-hreflang disables).' ),
					array( 'type' => 'assoc', 'name' => 'limit', 'optional' => true, 'description' => 'Check at most this many URLs.' ),
					array( 'type' => 'assoc', 'name' => 'concurrency', 'optional' => true, 'default' => '1', 'description' => 'Parallel requests (1-10).' ),
					array( 'type' => 'assoc', 'name' => 'delay', 'optional' => true, 'default' => '200', 'description' => 'Milliseconds to wait after each request or parallel batch.' ),
					array( 'type' => 'assoc', 'name' => 'timeout', 'optional' => true, 'default' => '10', 'description' => 'Seconds per request.' ),
				),
				'longdesc'  => "## EXAMPLES\n\n    wp tarkva-ait parity --urls=urls.txt > parity.csv\n    wp tarkva-ait parity --map-host=<old host>=<this host> > parity.csv",
			)
		);
	}

	/**
	 * @param array<int, string> $args
	 * @param array<string, string> $assoc
	 */
	public function parity( array $args, array $assoc ): void {
		if ( ! $this->plugin->registry()->is_configured() ) {
			WP_CLI::error( 'Configure the source and at least one target language first.' );
		}
		$http  = new HttpProbe(
			self::pairs( (string) ( $assoc['resolve'] ?? '' ) ),
			max( 1.0, (float) ( $assoc['timeout'] ?? 10 ) ),
			max( 0, (int) ( $assoc['delay'] ?? 200 ) ),
			min( 10, max( 1, (int) ( $assoc['concurrency'] ?? 1 ) ) )
		);
		$list  = (string) ( $assoc['urls'] ?? '' );
		$check = new ParityCheck(
			$this->plugin,
			$http,
			self::pairs( (string) ( $assoc['map-host'] ?? '' ) ),
			max( 0, (int) ( $assoc['limit'] ?? 0 ) ),
			(bool) WP_CLI\Utils\get_flag_value( $assoc, 'hreflang', '' === $list )
		);

		$log   = static function ( string $m ): void {
			fwrite( STDERR, $m . PHP_EOL );
		};
		$seeds = array();
		if ( '' !== $list ) {
			if ( ! is_readable( $list ) ) {
				WP_CLI::error( "Cannot read $list" );
			}
			$seeds = ParityCheck::from_list( (string) file_get_contents( $list ) );
		}
		if ( isset( $assoc['sitemap'] ) || '' === $list ) {
			$sitemap = (string) ( $assoc['sitemap'] ?? ( get_sitemap_url( 'index' ) ?: '' ) );
			if ( '' === $sitemap ) {
				WP_CLI::error( 'This site has no WordPress sitemap. Pass --sitemap or --urls.' );
			}
			$seeds += $check->from_sitemap( $sitemap, $log );
		}
		if ( ! $seeds ) {
			WP_CLI::error( 'No URLs to check.' );
		}
		$log( sprintf( 'Checking %d URLs (more may be found through hreflang alternates)…', count( $seeds ) ) );

		$rows    = array( ParityCheck::COLUMNS );
		$summary = $check->run(
			$seeds,
			static function ( array $row ) use ( &$rows ): void {
				$rows[] = array_map( 'strval', array_values( $row ) );
			},
			static function ( int $checked, int $queued ) use ( $log ): void {
				if ( 0 === $checked % 25 ) {
					$log( sprintf( '… %d checked, %d queued', $checked, $queued ) );
				}
			}
		);
		WP_CLI\Utils\format_items( 'csv', array_map( static fn( array $row ): array => array_combine( ParityCheck::COLUMNS, $row ), array_slice( $rows, 1 ) ), ParityCheck::COLUMNS );

		ksort( $summary );
		foreach ( $summary as $metric => $count ) {
			$log( $metric . ': ' . $count );
		}
		$bad = $summary['checked'] - $summary['ok'];
		if ( $bad > 0 ) {
			WP_CLI::warning( sprintf( '%d of %d URLs have problems.', $bad, $summary['checked'] ) );
		} else {
			$log( sprintf( 'All %d URLs resolve with identical paths.', $summary['checked'] ) );
		}
	}

	/** @return array<string, string> */
	private static function pairs( string $spec ): array {
		$out = array();
		foreach ( array_filter( array_map( 'trim', explode( ',', $spec ) ) ) as $pair ) {
			$parts = explode( '=', $pair, 2 );
			if ( 2 === count( $parts ) && '' !== trim( $parts[0] ) && '' !== trim( $parts[1] ) ) {
				$out[ strtolower( trim( $parts[0] ) ) ] = trim( $parts[1] );
			}
		}
		return $out;
	}
}
