<?php

namespace TarkvaAit\Cli;

use WP_CLI;
use TarkvaAit\Import\File\FileSource;
use TarkvaAit\Import\ImportManager;
use TarkvaAit\Import\ImportOptions;
use TarkvaAit\Import\ImportReport;
use TarkvaAit\Plugin;

defined( 'ABSPATH' ) || exit;

final class ImportCommand {

	private ImportManager $manager;

	public function __construct( private readonly Plugin $plugin ) {
		$this->manager = $plugin->get( 'import' );
	}

	public static function register( Plugin $plugin ): void {
		$cmd = new self( $plugin );
		WP_CLI::add_command( 'tarkva-ait import list', array( $cmd, 'list_sources' ), array( 'shortdesc' => 'List import sources and what each found on this site.' ) );
		WP_CLI::add_command(
			'tarkva-ait import runs',
			array( $cmd, 'runs' ),
			array(
				'shortdesc' => 'Show recent import runs.',
				'synopsis'  => array(
					array( 'type' => 'assoc', 'name' => 'limit', 'optional' => true, 'default' => '10' ),
				),
			)
		);
		WP_CLI::add_command(
			'tarkva-ait import verify',
			array( $cmd, 'verify' ),
			array(
				'shortdesc' => 'Run post-import checks for a source.',
				'synopsis'  => array(
					array( 'type' => 'positional', 'name' => 'source' ),
				),
			)
		);
		WP_CLI::add_command(
			'tarkva-ait import file',
			array( $cmd, 'file' ),
			array(
				'shortdesc' => 'Import a translation file (CSV, JSON, XLIFF 2.x or 1.2) exported by this plugin or a CAT tool.',
				'synopsis'  => array(
					array( 'type' => 'positional', 'name' => 'path', 'description' => 'File to import.' ),
					array( 'type' => 'assoc', 'name' => 'lang', 'optional' => true, 'description' => 'Target locale; overrides the language named in the file.' ),
					array( 'type' => 'flag', 'name' => 'dry-run', 'optional' => true, 'description' => 'Plan only: full report, no writes.' ),
					array( 'type' => 'flag', 'name' => 'force', 'optional' => true, 'description' => 'Also overwrite locked translations.' ),
					array( 'type' => 'assoc', 'name' => 'file-format', 'optional' => true, 'description' => 'csv, json or xliff (default: detected).' ),
					array( 'type' => 'assoc', 'name' => 'limit', 'optional' => true, 'description' => 'Read at most this many units.' ),
					array( 'type' => 'assoc', 'name' => 'examples', 'optional' => true, 'description' => 'Examples kept per bucket (default 5).' ),
					array( 'type' => 'flag', 'name' => 'show-examples', 'optional' => true, 'description' => 'Print the examples.' ),
					array( 'type' => 'assoc', 'name' => 'format', 'optional' => true, 'description' => 'Report output: table (default) or json.' ),
				),
			)
		);
		foreach ( $cmd->manager->sources() as $id => $source ) {
			WP_CLI::add_command(
				'tarkva-ait import ' . $id,
				static function ( array $args, array $assoc ) use ( $cmd, $id ): void {
					$cmd->import( $id, $assoc );
				},
				array(
					'shortdesc' => sprintf( 'Import from %s (dry run with --dry-run).', $source->label() ),
					'synopsis'  => array(
						array( 'type' => 'flag', 'name' => 'dry-run', 'optional' => true, 'description' => 'Plan only: full report, no writes.' ),
						array( 'type' => 'assoc', 'name' => 'lang', 'optional' => true, 'description' => 'Only import data for these target locales (comma-separated).' ),
						array( 'type' => 'assoc', 'name' => 'limit', 'optional' => true, 'description' => 'Max rows read per table.' ),
						array( 'type' => 'flag', 'name' => 'force', 'optional' => true, 'description' => 'Overwrite translations and slugs edited after the last import.' ),
						array( 'type' => 'assoc', 'name' => 'steps', 'optional' => true, 'description' => 'Comma-separated subset of: ' . implode( ',', ImportOptions::STEPS ) ),
						array( 'type' => 'assoc', 'name' => 'sync', 'optional' => true, 'description' => 'Object sync before mapping: missing (default), all, none.' ),
						array( 'type' => 'assoc', 'name' => 'examples', 'optional' => true, 'description' => 'Examples kept per bucket (default 5).' ),
						array( 'type' => 'flag', 'name' => 'show-examples', 'optional' => true, 'description' => 'Print the examples.' ),
						array( 'type' => 'assoc', 'name' => 'format', 'optional' => true, 'description' => 'table (default) or json.' ),
					),
				)
			);
		}
	}

