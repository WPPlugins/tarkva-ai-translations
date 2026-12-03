<?php

namespace TarkvaAit\Import\Linked;

use TarkvaAit\Data\Maintenance;
use TarkvaAit\Import\ImportMap;
use TarkvaAit\Import\ImportOptions;
use TarkvaAit\Import\ImportReport;
use TarkvaAit\Import\ImportSource;
use TarkvaAit\Import\TranslatePress\Writer;
use TarkvaAit\Language\Language;
use TarkvaAit\Plugin;
use TarkvaAit\Slug\Slug;
use TarkvaAit\Slug\SlugStore;
use TarkvaAit\Store\Exclusions;
use TarkvaAit\Store\FieldRegistry;
use TarkvaAit\Store\Schema;
use TarkvaAit\Store\Status;
use TarkvaAit\Store\Text;
use TarkvaAit\Store\TextStore;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- plugin-owned tables (Schema::table()); values always go through $wpdb->prepare().

final class LinkedSource implements ImportSource {
	private const BATCH = 200;

	private const LIVE = array( 'publish', 'private', 'future', 'inherit' );

	/** @var array<string, array{id:int, locale:string}> */
	private array $langs = array();

	private int $source_lang = 0;

	/** @var array<string, int> */
	private array $copy_of = array();

	public function __construct( private readonly Plugin $plugin, private readonly LinkedData $data ) {}

	public function id(): string {
		return $this->data->id();
	}

	public function label(): string {
		return $this->data->label();
	}

	public function detect(): bool {
		return $this->data->detect();
	}

	public function describe(): array {
		return $this->data->describe() + array( 'hidden_copies' => Copies::counts()[ $this->id() ] ?? 0 );
	}

	public function plan( ImportOptions $o, ?callable $progress = null ): ImportReport {
		return $this->execute( new ImportOptions( true, $o->langs, $o->limit, $o->force, $o->steps, $o->examples, $o->sync, $o->run_id ), $progress );
	}

	public function run( ImportOptions $o, ?callable $progress = null ): ImportReport {
		return $this->execute( $o, $progress );
	}

	public function verify(): array {
		global $wpdb;
		$out = array();
		foreach ( $this->data->languages() as $code => $l ) {
			if ( $code === $this->data->default_code() ) {
				continue;
			}
			$lang  = $this->match_language( $code, $l['locale'] );
			$out[] = array(
				'check'  => "language $code",
				'ok'     => null !== $lang,
				'detail' => $lang ? sprintf( '%s, URL slug %s', $lang->locale, (string) $lang->url_slug ) : 'not configured',
			);
		}
		$n     = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE source = %s', Schema::table( 'import_map' ), $this->id() ) );
		$out[] = array(
			'check'  => 'imported',
			'ok'     => $n > 0,
			'detail' => sprintf( '%d translations and slugs, %d copies hidden', $n, Copies::counts()[ $this->id() ] ?? 0 ),
		);
		return $out;
	}

