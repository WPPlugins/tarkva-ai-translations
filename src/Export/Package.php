<?php

namespace TarkvaAit\Export;

use TarkvaAit\Import\File\FileSource;
use TarkvaAit\Import\ImportOptions;
use TarkvaAit\Import\ImportReport;
use TarkvaAit\Plugin;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions -- working files in the plugin's own folder under uploads

final class Package {

	public const SOURCE = 'package';

	private const FOLDER = 'tarkva-ai-translations/exports';

	public function __construct( private readonly Plugin $plugin ) {}

	public static function owns( string $path ): bool {
		$real = '' === $path ? false : realpath( $path );
		$root = realpath( self::folder() );
		return false !== $real && false !== $root && str_starts_with( wp_normalize_path( $real ), trailingslashit( wp_normalize_path( $root ) ) );
	}

	public static function folder(): string {
		$uploads = wp_upload_dir();
		$folder  = trailingslashit( (string) $uploads['basedir'] ) . self::FOLDER;
		if ( ! is_dir( $folder ) && wp_mkdir_p( $folder ) ) {
			file_put_contents( $folder . '/index.html', '' );
			file_put_contents( $folder . '/.htaccess', "Require all denied\n" );
		}
		return $folder;
	}

	public static function new_path( string $extension ): string {
		return self::folder() . '/' . wp_generate_password( 32, false ) . '.' . $extension;
	}

	/** @param callable(string):void|null $progress */
	public function build( ?callable $progress = null ): string {
		if ( ! class_exists( '\ZipArchive' ) ) {
			throw new \RuntimeException( esc_html__( 'This server has no PHP zip support, which the export needs.', 'tarkva-ai-translations' ) );
		}
		$path = self::new_path( 'zip' );
		$zip  = new \ZipArchive();
		if ( true !== $zip->open( $path, \ZipArchive::CREATE ) ) {
			throw new \RuntimeException( esc_html__( 'The export file could not be created.', 'tarkva-ai-translations' ) );
		}
		$zip->addFromString( 'settings.json', (string) wp_json_encode( ( new SettingsTransfer( $this->plugin ) )->data(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
		$format = Formats::get( 'json' );
		$parts  = array();
		foreach ( $this->plugin->registry()->targets() as $lang ) {
			if ( $progress ) {
				$progress( $lang->name );
			}
			$urls = '';
			( new UrlTransfer( $this->plugin ) )->export( $lang, static function ( string $chunk ) use ( &$urls ): void { $urls .= $chunk; } );
			$zip->addFromString( 'urls-' . $lang->locale . '.csv', $urls );
			$part = self::new_path( 'json' );
			$fh   = fopen( $part, 'w' );
			if ( $fh && $format ) {
				( new Exporter( $this->plugin ) )->export( $format, $lang, 'all', 'all', static function ( string $chunk ) use ( $fh ): void { fwrite( $fh, $chunk ); } );
				fclose( $fh );
				$zip->addFile( $part, 'translations-' . $lang->locale . '.json' );
				$parts[] = $part;
			}
		}
		$zip->close();
		foreach ( $parts as $part ) {
			wp_delete_file( $part );
		}
		return $path;
	}

	/** @param callable(string):void|null $progress */
	public function import( string $path, bool $dry, bool $force, ?callable $progress = null ): ImportReport {
		$report = new ImportReport( self::SOURCE, $dry );
		$zip    = new \ZipArchive();
		if ( ! class_exists( '\ZipArchive' ) || true !== $zip->open( $path ) ) {
			$report->error( 'The file could not be opened.' );
			$report->finish();
			return $report;
		}
		$settings = $zip->getFromName( 'settings.json' );
		if ( false === $settings ) {
			$zip->close();
			$report->error( 'This is not an export from this plugin.' );
			$report->finish();
			return $report;
		}
		$report->set( 'settings', ( new SettingsTransfer( $this->plugin ) )->import( (array) json_decode( $settings, true ), $dry ) );
		$names = array();
		for ( $i = 0; $i < $zip->numFiles; $i++ ) {
			$names[] = (string) $zip->getNameIndex( $i );
		}
		foreach ( $names as $name ) {
			if ( ! preg_match( '/^urls-([A-Za-z0-9_-]+)\.csv$/', $name, $m ) ) {
				continue;
			}
			$lang = $this->plugin->registry()->by_locale( $m[1] );
			if ( ! $lang ) {
				continue;
			}
			$stats = ( new UrlTransfer( $this->plugin ) )->import( $lang, (string) $zip->getFromName( $name ), $dry );
			foreach ( array_filter( $stats ) as $key => $n ) {
				$report->add( $m[1], 'urls_' . $key, (int) $n );
			}
		}
		foreach ( $names as $name ) {
			if ( ! preg_match( '/^translations-([A-Za-z0-9_-]+)\.json$/', $name, $m ) ) {
				continue;
			}
			if ( $progress ) {
				$progress( $m[1] );
			}
			$this->translations( $zip, $name, $dry, $force, $report );
		}
		$zip->close();
		$report->finish();
		return $report;
	}

	private function translations( \ZipArchive $zip, string $name, bool $dry, bool $force, ImportReport $report ): void {
		$part = self::new_path( 'json' );
		if ( false === file_put_contents( $part, (string) $zip->getFromName( $name ) ) ) {
			return;
		}
		$source = new FileSource( $this->plugin, $part, $name, '', 'json', true );
		$result = FileSource::import( $this->plugin, $source, ImportOptions::from_array( array( 'dry_run' => $dry, 'force' => $force ) ) )->to_array();
		wp_delete_file( $part );
		foreach ( (array) $result['languages'] as $locale => $data ) {
			foreach ( (array) ( $data['counts'] ?? array() ) as $bucket => $n ) {
				$report->add( (string) $locale, (string) $bucket, (int) $n );
			}
			foreach ( (array) ( $data['rejected'] ?? array() ) as $reason => $n ) {
				$report->add( (string) $locale, 'rejected', (int) $n );
			}
		}
		foreach ( (array) ( $result['errors'] ?? array() ) as $error ) {
			$report->error( (string) $error );
		}
	}
}