	/**
	 * @param array<int, string> $args
	 * @param array<string, string> $assoc
	 */
	public function list_sources( array $args = array(), array $assoc = array() ): void {
		$rows = array();
		foreach ( $this->manager->sources() as $id => $source ) {
			$found = $source->detect();
			$d     = $found ? $source->describe() : array();
			$rows[] = array(
				'id'        => $id,
				'label'     => $source->label(),
				'detected'  => $found ? 'yes' : 'no',
				'version'   => (string) ( $d['version'] ?? '' ),
				'active'    => isset( $d['active'] ) ? ( $d['active'] ? 'yes' : 'no' ) : '',
				'languages' => isset( $d['default_language'] ) ? $d['default_language'] . ' → ' . implode( ',', (array) ( $d['target_languages'] ?? array() ) ) : '',
				'tables'    => isset( $d['tables'] ) ? count( (array) $d['tables'] ) : '',
			);
		}
		WP_CLI\Utils\format_items( 'table', $rows, array( 'id', 'label', 'detected', 'version', 'active', 'languages', 'tables' ) );
	}

	/**
	 * @param array<int, string> $args
	 * @param array<string, string> $assoc
	 */
	public function runs( array $args = array(), array $assoc = array() ): void {
		$rows = array();
		foreach ( $this->manager->runs( (int) ( $assoc['limit'] ?? 10 ) ) as $r ) {
			$t      = (array) ( $r->stats['totals'] ?? array() );
			$rows[] = array(
				'id'       => $r->id,
				'source'   => $r->source,
				'started'  => $r->started_at,
				'finished' => $r->finished_at,
				'mapped'   => $t[ ImportReport::MAPPED ] ?? '',
				'gettext'  => $t[ ImportReport::GETTEXT ] ?? '',
				'slugs'    => $t[ ImportReport::SLUGS ] ?? '',
				'rejected' => $t[ ImportReport::REJECTED ] ?? '',
				'written'  => $t[ ImportReport::WRITTEN ] ?? '',
				'errors'   => count( (array) ( $r->stats['errors'] ?? array() ) ),
			);
		}
		WP_CLI\Utils\format_items( 'table', $rows, array( 'id', 'source', 'started', 'finished', 'mapped', 'gettext', 'slugs', 'rejected', 'written', 'errors' ) );
	}

	/** @param array<int, string> $args */
	public function verify( array $args ): void {
		$source = $this->manager->get( $args[0] ?? '' ) ?? WP_CLI::error( 'Unknown import source.' );
		$rows   = array_map( static fn( $c ) => array( 'check' => $c['check'], 'ok' => $c['ok'] ? 'ok' : 'FAIL', 'detail' => $c['detail'] ), $source->verify() );
		WP_CLI\Utils\format_items( 'table', $rows, array( 'check', 'ok', 'detail' ) );
	}