	/** @param callable(string, int, int):void|null $progress */
	private function execute( ImportOptions $o, ?callable $progress ): ImportReport {
		$report = new ImportReport( $this->id(), $o->dry_run, $o->examples );
		$report->set( 'options', $o->to_array() );
		if ( ! $this->detect() ) {
			$report->error( 'No import data found on this site.' );
			$report->finish();
			return $report;
		}
		$report->set( 'detected', $this->describe() );
		if ( $this->data->is_active() ) {
			$report->warn( sprintf( '%s is still active. Deactivate it (do not delete it) once the import looks right: two translation plugins conflict.', $this->label() ) );
		}
		if ( ! $this->languages( $o, $report ) ) {
			$report->finish();
			return $report;
		}

		if ( $o->has_step( 'settings' ) ) {
			$kept = $this->data->kept();
			$report->set(
				'exclusions',
				array(
					'post_types' => Exclusions::add( Exclusions::POST_TYPES, array_diff( $kept['post_types'], FieldRegistry::page_first_types() ), $o->dry_run ),
					'taxonomies' => Exclusions::add( Exclusions::TAXONOMIES, $kept['taxonomies'], $o->dry_run ),
				)
			);
			$report->set( 'feeds', \TarkvaAit\Compat\ProductFeeds\FeedLanguage::overview( $this->plugin->registry()->all() ) );
		}

		$map    = new ImportMap( $this->id(), $o->run_id, $o->dry_run );
		$writer = new Writer( $this->plugin->get( 'text_store' ), $map, $report, $o->dry_run, $o->force );
		if ( $o->has_step( 'dictionary' ) || $o->has_step( 'slugs' ) ) {
			$this->posts( $o, $report, $writer, $progress );
			$this->terms( $o, $report, $writer );
		}
		if ( $o->has_step( 'dictionary' ) ) {
			$this->menus( $report, $writer );
		}
		if ( $o->has_step( 'gettext' ) ) {
			$this->strings( $report, $writer );
		}
		$writer->flush();
		if ( ! $o->dry_run ) {
			$this->plugin->get( 'slugs' )->flush();
			$report->set( 'dropped_jobs', Maintenance::drop_unused_jobs() );
		}
		$loose = array_diff( $this->data->other_language_posts(), $this->copy_ids() );
		if ( $loose ) {
			$report->warn( sprintf( '%d published posts exist only in another language (no original in the main language). They stay as they are and show as main-language content while this plugin is active; translate them into the main language or unpublish them. Examples (IDs): %s', count( $loose ), implode( ', ', array_slice( $loose, 0, 10 ) ) ) );
		}
		$report->set( 'import_map_writes', $map->writes() );
		$report->finish();
		return $report;
	}

	private function languages( ImportOptions $o, ImportReport $report ): bool {
		$registry = $this->plugin->registry();
		$all      = $this->data->languages();
		$default  = $this->data->default_code();
		$apply    = $o->has_step( 'settings' );
		$mode     = $this->data->url_mode();
		if ( ! $mode['directory'] ) {
			$report->warn( 'Its URLs do not use a language directory (e.g. /en/). This plugin does, so translated URLs will change: add redirects for important pages.' );
		} elseif ( $mode['default_in_directory'] ) {
			$report->warn( sprintf( 'The main language is served under /%s/ there; this plugin serves it at the site root, so those URLs will change.', $default ) );
		}

		$src_locale = $all[ $default ]['locale'] ?? '';
		$source     = $registry->source();
		if ( ! $source ) {
			$report->push( 'languages', array( 'locale' => $src_locale, 'role' => 'source', 'action' => $apply ? 'add' : 'missing' ) );
			if ( ! $apply ) {
				$report->error( 'No main language is set up yet: include the settings step.' );
				return false;
			}
			if ( ! $o->dry_run ) {
				try {
					$source = $registry->add( $src_locale, Language::ROLE_SOURCE );
				} catch ( \InvalidArgumentException $e ) {
					$report->error( "Main language $src_locale: " . $e->getMessage() );
					return false;
				}
			}
		} elseif ( ! self::same_language( $source->locale, $src_locale ) ) {
			$report->error( sprintf( 'This site\'s main language is %s but the originals there are in %s. Change the main language first.', $source->locale, $src_locale ) );
			return false;
		} else {
			$report->push( 'languages', array( 'locale' => $source->locale, 'role' => 'source', 'action' => 'exists' ) );
		}
		$this->source_lang = $source ? $source->id : 0;

		foreach ( $all as $code => $l ) {
			if ( $code === $default || ! $o->wants_lang( $l['locale'] ) ) {
				continue;
			}
			$lang = $this->match_language( (string) $code, $l['locale'] );
			if ( $lang ) {
				$diff = $lang->url_slug === (string) $code ? array() : array( 'url_slug' => (string) $lang->url_slug . ' (theirs: ' . $code . ')' );
				$report->push( 'languages', array( 'locale' => $lang->locale, 'role' => 'target', 'action' => $diff ? 'mismatch' : 'exists' ) + $diff );
				if ( $diff ) {
					$report->warn( sprintf( '%s uses the URL slug %s here and %s there: its old URLs will not open. Change the URL slug under Languages to keep them.', $lang->name, (string) $lang->url_slug, $code ) );
				}
				$this->langs[ (string) $code ] = array( 'id' => $lang->id, 'locale' => $lang->locale );
				continue;
			}
			$report->push( 'languages', array( 'locale' => $l['locale'], 'role' => 'target', 'action' => $apply ? 'add' : 'missing', 'url_slug' => (string) $code ) );
			if ( ! $apply ) {
				continue;
			}
			if ( $o->dry_run ) {
				$this->langs[ (string) $code ] = array( 'id' => 0, 'locale' => $l['locale'] );
				continue;
			}
			try {
				$lang                          = $registry->add( $l['locale'], Language::ROLE_TARGET, array( 'url_slug' => (string) $code, 'status' => Language::STATUS_ACTIVE ) );
				$this->langs[ (string) $code ] = array( 'id' => $lang->id, 'locale' => $lang->locale );
			} catch ( \InvalidArgumentException $e ) {
				$report->error( "Language {$l['locale']}: " . $e->getMessage() );
			}
		}
		$registry->flush();
		return true;
	}

