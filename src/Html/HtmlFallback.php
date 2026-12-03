<?php

namespace TarkvaAit\Html;

use TarkvaAit\Core\Module;
use TarkvaAit\Language\Language;
use TarkvaAit\Plugin;
use TarkvaAit\Queue\QueueStore;
use TarkvaAit\Store\Text;
use TarkvaAit\Store\TextStore;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- plugin-owned tables (Schema::table()); values always go through $wpdb->prepare().

final class HtmlFallback implements Module {
	public const KIND = 2;

	private const MAX_RECORDS_PER_REQUEST = 1000;

	private const BLOCK = 'address|article|aside|blockquote|dd|div|dl|dt|fieldset|figcaption|figure|footer|form|h[1-6]|header|hr|li|main|nav|ol|p|pre|section|table|tbody|td|tfoot|th|thead|tr|ul|br|option|label|button|summary|details';

	private Plugin $plugin;

	private int $recorded = 0;

	public function register( Plugin $plugin ): void {
		$this->plugin = $plugin;
	}

	private function lang(): ?Language {
		$lang = $this->plugin->context()->current();
		return $lang && ! $lang->is_source() && ( ! is_admin() || wp_doing_ajax() ) ? $lang : null;
	}

	private static function public_view(): bool {
		return 'GET' === \TarkvaAit\Core\Request::method() && ! is_user_logged_in() && ! wp_doing_ajax() && ! is_search() && ! is_404() && ! is_preview();
	}

	/** @param bool|null $record */
	public function translate( string $html, string $region, ?bool $record = null ): string {
		$lang   = $this->lang();
		$source = $this->plugin->registry()->source();
		if ( ! $lang || ! $source || '' === trim( $html ) ) {
			return $html;
		}
		$segments = self::segments( $html );
		if ( ! $segments ) {
			return $html;
		}
		$store = $this->plugin->get( 'text_store' );
		$found = $store->translations_any_format( array_column( $segments, 'text' ), $source->id, $lang->id );
		$out   = '';
		$pos   = 0;
		$new   = array();
		foreach ( $segments as $seg ) {
			$norm = Text::normalize( $seg['text'], Text::FORMAT_HTML );
			$out .= substr( $html, $pos, $seg['start'] - $pos );
			$out .= $seg['lead'] . ( isset( $found[ $norm ] ) ? \TarkvaAit\Store\Kses::html( (string) $found[ $norm ], $seg['core'] ) : $seg['core'] ) . $seg['trail'];
			$pos  = $seg['start'] + strlen( $seg['raw'] );
			if ( ! isset( $found[ $norm ] ) ) {
				$new[] = $norm;
			}
		}
		$out .= substr( $html, $pos );
		if ( $new && ( $record ?? self::public_view() ) ) {
			$this->record( $new, $region, $source->id );
		}
		return $out === $html ? $html : \TarkvaAit\Store\Kses::html( $out, $html );
	}

	public function translate_raw( string $text, string $region ): string {
		if ( '' === trim( $text ) || ! $this->lang() ) {
			return $text;
		}
		return $this->plugin->get( 'text_store' )->quietly(
			function () use ( $text, $region ): string {
				$shown = \TarkvaAit\Store\ShownText::shown( $text );
				$done  = $this->translate( $shown, $region, false );
				if ( $done !== $shown ) {
					return \TarkvaAit\Store\Kses::script( \TarkvaAit\Store\ShownText::as_raw( $done, $text ), $text );
				}
				return $this->translate( $text, $region, false );
			}
		);
	}

	/** @return array<int, array{start:int, raw:string, lead:string, core:string, trail:string, text:string}> */
	public static function segments( string $html ): array {
		$out   = array();
		$parts = preg_split( '#(<(?:script|style|textarea|svg)\b.*?</(?:script|style|textarea|svg)>|<!--.*?-->|<input\b[^>]*\btype\s*=\s*["\']?hidden[^>]*>|</?(?:' . self::BLOCK . ')\b[^>]*>)#is', $html, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_OFFSET_CAPTURE ) ?: array();
		foreach ( $parts as $i => [ $raw, $start ] ) {
			if ( 1 === $i % 2 || '' === trim( $raw ) ) {
				continue;
			}
			$core = trim( $raw );
			if ( ! Text::is_translatable( $core ) && ! \TarkvaAit\Pipeline\Worker::attribute_texts( $core ) ) {
				continue;
			}
			$lead  = substr( $raw, 0, strlen( $raw ) - strlen( ltrim( $raw ) ) );
			$trail = substr( $raw, strlen( rtrim( $raw ) ) );
			$out[] = array( 'start' => $start, 'raw' => $raw, 'lead' => $lead, 'core' => $core, 'trail' => $trail, 'text' => $core );
		}
		return $out;
	}

	/** @param string[] $texts */
	private function record( array $texts, string $region, int $source_lang_id ): void {
		if ( $this->recorded >= self::MAX_RECORDS_PER_REQUEST ) {
			return;
		}
		$texts = array_slice( array_unique( $texts ), 0, self::MAX_RECORDS_PER_REQUEST - $this->recorded );
		$junk  = \TarkvaAit\Import\JunkFilter::shared();
		$texts = array_filter(
			$texts,
			static fn( $t ) => ( null === $junk->check_source( $t ) || \TarkvaAit\Pipeline\Worker::attribute_texts( $t ) ) && ! \TarkvaAit\Store\RecordingGuard::volatile( $t ) && ! wp_cache_get( 'html:' . md5( $region . "\0" . $t ), 'tarkva_ait' ) && (bool) apply_filters( 'tarkva_ait_html_record', true, $t, $region )
		);
		if ( ! $texts ) {
			return;
		}
		$store = $this->plugin->get( 'text_store' );
		$queue = $this->plugin->get( 'queue' );
		$fresh = count( array_filter( $texts, static fn( string $t ): bool => 0 === $store->source_id_by_hash( Text::hash( $t, Text::FORMAT_HTML, $source_lang_id ) ) ) );
		if ( $fresh && ! \TarkvaAit\Store\RecordingGuard::allow( $region, $fresh ) ) {
			return;
		}
		$ids   = array();
		foreach ( $texts as $t ) {
			$sid   = $store->source_id( $t, Text::FORMAT_HTML, $source_lang_id );
			$ids[] = $sid;
			foreach ( $this->plugin->registry()->targets() as $lang ) {
				if ( ! $store->translation( $sid, $lang->id ) ) {
					$queue->enqueue_once( $sid, $lang->id, QueueStore::KIND_TEXT, QueueStore::PRIO_SHORT, array( 'type' => 'html', 'field' => $region ) );
				}
			}
			wp_cache_set( 'html:' . md5( $region . "\0" . $t ), 1, 'tarkva_ait', DAY_IN_SECONDS );
		}
		$this->recorded += count( $texts );
		global $wpdb;
		$object_id = (int) crc32( $region );
		$existing  = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT source_id FROM %i WHERE object_type = %d AND object_id = %d AND kind = %d', \TarkvaAit\Store\Schema::table( 'object_strings' ), TextStore::OBJ_EXT, $object_id, self::KIND ) ) );
		if ( array_diff( $ids, $existing ) ) {
			$store->set_object_strings( TextStore::OBJ_EXT, $object_id, self::KIND, array_merge( $existing, $ids ) );
		}
	}
}