	/** @param array<string, string> $assoc */
	public function import( string $id, array $assoc ): void {
		$o = ImportOptions::from_array(
			array(
				'dry_run'  => isset( $assoc['dry-run'] ),
				'langs'    => $assoc['lang'] ?? '',
				'limit'    => $assoc['limit'] ?? 0,
				'force'    => isset( $assoc['force'] ),
				'steps'    => $assoc['steps'] ?? implode( ',', ImportOptions::STEPS ),
				'sync'     => $assoc['sync'] ?? ImportOptions::SYNC_MISSING,
				'examples' => $assoc['examples'] ?? 5,
			)
		);
		$stage    = '';
		$progress = static function ( string $s, int $done, int $total ) use ( &$stage ): void {
			$name = (string) preg_replace( '/:[a-z]+$/', '', $s );
			if ( $name !== $stage ) {
				$stage = $name;
				WP_CLI::log( "… $s" );
			}
		};
		$report = $o->dry_run ? $this->manager->plan( $id, $o ) : $this->manager->run( $id, $o, $progress );

		if ( 'json' === ( $assoc['format'] ?? 'table' ) ) {
			WP_CLI::line( (string) wp_json_encode( $report->to_array(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
			return;
		}
		$this->print_report( $report, isset( $assoc['show-examples'] ) );
		if ( $report->has_errors() ) {
			WP_CLI::error( 'Finished with errors (see above).', false );
			return;
		}
		WP_CLI::success( $o->dry_run ? 'Dry run complete: nothing was written.' : sprintf( 'Import complete: %d rows written.', $report->total( ImportReport::WRITTEN ) ) );
	}

	/**
	 * @param array<int, string> $args
	 * @param array<string, string> $assoc
	 */
	public function file( array $args, array $assoc ): void {
		$path = (string) ( $args[0] ?? '' );
		if ( ! is_file( $path ) || ! is_readable( $path ) ) {
			WP_CLI::error( "Cannot read $path" );
		}
		$o      = ImportOptions::from_array(
			array(
				'dry_run'  => isset( $assoc['dry-run'] ),
				'force'    => isset( $assoc['force'] ),
				'limit'    => $assoc['limit'] ?? 0,
				'examples' => $assoc['examples'] ?? 5,
			)
		);
		$source = new FileSource( $this->plugin, $path, wp_basename( $path ), (string) ( $assoc['lang'] ?? '' ), (string) ( $assoc['file-format'] ?? '' ) );
		if ( ! $source->detect() ) {
			WP_CLI::error( 'Unsupported file format. Use CSV, JSON or XLIFF, or pass --file-format.' );
		}
		$report = FileSource::import(
			$this->plugin,
			$source,
			$o,
			static function ( string $stage, int $done ): void {
				WP_CLI::log( sprintf( '... %d units', $done ) );
			}
		);
		if ( 'json' === ( $assoc['format'] ?? 'table' ) ) {
			WP_CLI::line( (string) wp_json_encode( $report->to_array(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
			return;
		}
		$this->print_report( $report, isset( $assoc['show-examples'] ) );
		if ( $report->has_errors() ) {
			WP_CLI::error( 'Finished with errors (see above).', false );
			return;
		}
		WP_CLI::success( $o->dry_run ? sprintf( 'Dry run complete: %d translations would be written, nothing was changed.', $report->total( FileSource::WOULD_WRITE ) ) : sprintf( 'Import complete: %d translations written.', $report->total( ImportReport::WRITTEN ) ) );
	}

	private function print_report( ImportReport $report, bool $examples ): void {
		$a = $report->to_array();
		WP_CLI::line( sprintf( '%s import (%s), %s → %s', $a['source'], $a['dry_run'] ? 'dry run' : 'run', $a['started_at'], $a['finished_at'] ) );

		$langs = (array) ( $a['sections']['languages'] ?? array() );
		if ( $langs ) {
			WP_CLI::line( "\nLanguages" );
			$rows = array();
			foreach ( $langs as $l ) {
				$extra  = array_diff_key( (array) $l, array_flip( array( 'locale', 'role', 'action', 'url_slug', 'status', 'hreflang' ) ) );
				$rows[] = array(
					'locale'   => $l['locale'] ?? '',
					'role'     => $l['role'] ?? '',
					'action'   => $l['action'] ?? '',
					'url_slug' => $l['url_slug'] ?? '',
					'status'   => $l['status'] ?? '',
					'hreflang' => $l['hreflang'] ?? '',
					'notes'    => implode( '; ', array_map( static fn( $k, $v ) => "$k: $v", array_keys( $extra ), $extra ) ),
				);
			}
			WP_CLI\Utils\format_items( 'table', $rows, array( 'locale', 'role', 'action', 'url_slug', 'status', 'hreflang', 'notes' ) );
		}

		$is_file = FileSource::ID === $a['source'];
		if ( $is_file ) {
			$f = (array) ( $a['sections']['file'] ?? array() );
			WP_CLI::line( sprintf( 'File: %s (%s, %d bytes), %d units read', (string) ( $f['file'] ?? '' ), (string) ( $f['format'] ?? '' ), (int) ( $f['size'] ?? 0 ), (int) ( $a['sections']['units'] ?? 0 ) ) );
			$cols = array( ImportReport::MAPPED, FileSource::MATCHED_BY_TEXT, 'rejected', 'skipped', ImportReport::UNCHANGED, FileSource::WOULD_WRITE, ImportReport::WRITTEN, ImportReport::KEPT_LOCAL_EDIT );
		} else {
			$cols = array( ImportReport::MAPPED, ImportReport::FIELDS_ASSEMBLED, ImportReport::FIELDS_PARTIAL, ImportReport::TM_ONLY, ImportReport::UNASSIGNED, ImportReport::GETTEXT, ImportReport::SLUGS, ImportReport::SLUG_CONFLICTS, 'rejected', 'skipped', ImportReport::UNCHANGED, ImportReport::WRITTEN, ImportReport::KEPT_LOCAL_EDIT );
		}
		$rows = array();
		$rej  = array();
		$skp  = array();
		$exs  = array();
		foreach ( (array) $a['languages'] as $lang => $d ) {
			$row = array( 'lang' => $lang );
			foreach ( $cols as $c ) {
				$row[ $c ] = (int) ( $d['counts'][ $c ] ?? 0 );
			}
			$row['rejected'] = array_sum( (array) $d['rejected'] );
			$row['skipped']  = array_sum( (array) $d['skipped'] );
			$rows[]          = $row;
			foreach ( (array) $d['rejected'] as $reason => $n ) {
				$rej[] = array( 'lang' => $lang, 'reason' => $reason, 'rows' => $n, 'example' => $d['examples'][ 'rejected:' . $reason ][0] ?? '' );
			}
			foreach ( (array) $d['skipped'] as $reason => $n ) {
				$skp[] = array( 'lang' => $lang, 'reason' => $reason, 'rows' => $n );
			}
			foreach ( (array) $d['examples'] as $bucket => $list ) {
				foreach ( (array) $list as $ex ) {
					$exs[] = array( 'lang' => $lang, 'bucket' => $bucket, 'example' => $ex );
				}
			}
		}
		if ( $rows ) {
			WP_CLI::line( "\nCounts per language" );
			WP_CLI\Utils\format_items( 'table', $rows, array_merge( array( 'lang' ), $cols ) );
		}
		if ( $rej ) {
			WP_CLI::line( "\nRejected rows by reason" );
			WP_CLI\Utils\format_items( 'table', $rej, array( 'lang', 'reason', 'rows', 'example' ) );
		}
		if ( $skp ) {
			WP_CLI::line( "\nSkipped rows by reason" );
			WP_CLI\Utils\format_items( 'table', $skp, array( 'lang', 'reason', 'rows' ) );
		}
		if ( $examples && $exs ) {
			WP_CLI::line( "\nExamples" );
			WP_CLI\Utils\format_items( 'table', $exs, array( 'lang', 'bucket', 'example' ) );
		}

		$settings = (array) ( $a['sections']['settings'] ?? array() );
		if ( $settings ) {
			WP_CLI::line( "\nSettings" );
			WP_CLI::line( '  excluded gettext domains: ' . ( implode( ', ', (array) ( $settings['excluded_gettext_domains'] ?? array() ) ) ?: '-' ) . ' (added: ' . ( implode( ', ', (array) ( $settings['excluded_gettext_domains_added'] ?? array() ) ) ?: '-' ) . ')' );
			WP_CLI::line( '  excluded gettext strings: ' . count( (array) ( $settings['excluded_gettext_strings'] ?? array() ) ) );
			WP_CLI::line( '  recorded for later modules: ' . ( implode( ', ', array_keys( (array) ( $settings['for_later_modules'] ?? array() ) ) ) ?: '-' ) );
		}
		foreach ( array( 'sync', 'field_index', 'slug_sources' ) as $section ) {
			if ( ! empty( $a['sections'][ $section ] ) ) {
				WP_CLI::line( sprintf( "\n%s: %s", $section, (string) wp_json_encode( $a['sections'][ $section ] ) ) );
			}
		}
		foreach ( array_filter( (array) ( $a['sections']['exclusions'] ?? array() ) ) as $kind => $values ) {
			WP_CLI::line( '  exclusions, ' . $kind . ': ' . count( (array) $values ) );
		}
		foreach ( array_filter( (array) ( $a['sections']['feeds'] ?? array() ) ) as $kind => $values ) {
			WP_CLI::line( '  product feeds, ' . $kind . ': ' . implode( ', ', array_map( 'strval', (array) $values ) ) );
		}
		$markers = (array) ( $a['sections']['markers'] ?? array() );
		if ( ! $is_file ) {
			WP_CLI::line( "\nGettext markers left in stored data" );
		}
		if ( $markers ) {
			WP_CLI\Utils\format_items( 'table', array_map( static fn( $m ) => array( 'table' => $m['table'], 'column' => $m['column'], 'rows' => $m['rows'], 'examples' => implode( ',', $m['examples'] ) ), $markers ), array( 'table', 'column', 'rows', 'examples' ) );
		} elseif ( ! $is_file ) {
			WP_CLI::line( '  none found' );
		}
		foreach ( $report->warnings() as $w ) {
			WP_CLI::warning( $w );
		}
		foreach ( $report->errors() as $e ) {
			WP_CLI::line( WP_CLI::colorize( '%RError:%n ' ) . $e );
		}
	}
}