	private function match_language( string $code, string $locale ): ?Language {
		$registry = $this->plugin->registry();
		$lang     = $registry->by_locale( $locale ) ?? $registry->by_url_slug( $code );
		return $lang && ! $lang->is_source() ? $lang : null;
	}

	private static function same_language( string $a, string $b ): bool {
		$p = static fn( string $l ) => strtolower( (string) preg_split( '/[_-]/', $l )[0] );
		return $a === $b || $p( $a ) === $p( $b );
	}

	/** @param callable(string, int, int):void|null $progress */
	private function posts( ImportOptions $o, ImportReport $report, Writer $writer, ?callable $progress ): void {
		$default = $this->data->default_code();
		$types   = FieldRegistry::post_types( true );
		$store   = $this->plugin->get( 'text_store' );
		$cd      = $this->plugin->get( 'change_detector' );
		$after   = 0;
		$done    = 0;
		while ( $groups = $this->data->post_groups( $after, self::BATCH ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition -- reads the next batch until none is left
			$copies = array();
			foreach ( $groups as $gid => $members ) {
				$after = max( $after, (int) $gid );
				++$done;
				if ( count( $members ) < 2 ) {
					continue;
				}
				$orig = isset( $members[ $default ] ) ? get_post( $members[ $default ] ) : null;
				if ( ! $orig ) {
					foreach ( $members as $code => $id ) {
						$report->skip( $this->langs[ $code ]['locale'] ?? (string) $code, 'no_original_in_main_language', 1, (string) get_the_title( $id ) );
					}
					continue;
				}
				if ( ! in_array( $orig->post_type, $types, true ) ) {
					continue;
				}
				$all_fields = FieldRegistry::post_fields( $orig->post_type );
				$fields = (array) apply_filters( 'tarkva_ait_post_fields_for_post', $all_fields, $orig );
				$synced = false;
				foreach ( $members as $code => $copy_id ) {
					if ( $code === $default || $copy_id === $orig->ID || ! isset( $this->langs[ $code ] ) ) {
						continue;
					}
					$lang = $this->langs[ $code ];
					$copy = get_post( $copy_id );
					if ( ! $copy ) {
						continue;
					}
					if ( ! in_array( $copy->post_status, self::LIVE, true ) ) {
						$report->skip( $lang['locale'], 'unpublished_translation', 1, $copy->post_title );
						continue;
					}
					$this->copy_of[ TextStore::OBJ_POST . ':' . $copy->ID ] = $orig->ID;
					if ( $o->has_step( 'dictionary' ) ) {
						if ( ! $writer->dry_run ) {
							$copies[] = array( $copy->ID, $orig->ID, $lang['id'] );
							$store->unlink_object( TextStore::OBJ_POST, $copy->ID );
							if ( ! $synced ) {
								$cd->sync_post( $orig );
								$synced = true;
							}
						}
						foreach ( $fields as $name => $format ) {
							$this->field( $report, $writer, $lang, (int) $format, $name, self::post_value( $orig, $name ), self::post_value( $copy, $name ) );
						}
						if ( isset( $all_fields['post_content'] ) && ! isset( $fields['post_content'] ) && '' !== trim( $copy->post_content ) ) {
							$report->skip( $lang['locale'], 'page_builder_layout_not_imported', 1, $orig->post_title );
						}
					}
					if ( $o->has_step( 'slugs' ) && is_post_type_viewable( $orig->post_type ) && ! in_array( $orig->post_type, array( 'attachment', 'nav_menu_item', 'wp_block' ), true ) ) {
						$this->slug( $report, $writer, $o->force, $lang, SlugStore::TYPE_POST, $orig->ID, (int) $orig->post_parent, SlugStore::post_namespace( $orig->post_type ), $orig->post_name, $copy->post_name, $orig->post_title );
					}
				}
			}
			if ( ! $writer->dry_run ) {
				Copies::add( TextStore::OBJ_POST, $copies, $this->id() );
			}
			$writer->flush();
			wp_cache_flush_runtime();
			if ( $progress ) {
				$progress( 'posts', $done, 0 );
			}
		}
	}

	private function terms( ImportOptions $o, ImportReport $report, Writer $writer ): void {
		$default = $this->data->default_code();
		$taxes   = FieldRegistry::taxonomies();
		$store   = $this->plugin->get( 'text_store' );
		$cd      = $this->plugin->get( 'change_detector' );
		$copies  = array();
		foreach ( $this->data->term_groups() as $members ) {
			$orig = isset( $members[ $default ] ) ? get_term( $members[ $default ] ) : null;
			if ( ! $orig instanceof \WP_Term || ! in_array( $orig->taxonomy, $taxes, true ) ) {
				continue;
			}
			$all_fields = FieldRegistry::term_fields( $orig->taxonomy );
			$fields = (array) apply_filters( 'tarkva_ait_term_fields_for_term', $all_fields, $orig );
			$synced = false;
			foreach ( $members as $code => $copy_id ) {
				if ( $code === $default || $copy_id === $orig->term_id || ! isset( $this->langs[ $code ] ) ) {
					continue;
				}
				$lang = $this->langs[ $code ];
				$copy = get_term( $copy_id );
				if ( ! $copy instanceof \WP_Term ) {
					continue;
				}
				$this->copy_of[ TextStore::OBJ_TERM . ':' . $copy->term_id ] = $orig->term_id;
				if ( $o->has_step( 'dictionary' ) ) {
					if ( ! $writer->dry_run ) {
						$copies[] = array( $copy->term_id, $orig->term_id, $lang['id'] );
						$store->unlink_object( TextStore::OBJ_TERM, $copy->term_id );
						if ( ! $synced ) {
							$cd->sync_term( $orig );
							$synced = true;
						}
					}
					foreach ( $fields as $name => $format ) {
						$this->field( $report, $writer, $lang, (int) $format, $name, self::term_value( $orig, $name ), self::term_value( $copy, $name ) );
					}
				}
				if ( $o->has_step( 'slugs' ) ) {
					$this->slug( $report, $writer, $o->force, $lang, SlugStore::TYPE_TERM, $orig->term_id, (int) $orig->parent, SlugStore::term_namespace( $orig->taxonomy ), $orig->slug, $copy->slug, $orig->name );
				}
			}
		}
		if ( ! $writer->dry_run ) {
			Copies::add( TextStore::OBJ_TERM, $copies, $this->id() );
		}
		$writer->flush();
	}

	private function menus( ImportReport $report, Writer $writer ): void {
		$default = $this->data->default_code();
		$cd      = $this->plugin->get( 'change_detector' );
		$copy_of = $this->copy_of;
		foreach ( $this->copy_rows() as $r ) {
			$copy_of[ $r->object_type . ':' . $r->object_id ] ??= (int) $r->original_id;
		}
		$target = static function ( \WP_Post $item ) use ( &$copy_of ): string {
			[ $type, $object, $object_id ] = self::menu_link( $item );
			if ( 'post_type_archive' === $type ) {
				return 'archive:' . $object;
			}
			$otype = 'taxonomy' === $type ? TextStore::OBJ_TERM : TextStore::OBJ_POST;
			return $type . ':' . ( $copy_of[ $otype . ':' . $object_id ] ?? $object_id );
		};
		foreach ( $this->data->menus() as $per_lang ) {
			if ( ! isset( $per_lang[ $default ] ) ) {
				continue;
			}
			$orig_items = (array) wp_get_nav_menu_items( $per_lang[ $default ], array( 'post_status' => 'any' ) );
			foreach ( $per_lang as $code => $menu_id ) {
				if ( $code === $default || ! isset( $this->langs[ $code ] ) ) {
					continue;
				}
				$by_target = array();
				$customs   = array();
				foreach ( (array) wp_get_nav_menu_items( $menu_id, array( 'post_status' => 'any' ) ) as $item ) {
					if ( 'custom' === self::menu_link( $item )[0] ) {
						$customs[] = $item;
						continue;
					}
					$by_target[ $target( $item ) ] = $item;
				}
				$custom_i = 0;
				foreach ( $orig_items as $item ) {
					$match = 'custom' === self::menu_link( $item )[0] ? ( $customs[ $custom_i++ ] ?? null ) : ( $by_target[ $target( $item ) ] ?? null );
					$label = (string) $item->post_title;
					if ( ! $match || '' === $label ) {
						continue;
					}
					$raw = get_post( $item->ID );
					if ( ! $writer->dry_run && $raw ) {
						$cd->sync_post( $raw );
					}
					$this->field( $report, $writer, $this->langs[ $code ], Text::FORMAT_PLAIN, 'post_title', $label, '' !== $match->post_title ? $match->post_title : self::linked_title( $match ) );
				}
			}
		}
		$writer->flush();
	}

	private function strings( ImportReport $report, Writer $writer ): void {
		foreach ( $this->data->strings() as $code => $pairs ) {
			if ( ! isset( $this->langs[ $code ] ) ) {
				continue;
			}
			$lang = $this->langs[ $code ];
			foreach ( $pairs as [ $original, $translation ] ) {
				$format = Text::format_of( $original );
				$norm   = Text::normalize( $original, $format );
				if ( ! Text::is_translatable( $norm ) ) {
					$report->skip( $lang['locale'], 'not_translatable', 1, $norm );
					continue;
				}
				$sid = $writer->source( $norm, $format, $this->source_lang );
				$writer->translation( $sid, $lang['id'], $lang['locale'], Text::normalize( $translation, $format ), Status::IMPORTED );
				$writer->unassigned( $sid );
				$report->add( $lang['locale'], ImportReport::UNASSIGNED, 1, mb_substr( $norm, 0, 60 ) );
			}
		}
		$writer->flush();
	}

	private function field( ImportReport $report, Writer $writer, array $lang, int $format, string $name, string $original, string $translation ): void {
		$norm = Text::normalize( $original, $format );
		if ( ( str_starts_with( $name, 'meta:' ) && preg_match( '/^[a-z0-9_.#\-]*$/', $norm ) ) || ! Text::is_translatable( $norm ) ) {
			return;
		}
		$tr = Text::normalize( $translation, $format );
		if ( '' === $tr ) {
			$report->skip( $lang['locale'], 'empty_translation', 1, $name );
			return;
		}
		$sid = $writer->source( $norm, $format, $this->source_lang );
		$writer->translation( $sid, $lang['id'], $lang['locale'], $tr, Status::IMPORTED );
		$report->add( $lang['locale'], ImportReport::MAPPED, 1, $name . ': ' . mb_substr( wp_strip_all_tags( $tr ), 0, 60 ) );
	}

	private function slug( ImportReport $report, Writer $writer, bool $force, array $lang, int $otype, int $oid, int $parent, string $ns, string $orig_slug, string $copy_slug, string $label ): void {
		global $wpdb;
		$slug = Slug::from_input( $copy_slug );
		if ( $slug->is_empty() || Slug::from_input( $orig_slug )->value === $slug->value ) {
			return;
		}
		if ( $writer->dry_run || ! $lang['id'] ) {
			$report->add( $lang['locale'], ImportReport::SLUGS, 1, $label . ' → ' . $slug->value );
			return;
		}
		$status  = SlugStore::STATUS_IMPORTED;
		$map_key = "slug:$otype:$oid:{$lang['locale']}:$ns";
		$map     = $writer->map();
		$map->load( "slug:$otype:$oid:" );
		$cur = $wpdb->get_row( $wpdb->prepare( 'SELECT slug, status FROM %i WHERE object_type = %d AND object_id = %d AND lang_id = %d AND namespace = %s AND is_current = 1 LIMIT 1', Schema::table( 'slugs' ), $otype, $oid, $lang['id'], $ns ) );
		if ( $cur && (string) $cur->slug === $slug->value ) {
			$report->add( $lang['locale'], ImportReport::UNCHANGED );
			$map->put( $map_key, ImportMap::checksum( $slug->value, $status ), ImportMap::T_SLUG, "$otype:$oid" );
			return;
		}
		if ( $cur && ! $force ) {
			$rec     = $map->get( $map_key );
			$ours    = null !== $rec && $rec[0] === ImportMap::checksum( (string) $cur->slug, (int) $cur->status );
			$machine = in_array( (int) $cur->status, array( SlugStore::STATUS_AUTO, SlugStore::STATUS_REVIEW, SlugStore::STATUS_IMPORTED ), true );
			if ( ! $ours && ! ( null === $rec && $machine ) ) {
				$report->add( $lang['locale'], ImportReport::KEPT_LOCAL_EDIT, 1, $label . ' ' . $cur->slug );
				return;
			}
		}
		if ( ! $this->plugin->get( 'slugs' )->save( $otype, $oid, $lang['id'], $ns, $slug, $status, $parent ) ) {
			$report->add( $lang['locale'], ImportReport::SLUG_CONFLICTS, 1, $label . ' → ' . $slug->value );
			return;
		}
		$map->put( $map_key, ImportMap::checksum( $slug->value, $status ), ImportMap::T_SLUG, "$otype:$oid" );
		$report->add( $lang['locale'], ImportReport::SLUGS, 1, $label . ' → ' . $slug->value );
	}

	/** @return array{0:string, 1:string, 2:int} */
	private static function menu_link( \WP_Post $item ): array {
		return array( (string) get_post_meta( $item->ID, '_menu_item_type', true ), (string) get_post_meta( $item->ID, '_menu_item_object', true ), (int) get_post_meta( $item->ID, '_menu_item_object_id', true ) );
	}

	private static function linked_title( \WP_Post $item ): string {
		[ $type, , $id ] = self::menu_link( $item );
		if ( 'taxonomy' === $type ) {
			$name = get_term_field( 'name', $id );
			return is_string( $name ) ? $name : '';
		}
		return 'post_type' === $type ? (string) get_post_field( 'post_title', $id, 'raw' ) : '';
	}

	private static function post_value( \WP_Post $post, string $name ): string {
		$v = str_starts_with( $name, 'meta:' ) ? get_post_meta( $post->ID, substr( $name, 5 ), true ) : ( $post->$name ?? '' );
		return is_string( $v ) ? $v : '';
	}

	private static function term_value( \WP_Term $term, string $name ): string {
		$v = str_starts_with( $name, 'meta:' ) ? get_term_meta( $term->term_id, substr( $name, 5 ), true ) : ( $term->$name ?? '' );
		return is_string( $v ) ? $v : '';
	}

	/** @return object[] */
	private function copy_rows(): array {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT object_type, object_id, original_id FROM %i WHERE source = %s', Schema::table( 'copies' ), $this->id() ) );
	}

	/** @return int[] */
	private function copy_ids(): array {
		$ids = array();
		foreach ( array_keys( $this->copy_of ) as $key ) {
			[ $type, $id ] = explode( ':', (string) $key );
			if ( TextStore::OBJ_POST === (int) $type ) {
				$ids[] = (int) $id;
			}
		}
		foreach ( $this->copy_rows() as $r ) {
			if ( TextStore::OBJ_POST === (int) $r->object_type ) {
				$ids[] = (int) $r->object_id;
			}
		}
		return $ids;
	}
}
