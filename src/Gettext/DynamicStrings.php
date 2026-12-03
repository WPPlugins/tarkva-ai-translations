<?php

namespace TarkvaAit\Gettext;

use TarkvaAit\Plugin;
use TarkvaAit\Queue\QueueStore;
use TarkvaAit\Routing\LinkTranslator;
use TarkvaAit\Routing\UrlRules;
use TarkvaAit\Store\Schema;
use TarkvaAit\Store\Status;
use TarkvaAit\Store\Text;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- plugin-owned tables (Schema::table()); values always go through $wpdb->prepare().

final class DynamicStrings {

	/** @var array<int, array<string, ?string>> */
	private array $maps = array();

	/** @var array<string, string> */
	private array $served = array();

	private ?LinkTranslator $links = null;

	/**
	 * @param string $domain
	 * @param int $object_type
	 * @param string $provider
	 * @param string[] $more_domains
	 */
	public function __construct(
		private readonly Plugin $plugin,
		private readonly string $domain,
		private readonly int $object_type,
		private readonly string $provider,
		private readonly array $more_domains = array(),
	) {}

	public function register(): void {
		foreach ( $this->domains() as $domain ) {
			add_filter( 'gettext_' . $domain, array( $this, 'gettext' ), 10, 2 );
			add_filter( 'gettext_with_context_' . $domain, array( $this, 'gettext' ), 10, 2 );
		}
		add_filter( 'tarkva_ait_gettext_record', array( $this, 'veto_record' ), 10, 3 );
	}

	/** @return string[] */
	private function domains(): array {
		return array_values( array_unique( array_merge( array( $this->domain ), $this->more_domains ) ) );
	}

	/** @param array<int, array<string, string>> $objects */
	public function sync( array $objects, string $field_prefix ): int {
		$source = $this->plugin->registry()->source();
		if ( ! $source ) {
			return 0;
		}
		$store  = $this->plugin->get( 'text_store' );
		$fields = $this->plugin->get( 'fields' );
		$queue  = $this->plugin->get( 'queue' );
		$count  = 0;
		$kept   = array();
		foreach ( $objects as $object_id => $values ) {
			foreach ( $values as $key => $text ) {
				$format = Text::format_of( $text );
				$fid    = $fields->id( $this->object_type, $field_prefix . $key, $format, $this->provider );
				if ( ! Text::is_translatable( Text::normalize( $text, $format ) ) ) {
					continue;
				}
				$sid = $store->source_id( $text, $format, $source->id );
				$store->link( $this->object_type, (int) $object_id, $fid, $sid );
				$kept[ (int) $object_id . ':' . $fid ] = true;
				++$count;
				foreach ( $this->plugin->registry()->targets() as $lang ) {
					if ( ! $store->translation( $sid, $lang->id ) && ! $this->carry_over( $text, $sid, $lang->id ) ) {
						$queue->enqueue( $sid, $lang->id, QueueStore::KIND_TEXT, QueueStore::PRIO_SHORT, array( 'type' => 'string', 'domain' => $this->domain, 'field' => $field_prefix . $key ) );
					}
				}
			}
		}
		global $wpdb;
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT object_id, field_id FROM %i WHERE object_type = %d', Schema::table( 'object_fields' ), $this->object_type ) );
		foreach ( $rows as $r ) {
			if ( ! isset( $kept[ (int) $r->object_id . ':' . (int) $r->field_id ] ) ) {
				$store->unlink( $this->object_type, (int) $r->object_id, (int) $r->field_id );
			}
		}
		$this->maps = array();
		return $count;
	}

	private function carry_over( string $text, int $sid, int $lang_id ): bool {
		global $wpdb;
		$hashes = array();
		foreach ( array( Text::FORMAT_PLAIN, Text::FORMAT_HTML, Text::FORMAT_PRINTF ) as $format ) {
			$hashes[] = Text::hash( Text::normalize( $text, $format ), $format, 0 );
		}
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT t.text, t.status FROM %i s JOIN %i t ON t.source_id = s.id AND t.lang_id = %d AND t.context_id = 0 AND t.form = 0 AND t.status IN (%d,%d,%d) WHERE s.lang_id = 0 AND s.hash IN (%s,%s,%s) ORDER BY t.status DESC LIMIT 1', Schema::table( 'sources' ), Schema::table( 'translations' ), $lang_id, Status::HUMAN, Status::LOCKED, Status::IMPORTED, $hashes[0], $hashes[1], $hashes[2] ) );
		return is_object( $row ) && '' !== (string) $row->text && $this->plugin->get( 'text_store' )->save_translation( $sid, $lang_id, (string) $row->text, (int) $row->status );
	}

