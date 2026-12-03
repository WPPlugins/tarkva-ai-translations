<?php

namespace TarkvaAit\Import;

use TarkvaAit\Plugin;
use TarkvaAit\Store\Schema;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- plugin-owned tables (Schema::table()); values always go through $wpdb->prepare().

final class ImportManager {

	public const MODE_PLAN = 1;
	public const MODE_RUN  = 2;

	/** @var array<string, ImportSource>|null */
	private ?array $sources = null;

	public function __construct( private readonly Plugin $plugin ) {}

	/** @return array<string, ImportSource> */
	public function sources(): array {
		if ( null === $this->sources ) {
			$core = array( new TranslatePress\TranslatePressSource( $this->plugin ), new Linked\LinkedSource( $this->plugin, new Linked\PolylangData() ), new Linked\LinkedSource( $this->plugin, new Linked\WpmlData() ) );
			$list          = (array) apply_filters( 'tarkva_ait_import_sources', $core, $this->plugin );
			$this->sources = array();
			foreach ( $list as $source ) {
				if ( $source instanceof ImportSource ) {
					$this->sources[ $source->id() ] = $source;
				}
			}
		}
		return $this->sources;
	}

	public function get( string $id ): ?ImportSource {
		return $this->sources()[ $id ] ?? null;
	}

	public function plan( string $id, ImportOptions $o, ?callable $progress = null ): ImportReport {
		$source = $this->get( $id ) ?? throw new \InvalidArgumentException( esc_html( "Unknown import source: $id" ) );
		return $source->plan( $o, $progress );
	}

	/** @param callable(string, int, int):void|null $progress */
	public function run( string $id, ImportOptions $o, ?callable $progress = null ): ImportReport {
		$source = $this->get( $id ) ?? throw new \InvalidArgumentException( esc_html( "Unknown import source: $id" ) );
		if ( $o->dry_run ) {
			return $source->plan( $o, $progress );
		}
		$run_id = $this->start( $id, self::MODE_RUN );
		update_option( self::RUNNING_OPTION, time() + 2 * HOUR_IN_SECONDS, false );
		try {
			$report = $source->run( $o->with_run_id( $run_id ), $progress );
		} catch ( \Throwable $e ) {
			$report = new ImportReport( $id, false, $o->examples );
			$report->error( 'Import failed: ' . $e->getMessage() );
			$report->finish();
			$this->finish( $run_id, $report );
			throw $e;
		} finally {
			delete_option( self::RUNNING_OPTION );
		}
		$report->set( 'run_id', $run_id );
		$this->finish( $run_id, $report );
		return $report;
	}

	public const RUNNING_OPTION = 'tarkva_ait_import_running';

	public static function running(): bool {
		return (int) get_option( self::RUNNING_OPTION, 0 ) > time();
	}

	/** @return object[] */
	public function runs( int $limit = 20, ?string $source = null ): array {
		global $wpdb;
		$table = Schema::table( 'import_runs' );
		if ( null === $source ) {
			$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id DESC LIMIT %d', $table, $limit ) );
		} else {
			$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE source = %s ORDER BY id DESC LIMIT %d', $table, $source, $limit ) );
		}
		foreach ( $rows as $r ) {
			$r->stats = json_decode( (string) $r->stats, true ) ?: array();
		}
		return $rows;
	}

	public function last_report( string $source ): ?ImportReport {
		$runs = $this->runs( 1, $source );
		return $runs ? ImportReport::from_array( (array) $runs[0]->stats ) : null;
	}

	private function start( string $source, int $mode ): int {
		global $wpdb;
		$wpdb->insert(
			Schema::table( 'import_runs' ),
			array(
				'source'     => substr( $source, 0, 32 ),
				'mode'       => $mode,
				'started_at' => current_time( 'mysql', true ),
			)
		);
		return (int) $wpdb->insert_id;
	}

	private function finish( int $run_id, ImportReport $report ): void {
		global $wpdb;
		if ( ! $run_id ) {
			return;
		}
		$wpdb->update(
			Schema::table( 'import_runs' ),
			array(
				'finished_at' => current_time( 'mysql', true ),
				'stats'       => wp_json_encode( $report->to_array() ),
			),
			array( 'id' => $run_id )
		);
		do_action( 'tarkva_ait_import_finished', $report, $run_id );
	}
}
