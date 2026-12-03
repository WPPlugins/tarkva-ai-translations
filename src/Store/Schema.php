<?php

namespace TarkvaAit\Store;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- plugin-owned tables (Schema::table()); schema changes are this class's job.

final class Schema {

	public const VERSION = 16;

	public const FAILED = 'tarkva_ait_db_failed';
	public const OPTION  = 'tarkva_ait_db_version';

	public const TABLES = array(
		'languages',
		'fields',
		'sources',
		'translations',
		'object_fields',
		'object_strings',
		'gettext_keys',
		'slugs',
		'queue',
		'jobs',
		'usage_daily',
		'glossary',
		'import_runs',
		'import_map',
		'copies',
		'page_texts',
		'number_shapes',
		'redirects',
	);

	public static function table( string $name ): string {
		global $wpdb;
		return $wpdb->prefix . 'tarkva_ait_' . $name;
	}

	public static function maybe_upgrade(): void {
		if ( (int) get_option( self::OPTION, 0 ) >= self::VERSION ) {
			return;
		}
		$failed = get_option( self::FAILED );
		if ( is_array( $failed ) && time() - (int) ( $failed['time'] ?? 0 ) < HOUR_IN_SECONDS ) {
			return;
		}
		global $wpdb;
		$lock = 'tarkva_ait_schema_upgrading';
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name = %s AND option_value < %s', $wpdb->options, $lock, (string) ( time() - 10 * MINUTE_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- upgrade lock row in the options table; values bound through prepare()
		if ( 1 !== (int) $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, 'off')", $wpdb->options, $lock, (string) time() ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- upgrade lock row in the options table; values bound through prepare()
			return;
		}
		wp_cache_delete( $lock, 'options' );
		try {
			self::install();
		} finally {
			delete_option( $lock );
		}
	}

	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$from  = (int) get_option( self::OPTION, 0 );
		$shown = $wpdb->hide_errors();
		if ( $from > 0 && $from < 16 ) {
			$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP INDEX uq_route, DROP INDEX k_lang_slug', self::table( 'slugs' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange -- one-time upgrade of a plugin-owned table
		}
		dbDelta( self::ddl( $wpdb->get_charset_collate() ) );
		$missing = array();
		foreach ( self::TABLES as $name ) {
			if ( self::table( $name ) !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( self::table( $name ) ) ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- checks that the plugin's own table was created
				$missing[] = self::table( $name );
			}
		}
		if ( $shown ) {
			$wpdb->show_errors();
		}
		if ( $missing ) {
			update_option( self::FAILED, array( 'time' => time(), 'tables' => $missing ), false );
			return;
		}
		delete_option( self::FAILED );
		if ( $from > 0 && $from < 9 ) {
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', self::table( 'html_strings' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange -- one-time upgrade: drops a table of this plugin that was never used
		}
		if ( $from > 0 && $from < 14 ) {
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET priority = priority + 30 WHERE priority < 10', self::table( 'queue' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- one-time upgrade of a plugin-owned table
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, \TarkvaAit\Queue\Importance::BOOST );
		}
		if ( $from > 0 && $from < 15 ) {
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET priority = priority - priority %% 10 + IF(priority %% 10 <= 1, 0, 5) WHERE priority %% 10 NOT IN (0, 5)', self::table( 'queue' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- one-time upgrade of a plugin-owned table
		}
		if ( $from > 0 && $from < 13 ) {
			self::fill_number_shapes();
			\TarkvaAit\Store\FieldRegistry::drop_media_jobs();
		}
		if ( $from > 0 && $from < 12 ) {
			$wpdb->query( $wpdb->prepare( 'UPDATE %i u JOIN (SELECT DATE(created_at) day, engine, lang_id, SUM(tokens_in) ti, SUM(tokens_out) tout FROM %i GROUP BY DATE(created_at), engine, lang_id) j ON j.day = u.day AND j.engine = u.engine AND j.lang_id = u.lang_id SET u.tokens_in = j.ti, u.tokens_out = j.tout WHERE u.tokens_in = 0 AND u.tokens_out = 0', self::table( 'usage_daily' ), self::table( 'jobs' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- one-time upgrade of plugin-owned tables
		}
		if ( $from > 0 && $from < 11 ) {
			delete_option( 'tarkva_ait_html_regions' );
		}
		if ( $from > 0 && $from < 7 ) {
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET plural_source_id = NULL WHERE plural_source_id = 0', self::table( 'gettext_keys' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- one-time upgrade of a plugin-owned table
		}
		foreach ( array( 'tarkva_ait_gettext_excluded_domains' => array(), 'tarkva_ait_gettext_source_language_domains' => array(), 'tarkva_ait_options_config' => array(), 'tarkva_ait_gettext_generation' => 1, 'tarkva_ait_engine_chain' => array(), 'tarkva_ait_budget' => array(), 'tarkva_ait_term_link_count' => 0 ) as $name => $default ) {
			add_option( $name, $default, '', true );
		}
		update_option( self::OPTION, self::VERSION, true );
	}

	public static function drop_all(): void {
		global $wpdb;
		foreach ( self::TABLES as $t ) {
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', self::table( $t ) ) );
		}
		delete_option( self::OPTION );
	}

	/** @return string[] */
	public static function ddl( string $collate ): array {
		$t = array();
		foreach ( self::TABLES as $name ) {
			$t[ $name ] = self::table( $name );
		}

		return array(
			"CREATE TABLE {$t['languages']} (
  id smallint unsigned NOT NULL AUTO_INCREMENT,
  locale varchar(35) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  url_slug varchar(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL,
  hreflang varchar(35) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  hreflang_aliases varchar(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL DEFAULT '',
  name varchar(100) NOT NULL,
  native_name varchar(100) NOT NULL,
  direction tinyint unsigned NOT NULL DEFAULT 0,
  role tinyint unsigned NOT NULL,
  status tinyint unsigned NOT NULL DEFAULT 2,
  sort_order smallint NOT NULL DEFAULT 0,
  settings longtext DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY uq_locale (locale),
  UNIQUE KEY uq_url_slug (url_slug)
) $collate;",

			"CREATE TABLE {$t['fields']} (
  id smallint unsigned NOT NULL AUTO_INCREMENT,
  object_type tinyint unsigned NOT NULL,
  name varchar(191) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  format tinyint unsigned NOT NULL DEFAULT 1,
  mode tinyint unsigned NOT NULL DEFAULT 1,
  provider varchar(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY uq_field (object_type,name)
) $collate;",

			"CREATE TABLE {$t['sources']} (
  id bigint unsigned NOT NULL AUTO_INCREMENT,
  hash binary(16) NOT NULL,
  lang_id smallint unsigned NOT NULL,
  format tinyint unsigned NOT NULL DEFAULT 1,
  text mediumtext NOT NULL,
  chars int unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  last_used_at datetime DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY uq_hash (hash)
) $collate;",

			"CREATE TABLE {$t['translations']} (
  source_id bigint unsigned NOT NULL,
  lang_id smallint unsigned NOT NULL,
  context_id int unsigned NOT NULL DEFAULT 0,
  form tinyint unsigned NOT NULL DEFAULT 0,
  text mediumtext NOT NULL,
  status tinyint unsigned NOT NULL,
  engine varchar(32) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL,
  job_id bigint unsigned DEFAULT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (source_id,lang_id,context_id,form),
  KEY k_lang_status (lang_id,status),
  KEY k_lang_updated (lang_id,updated_at)
) $collate;",

			"CREATE TABLE {$t['object_fields']} (
  object_type tinyint unsigned NOT NULL,
  object_id bigint unsigned NOT NULL,
  field_id smallint unsigned NOT NULL,
  source_id bigint unsigned NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (object_type,object_id,field_id),
  KEY k_source (source_id)
) $collate;",

			"CREATE TABLE {$t['object_strings']} (
  object_type tinyint unsigned NOT NULL,
  object_id bigint unsigned NOT NULL,
  kind tinyint unsigned NOT NULL DEFAULT 0,
  source_id bigint unsigned NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (object_type,object_id,kind,source_id),
  KEY k_source (source_id)
) $collate;",

			"CREATE TABLE {$t['gettext_keys']} (
  id int unsigned NOT NULL AUTO_INCREMENT,
  key_hash binary(16) NOT NULL,
  domain varchar(191) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  source_id bigint unsigned NOT NULL,
  plural_source_id bigint unsigned DEFAULT NULL,
  last_seen date NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY uq_key (key_hash),
  KEY k_domain (domain),
  KEY k_source (source_id),
  KEY k_plural (plural_source_id)
) $collate;",

			"CREATE TABLE {$t['slugs']} (
  id bigint unsigned NOT NULL AUTO_INCREMENT,
  lang_id smallint unsigned NOT NULL,
  namespace varchar(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  parent_type tinyint unsigned NOT NULL DEFAULT 0,
  parent_id bigint unsigned NOT NULL DEFAULT 0,
  object_type tinyint unsigned NOT NULL,
  object_id bigint unsigned NOT NULL,
  slug varchar(200) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  is_current tinyint unsigned NOT NULL DEFAULT 1,
  status tinyint unsigned NOT NULL,
  source_hash binary(16) DEFAULT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY uq_route (lang_id,namespace,parent_type,parent_id,slug(191)),
  KEY k_object (object_type,object_id,lang_id,is_current),
  KEY k_lang_slug (lang_id,slug(191))
) $collate;",

			"CREATE TABLE {$t['queue']} (
  id bigint unsigned NOT NULL AUTO_INCREMENT,
  source_id bigint unsigned NOT NULL,
  lang_id smallint unsigned NOT NULL,
  kind tinyint unsigned NOT NULL DEFAULT 1,
  priority tinyint unsigned NOT NULL DEFAULT 5,
  state tinyint unsigned NOT NULL DEFAULT 0,
  attempts tinyint unsigned NOT NULL DEFAULT 0,
  claimed_by varchar(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL,
  claimed_until datetime DEFAULT NULL,
  context longtext DEFAULT NULL,
  last_error varchar(255) DEFAULT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY uq_job (source_id,lang_id,kind),
  KEY k_pick (state,priority,id),
  KEY k_pick_lang (state,lang_id,priority,id)
) $collate;",

			"CREATE TABLE {$t['jobs']} (
  id bigint unsigned NOT NULL AUTO_INCREMENT,
  engine varchar(32) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  model varchar(100) NOT NULL DEFAULT '',
  prompt_ver varchar(16) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL DEFAULT '',
  glossary_hash varchar(16) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL DEFAULT '',
  lang_id smallint unsigned NOT NULL,
  items int unsigned NOT NULL DEFAULT 0,
  chars_in int unsigned NOT NULL DEFAULT 0,
  tokens_in int unsigned NOT NULL DEFAULT 0,
  tokens_out int unsigned NOT NULL DEFAULT 0,
  tokens_cached int unsigned NOT NULL DEFAULT 0,
  cost_micros bigint unsigned NOT NULL DEFAULT 0,
  status tinyint unsigned NOT NULL DEFAULT 0,
  error varchar(255) DEFAULT NULL,
  raw_output longtext DEFAULT NULL,
  external_id varchar(191) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL,
  payload longtext DEFAULT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY k_created (created_at),
  KEY k_status (status)
) $collate;",

			"CREATE TABLE {$t['usage_daily']} (
  day date NOT NULL,
  engine varchar(32) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  lang_id smallint unsigned NOT NULL,
  chars bigint unsigned NOT NULL DEFAULT 0,
  words bigint unsigned NOT NULL DEFAULT 0,
  tokens_in bigint unsigned NOT NULL DEFAULT 0,
  tokens_out bigint unsigned NOT NULL DEFAULT 0,
  cost_micros bigint unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (day,engine,lang_id)
) $collate;",

			"CREATE TABLE {$t['glossary']} (
  id int unsigned NOT NULL AUTO_INCREMENT,
  source_lang_id smallint unsigned NOT NULL,
  term varchar(191) NOT NULL,
  case_sensitive tinyint unsigned NOT NULL DEFAULT 0,
  dnt tinyint unsigned NOT NULL DEFAULT 0,
  targets longtext DEFAULT NULL,
  note varchar(255) NOT NULL DEFAULT '',
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY k_term (source_lang_id,term)
) $collate;",

			"CREATE TABLE {$t['import_runs']} (
  id int unsigned NOT NULL AUTO_INCREMENT,
  source varchar(32) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  mode tinyint unsigned NOT NULL,
  started_at datetime NOT NULL,
  finished_at datetime DEFAULT NULL,
  stats longtext DEFAULT NULL,
  PRIMARY KEY  (id)
) $collate;",

			"CREATE TABLE {$t['import_map']} (
  source varchar(32) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  source_key varchar(191) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  checksum binary(16) NOT NULL,
  target_type tinyint unsigned NOT NULL,
  target_ref varchar(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL DEFAULT '',
  run_id int unsigned NOT NULL,
  PRIMARY KEY  (source,source_key)
) $collate;",

			"CREATE TABLE {$t['copies']} (
  object_type tinyint unsigned NOT NULL,
  object_id bigint unsigned NOT NULL,
  original_id bigint unsigned NOT NULL,
  lang_id smallint unsigned NOT NULL,
  source varchar(32) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  PRIMARY KEY  (object_type,object_id)
) $collate;",

			"CREATE TABLE {$t['page_texts']} (
  hash binary(16) NOT NULL,
  state tinyint unsigned NOT NULL DEFAULT 0,
  checked date NOT NULL,
  PRIMARY KEY  (hash),
  KEY k_checked (checked)
) $collate;",
			"CREATE TABLE {$t['number_shapes']} (
  shape binary(16) NOT NULL,
  source_id bigint unsigned NOT NULL,
  PRIMARY KEY  (shape,source_id),
  KEY k_source (source_id)
) $collate;",
			"CREATE TABLE {$t['redirects']} (
  path_hash binary(16) NOT NULL,
  path varchar(500) NOT NULL,
  object_type tinyint unsigned NOT NULL,
  object_id bigint unsigned NOT NULL,
  created date NOT NULL,
  PRIMARY KEY  (path_hash),
  KEY k_object (object_type,object_id)
) $collate;",
		);
	}

	private static function fill_number_shapes(): void {
		global $wpdb;
		$table = self::table( 'sources' );
		$after = 0;
		do {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, lang_id, format, text FROM %i WHERE id > %d AND format IN (%d, %d) ORDER BY id LIMIT 5000', $table, $after, Text::FORMAT_PLAIN, Text::FORMAT_HTML ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- plugin-owned table, one-time upgrade
			foreach ( (array) $rows as $row ) {
				$after = (int) $row->id;
				$shape = Text::number_shape( (string) $row->text );
				if ( $shape ) {
					$wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (shape, source_id) VALUES (%s, %d)', self::table( 'number_shapes' ), Text::shape_hash( $shape[0], (int) $row->format, (int) $row->lang_id ), (int) $row->id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- plugin-owned table, one-time upgrade
				}
			}
		} while ( 5000 === count( (array) $rows ) );
	}
}
