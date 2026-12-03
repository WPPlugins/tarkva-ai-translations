<?php

namespace TarkvaAit\Import\TranslatePress;

use TarkvaAit\Data\ChangeDetector;
use TarkvaAit\Gettext\GettextLayer;
use TarkvaAit\Import\ImportMap;
use TarkvaAit\Import\ImportOptions;
use TarkvaAit\Import\ImportReport;
use TarkvaAit\Import\ImportSource;
use TarkvaAit\Import\JunkFilter;
use TarkvaAit\Plugin;
use TarkvaAit\Store\FieldRegistry;
use TarkvaAit\Store\Schema;
use TarkvaAit\Store\TextStore;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- the importer reads the source plugin's tables (no API exists for them) and writes plugin-owned tables (Schema::table()); values always go through $wpdb->prepare().

final class TranslatePressSource implements ImportSource {

	public const ID = 'translatepress';

	private TrpData $data;

	public function __construct( private readonly Plugin $plugin, ?TrpData $data = null ) {
		$this->data = $data ?? new TrpData();
	}

	public function id(): string {
		return self::ID;
	}

	public function label(): string {
		return 'TranslatePress';
	}

	public function detect(): bool {
		return array() !== $this->data->settings() || array() !== $this->data->tables();
	}

	public function describe(): array {
		$d       = $this->data;
		$s       = $d->settings();
		$tables  = array();
		$per_lang = array();
		foreach ( $d->dictionary_tables() as $locale => $t ) {
			$per_lang[ $locale ]['dictionary'] = $d->status_counts( $t );
			$tables[]                          = $t;
		}
		foreach ( $d->gettext_tables() as $locale => $t ) {
			$per_lang[ $locale ]['gettext'] = $d->status_counts( $t );
			$tables[]                       = $t;
		}
		$slug_tables = array();
		foreach ( array( 'slug_originals', 'slug_translations' ) as $name ) {
			$t = $d->prefix() . $name;
			if ( $d->has_table( $t ) ) {
				$slug_tables[ $t ] = $d->row_count( $t );
			}
		}
		return array(
			'version'            => $d->version(),
			'active'             => $d->is_active(),
			'table_prefix'       => $d->prefix(),
			'default_language'   => $d->default_language(),
			'target_languages'   => $d->target_languages(),
			'publish_languages'  => $d->publish_languages(),
			'url_slugs'          => $d->url_slugs(),
			'tables'             => $d->tables(),
			'orphan_tables'      => $d->orphan_tables(),
			'rows_per_language'  => $per_lang,
			'original_strings'   => $d->row_count( $d->prefix() . 'original_strings' ),
			'post_parent_links'  => count( $d->post_parents() ),
			'slug_tables'        => $slug_tables,
			'pending_migrations' => $d->pending_migrations(),
			'settings'           => array(
				'add_subdirectory_to_default_language' => (string) ( $s['add-subdirectory-to-default-language'] ?? 'no' ),
				'force_language_to_custom_links'       => (string) ( $s['force-language-to-custom-links'] ?? '' ),
				'advanced_keys'                        => array_keys( $d->advanced() ),
			),
		);
	}

	public function plan( ImportOptions $o, ?callable $progress = null ): ImportReport {
		return $this->execute( new ImportOptions( true, $o->langs, $o->limit, $o->force, $o->steps, $o->examples, $o->sync, $o->run_id ), $progress );
	}

	public function run( ImportOptions $o, ?callable $progress = null ): ImportReport {
		return $this->execute( $o, $progress );
	}

	public function verify(): array {
		global $wpdb;
		$out      = array();
		$registry = $this->plugin->registry();
		$slugs    = $this->data->url_slugs();
		foreach ( $this->data->target_languages() as $locale ) {
			$lang  = $registry->by_locale( $locale );
			$out[] = array(
				'check'  => "language $locale",
				'ok'     => null !== $lang && ( ! isset( $slugs[ $locale ] ) || $lang->url_slug === $slugs[ $locale ] ),
				'detail' => null === $lang ? 'not configured' : sprintf( 'url slug ours %s, theirs %s', (string) $lang->url_slug, $slugs[ $locale ] ?? '-' ),
			);
			if ( $lang ) {
				$n     = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE lang_id = %d AND engine = %s', Schema::table( 'translations' ), $lang->id, Writer::ENGINE ) );
				$s     = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE lang_id = %d AND status IN (3, 4) AND is_current = 1', Schema::table( 'slugs' ), $lang->id ) );
				$out[] = array(
					'check'  => "imported $locale",
					'ok'     => $n > 0,
					'detail' => "$n translations, $s slugs",
				);
			}
		}
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT target_type, COUNT(*) n FROM %i WHERE source = %s GROUP BY target_type', Schema::table( 'import_map' ), self::ID ) );
		$out[] = array(
			'check'  => 'import map',
			'ok'     => array() !== $rows,
			'detail' => implode( ', ', array_map( static fn( $r ) => $r->target_type . ':' . $r->n, $rows ) ),
		);
		return $out;
	}