	public function gettext( mixed $translation, mixed $text = '' ): mixed {
		if ( ! is_string( $translation ) || ! is_string( $text ) || '' === $text ) {
			return $translation;
		}
		$out = $this->translate( $text );
		return null === $out || ( $out === $text && $translation !== $text ) ? $translation : $out;
	}

	public function translate( string $text ): ?string {
		$lang = $this->plugin->context()->current();
		if ( ! $lang || $lang->is_source() ) {
			return null;
		}
		$map  = $this->map( $lang->id );
		$norm = $this->norm( $text );
		if ( ! array_key_exists( $norm, $map ) ) {
			return null;
		}
		$key = $lang->id . '|' . $norm;
		if ( ! isset( $this->served[ $key ] ) ) {
			$out                 = isset( $map[ $norm ] ) ? \TarkvaAit\Store\Kses::html( (string) $map[ $norm ], $text ) : $text;
			$this->served[ $key ] = str_contains( $out, 'href' ) ? $this->localize_links( $out, $lang ) : $out;
		}
		return $this->served[ $key ];
	}

	public function is_known( string $text ): bool {
		$lang = $this->plugin->context()->current();
		if ( ! $lang || $lang->is_source() ) {
			return false;
		}
		$map  = $this->map( $lang->id );
		$norm = $this->norm( $text );
		return array_key_exists( $norm, $map ) || in_array( $norm, $map, true );
	}

	/** @param mixed ...$rest */
	public function veto_record( mixed $record, mixed $msgid = '', mixed $domain = '', mixed ...$rest ): mixed {
		if ( ! $record || ! in_array( $domain, $this->domains(), true ) || ! is_string( $msgid ) ) {
			return $record;
		}
		return $this->is_known( $msgid ) ? false : $record;
	}

	/** @return array<string, ?string> */
	private function map( int $lang_id ): array {
		if ( isset( $this->maps[ $lang_id ] ) ) {
			return $this->maps[ $lang_id ];
		}
		$ckey   = \TarkvaAit\Store\Cache::key( (string) $lang_id, 'ds', (string) $this->object_type );
		$cached = \TarkvaAit\Store\Cache::get( $ckey );
		if ( is_array( $cached ) ) {
			return $this->maps[ $lang_id ] = $cached;
		}
		global $wpdb;
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT s.text AS src, t.text AS tr FROM %i f JOIN %i s ON s.id = f.source_id LEFT JOIN %i t ON t.source_id = f.source_id AND t.lang_id = %d AND t.context_id = 0 AND t.form = 0 AND t.status IN (1,2,3,4,5) WHERE f.object_type = %d', Schema::table( 'object_fields' ), Schema::table( 'sources' ), Schema::table( 'translations' ), $lang_id, $this->object_type ) );
		$map  = array();
		foreach ( $rows as $r ) {
			$src = $this->norm( (string) $r->src );
			$map[ $src ] = null !== $r->tr ? (string) $r->tr : ( $map[ $src ] ?? null );
		}
		\TarkvaAit\Store\Cache::set( $ckey, $map );
		return $this->maps[ $lang_id ] = $map;
	}

	private function norm( string $text ): string {
		return Text::normalize( $text, Text::format_of( $text ) );
	}

	private function localize_links( string $html, \TarkvaAit\Language\Language $lang ): string {
		try {
			$this->links ??= new LinkTranslator( $this->plugin->registry(), $this->plugin->get( 'links' ) );
			$links = $this->links;
			return UrlRules::rewrite_hrefs( $html, static fn( string $url ): ?string => $links->translate( $url, $lang ) );
		} catch ( \Throwable ) {
			return $html;
		}
	}

}
