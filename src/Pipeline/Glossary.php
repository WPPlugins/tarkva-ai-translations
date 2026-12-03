<?php

namespace TarkvaAit\Pipeline;

use TarkvaAit\Store\Schema;
use TarkvaAit\Store\Status;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- plugin-owned tables (Schema::table()); values always go through $wpdb->prepare().

final class Glossary {

	public const KEEP_HOOK = 'tarkva_ait_glossary_keep';

	public const KEEP_ALL_HOOK = 'tarkva_ait_glossary_keep_all';

	/** @var array<int, object[]>|null */
	private ?array $rows = null;

	/** @return object[] */
	public function all( int $source_lang_id ): array {
		if ( null === $this->rows ) {
			global $wpdb;
			$this->rows = array();
			foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY CHAR_LENGTH(term) DESC', Schema::table( 'glossary' ) ) ) as $r ) {
				$r->targets                               = json_decode( (string) $r->targets, true ) ?: array();
				$this->rows[ (int) $r->source_lang_id ][] = $r;
			}
		}
		return $this->rows[ $source_lang_id ] ?? array();
	}

	/** @return string[] */
	public function dnt_terms( int $source_lang_id ): array {
		$out = array();
		foreach ( $this->all( $source_lang_id ) as $r ) {
			if ( (int) $r->dnt ) {
				$out[] = (string) $r->term;
			}
		}
		return $out;
	}

	/** @return array<int, array{term:string, target:?string, dnt:bool, note:string}> */
	public function matches( string $text, int $source_lang_id, string $target_locale ): array {
		$out   = array();
		$plain = mb_strtolower( wp_strip_all_tags( $text ) );
		foreach ( $this->all( $source_lang_id ) as $r ) {
			$term = mb_strtolower( (string) $r->term );
			if ( '' === $term ) {
				continue;
			}
			$stem    = mb_strlen( $term ) > 5 ? mb_substr( $term, 0, max( 4, mb_strlen( $term ) - 2 ) ) : $term;
			$pattern = '/(?<![\p{L}\p{N}])' . preg_quote( $stem, '/' ) . ( $stem === $term ? '(?![\p{L}\p{N}])' : '' ) . '/u';
			if ( ! preg_match( $pattern, $plain ) ) {
				continue;
			}
			$targets = (array) $r->targets;
			$target  = $targets[ $target_locale ] ?? $targets[ strtok( $target_locale, '_' ) ] ?? null;
			$out[]   = array(
				'term'   => (string) $r->term,
				'target' => (int) $r->dnt ? (string) $r->term : ( is_string( $target ) && '' !== $target ? $target : null ),
				'dnt'    => (bool) (int) $r->dnt,
				'note'   => (string) $r->note,
			);
		}
		return $out;
	}

	public function keep_everywhere( string $term, int $source_lang_id, bool $by_hand = true ): int {
		global $wpdb;
		$term = trim( $term );
		if ( '' === $term ) {
			return 0;
		}
		$plugin  = \TarkvaAit\Plugin::instance();
		$store   = $plugin->get( 'text_store' );
		$queue   = $plugin->get( 'queue' );
		$plain   = static fn( string $text ): string => trim( html_entity_decode( wp_strip_all_tags( $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		$word    = '/(?<![\p{L}\p{N}])' . preg_quote( $term, '/' ) . '(?![\p{L}\p{N}])/iu';
		$like    = '%' . $wpdb->esc_like( $term ) . '%';
		$after   = 0;
		$changed = 0;
		do {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- plugin-owned table, batches of a background job
			$sources = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT id, text FROM %i WHERE id > %d AND lang_id IN (%d, 0) AND text LIKE %s ORDER BY id LIMIT 500', Schema::table( 'sources' ), $after, $source_lang_id, $like ) );
			foreach ( $sources as $source ) {
				$after = (int) $source->id;
				$text  = $plain( (string) $source->text );
				if ( ! preg_match( $word, $text ) ) {
					continue;
				}
				$whole = 0 === mb_strlen( (string) preg_replace( $word, '', $text ) );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- plugin-owned table, batches of a background job
				foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT lang_id, text, status FROM %i WHERE source_id = %d AND context_id = 0 AND form = 0', Schema::table( 'translations' ), $after ) ) as $row ) {
					$status = (int) $row->status;
					if ( Status::LOCKED === $status || (string) $row->text === (string) $source->text ) {
						continue;
					}
					if ( $whole ) {
						if ( $by_hand || Status::HUMAN !== $status ) {
							$store->save_translation( $after, (int) $row->lang_id, (string) $source->text, Status::HUMAN, 'glossary', null, 0, 0, true );
							$queue->close_text( $after, (int) $row->lang_id );
							++$changed;
						}
					} elseif ( $by_hand && Status::HUMAN !== $status && ! preg_match( $word, $plain( (string) $row->text ) ) ) {
						$queue->retranslate( $after, (int) $row->lang_id );
						++$changed;
					}
				}
			}
		} while ( $sources );
		return $changed;
	}

	public function keep_all( int $source_lang_id ): void {
		foreach ( $this->dnt_terms( $source_lang_id ) as $term ) {
			$this->keep_everywhere( (string) $term, $source_lang_id, false );
		}
	}

	public function version( int $source_lang_id ): string {
		return substr( hash( 'xxh64', wp_json_encode( $this->all( $source_lang_id ) ) ), 0, 16 );
	}

	/** @param array<string,string> $targets */
	public function add( int $source_lang_id, string $term, bool $dnt, array $targets = array(), string $note = '' ): void {
		global $wpdb;
		$wpdb->insert(
			Schema::table( 'glossary' ),
			array(
				'source_lang_id' => $source_lang_id,
				'term'           => $term,
				'case_sensitive' => 0,
				'dnt'            => $dnt ? 1 : 0,
				'targets'        => wp_json_encode( $targets ),
				'note'           => $note,
				'updated_at'     => current_time( 'mysql', true ),
			)
		);
		$this->rows = null;
	}
}