	/** @param callable(string, int, int):void|null $progress */
	private function execute( ImportOptions $o, ?callable $progress ): ImportReport {
		$report = new ImportReport( self::ID, $o->dry_run, $o->examples );
		$report->set( 'options', $o->to_array() );
		if ( ! $this->detect() ) {
			$report->error( 'No import data found on this site (no settings option and no tables).' );
			$report->finish();
			return $report;
		}
		$report->set( 'detected', $this->describe() );
		$pending  = $this->data->pending_migrations();
		$blocking = array_filter( array_keys( $pending ), static fn( string $opt ): bool => ! str_starts_with( $opt, 'trp_updated_database_gettext_' ) );
		if ( $blocking ) {
			$msg = 'Its own database updates are not finished (' . implode( ', ', $blocking ) . '). Finish them in its admin first, or import with "Overwrite my edits" ticked.';
			if ( ! $o->dry_run && ! $o->force ) {
				$report->error( $msg );
				$report->finish();
				return $report;
			}
			$report->warn( $msg );
		}
		if ( count( $blocking ) < count( $pending ) ) {
			$report->warn( 'Its interface text tables have unfinished speed updates. They are read as they are.' );
		}
		foreach ( $this->data->orphan_tables() as $t ) {
			$report->warn( "Table $t belongs to no configured language and is not imported." );
		}

		$registry = $this->plugin->registry();
		$settings = new SettingsImporter( $this->data, $registry, $report, $o->dry_run );
		$langs    = $settings->languages( $o->has_step( 'settings' ) );
		if ( $o->has_step( 'settings' ) ) {
			$settings->advanced();
		}
		$registry->flush();
		$source = $registry->source();
		$src_id = $source ? $source->id : 0;

		$map    = new ImportMap( self::ID, $o->run_id, $o->dry_run );
		$writer = new Writer( $this->plugin->get( 'text_store' ), $map, $report, $o->dry_run, $o->force );
		$junk   = new JunkFilter( (array) apply_filters( 'tarkva_ait_junk_rules', array() ) );

		if ( $settings->source_ok() ) {
			if ( $o->has_step( 'dictionary' ) ) {
				$this->step_dictionary( $o, $report, $writer, $junk, $langs, $src_id, $progress );
			}
			if ( $o->has_step( 'slugs' ) ) {
				( new SlugImporter( $this->data, $writer, $report, $o, $this->plugin->get( 'slugs' ) ) )->import( $langs );
			}
		}
		if ( $o->has_step( 'gettext' ) ) {
			$this->step_gettext( $o, $report, $writer, $junk, $langs, $src_id, $progress );
		}
		if ( $o->has_step( 'markers' ) ) {
			$report->set( 'markers', MarkerScan::scan( $o->examples ) );
		}
		if ( $o->has_step( 'elementor' ) ) {
			$report->set( 'elementor_languages', ElementorLanguages::run( $o->dry_run ) );
		}

		$writer->flush();
		$report->set( 'import_map_writes', $map->writes() );
		$report->finish();
		return $report;
	}

	/**
	 * @param array<string, array{id:int, alphabet:string}> $langs
	 * @param callable(string, int, int):void|null $progress
	 */
	private function step_dictionary( ImportOptions $o, ImportReport $report, Writer $writer, JunkFilter $junk, array $langs, int $src_id, ?callable $progress ): void {
		$tables = array_filter( $this->data->dictionary_tables(), static fn( $locale ) => $o->wants_lang( (string) $locale ), ARRAY_FILTER_USE_KEY );
		if ( ! $tables ) {
			return;
		}
		if ( ! $o->dry_run && $src_id ) {
			$report->set( 'sync', $this->sync( $o->sync, $progress ) );
		}
		$index = ! $o->dry_run || $this->has_links() ? FieldIndex::from_db( $src_id ) : FieldIndex::from_content( $src_id );
		$report->set( 'field_index', $index->stats() + array( 'built_from' => $index->from_db ? 'links' : 'content' ) );

		$importer = new DictionaryImporter( $this->data, $writer, $report, $junk, $o, $progress );
		foreach ( $tables as $locale => $table ) {
			if ( ! isset( $langs[ $locale ] ) ) {
				$report->warn( "Dictionary $table skipped: language $locale is not configured." );
				continue;
			}
			$writer->map()->load( $table . ':' );
			$importer->import( $locale, $table, $langs[ $locale ], $index, $src_id );
			$writer->map()->forget( $table . ':' );
			$writer->forget_language( (int) $langs[ $locale ]['id'] );
		}
	}

	/**
	 * @param array<string, array{id:int, alphabet:string}> $langs
	 * @param callable(string, int, int):void|null $progress
	 */
	private function step_gettext( ImportOptions $o, ImportReport $report, Writer $writer, JunkFilter $junk, array $langs, int $src_id, ?callable $progress ): void {
		$excluded = array_map( 'strval', (array) get_option( GettextLayer::OPTION_EXCLUDED, array() ) );
		$theirs   = SettingsImporter::excluded_gettext( $this->data->advanced() );
		$importer = new GettextImporter(
			$this->data,
			$writer,
			$report,
			$junk,
			$o,
			array_values( array_unique( array_merge( $excluded, $theirs['domains'], array( 'tarkva-ai-translations' ) ) ) ),
			array_map( 'strval', (array) get_option( GettextLayer::OPTION_SOURCE_DOMAINS, array() ) ),
			$theirs['strings'],
			$progress
		);
		$default = $this->data->default_language();
		foreach ( $this->data->gettext_tables() as $locale => $table ) {
			if ( $locale === $default ) {
				if ( $o->wants_lang( $locale ) ) {
					$importer->import( $locale, $table, $langs[ $locale ] ?? array( 'id' => $src_id, 'alphabet' => 'latin' ), $src_id, true );
				}
				continue;
			}
			if ( ! $o->wants_lang( $locale ) ) {
				continue;
			}
			if ( ! isset( $langs[ $locale ] ) ) {
				$report->warn( "Gettext $table skipped: language $locale is not configured." );
				continue;
			}
			$importer->import( $locale, $table, $langs[ $locale ], $src_id );
			$writer->forget_language( (int) $langs[ $locale ]['id'] );
		}
		if ( $importer->wrote() ) {
			( new \TarkvaAit\Gettext\Overrides( $this->plugin ) )->reindex();
		}
	}

	private function has_links(): bool {
		global $wpdb;
		return (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i LIMIT 1', Schema::table( 'object_fields' ) ) );
	}

	/**
	 * @param callable(string, int, int):void|null $progress
	 * @return array{posts:int, terms:int, queued:int}
	 */
	private function sync( string $mode, ?callable $progress ): array {
		global $wpdb;
		$out = array(
			'posts'  => 0,
			'terms'  => 0,
			'queued' => 0,
		);
		if ( ImportOptions::SYNC_NONE === $mode ) {
			return $out;
		}
		/** @var ChangeDetector $cd */
		$cd      = $this->plugin->get( 'change_detector' );
		$of      = Schema::table( 'object_fields' );
		$missing = ImportOptions::SYNC_MISSING === $mode;

		$types = FieldRegistry::post_types( true );
		$ids   = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT p.ID FROM %i p WHERE p.post_type IN (' . implode( ',', array_fill( 0, count( $types ), '%s' ) ) . ") AND p.post_status IN ('publish', 'future', 'private', 'inherit') AND ( %d = 0 OR NOT EXISTS (SELECT 1 FROM %i f WHERE f.object_type = %d AND f.object_id = p.ID) ) ORDER BY p.ID", array_merge( array( $wpdb->posts ), $types, array( (int) $missing, $of, TextStore::OBJ_POST ) ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- a list of %s placeholders
		foreach ( $ids as $i => $id ) {
			$post = get_post( $id );
			if ( $post ) {
				$out['queued'] += $cd->sync_post( $post );
				++$out['posts'];
			}
			if ( 0 === ( $i + 1 ) % 200 ) {
				wp_cache_flush_runtime();
				if ( $progress ) {
					$progress( 'sync:posts', $i + 1, count( $ids ) );
				}
			}
		}

		$taxes = FieldRegistry::taxonomies();
		if ( $taxes ) {
			$tids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT tt.term_id FROM %i tt WHERE tt.taxonomy IN (' . implode( ',', array_fill( 0, count( $taxes ), '%s' ) ) . ') AND ( %d = 0 OR NOT EXISTS (SELECT 1 FROM %i f WHERE f.object_type = %d AND f.object_id = tt.term_id) ) ORDER BY tt.term_id', array_merge( array( $wpdb->term_taxonomy ), $taxes, array( (int) $missing, $of, TextStore::OBJ_TERM ) ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- a list of %s placeholders
			foreach ( $tids as $tid ) {
				$term = get_term( $tid );
				if ( $term instanceof \WP_Term ) {
					$out['queued'] += $cd->sync_term( $term );
					++$out['terms'];
				}
			}
		}
		return $out;
	}
}
