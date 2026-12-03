<?php

namespace TarkvaAit\Store;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- plugin-owned tables (Schema::table()); values always go through $wpdb->prepare().

final class TextStore {

	public const OBJ_POST   = 1;
	public const OBJ_TERM   = 2;
	public const OBJ_OPTION = 3;
	public const OBJ_EXT    = 9;

	public const OBJ_WC_ATTRIBUTE   = 10;
	public const OBJ_PRODUCT_FILTER = 11;
	public const OBJ_LOYALTY        = 12;
	public const OBJ_RETAINFUL      = 13;
	public const OBJ_WC_TAX_RATE    = 14;

	private int $quiet = 0;

	/**
	 * @template T
	 * @param callable(): T $fn
	 * @return T
	 */
	public function quietly( callable $fn ): mixed {
		++$this->quiet;
		try {
			return $fn();
		} finally {
			--$this->quiet;
		}
	}

	public static function type_label( int $type ): string {
		$labels = array(
			self::OBJ_POST           => __( 'Post', 'tarkva-ai-translations' ),
			self::OBJ_TERM           => __( 'Term', 'tarkva-ai-translations' ),
			self::OBJ_OPTION         => __( 'Setting', 'tarkva-ai-translations' ),
			self::OBJ_EXT            => __( 'Other', 'tarkva-ai-translations' ),
			self::OBJ_WC_ATTRIBUTE   => __( 'Product attribute', 'tarkva-ai-translations' ),
			self::OBJ_PRODUCT_FILTER => __( 'Product filter', 'tarkva-ai-translations' ),
			self::OBJ_LOYALTY        => __( 'Loyalty program', 'tarkva-ai-translations' ),
			self::OBJ_RETAINFUL      => __( 'Cart recovery', 'tarkva-ai-translations' ),
			self::OBJ_WC_TAX_RATE    => __( 'Tax rate', 'tarkva-ai-translations' ),
		);
		$labels = (array) apply_filters( 'tarkva_ait_object_type_labels', $labels );
		return (string) ( $labels[ $type ] ?? sprintf( /* translators: %d: object type id */ __( 'Type %d', 'tarkva-ai-translations' ), $type ) );
	}

	public function source_id( string $text, int $format, int $lang_id ): int {
		global $wpdb;
		$norm  = Text::normalize( $text, $format );
		$hash  = Text::hash( $norm, $format, $lang_id );
		$table = Schema::table( 'sources' );
		$id    = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE hash = %s', $table, $hash ) );
		if ( $id ) {
			return (int) $id;
		}
		$now = current_time( 'mysql', true );
		$fresh = $wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (hash, lang_id, format, text, chars, created_at, last_used_at) VALUES (%s, %d, %d, %s, %d, %s, %s)', $table, $hash, $lang_id, $format, $norm, mb_strlen( $norm ), $now, $now ) );
		$id = (int) ( $wpdb->insert_id ?: $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE hash = %s', $table, $hash ) ) );
		$shape = $fresh && in_array( $format, array( Text::FORMAT_PLAIN, Text::FORMAT_HTML ), true ) ? Text::number_shape( $norm ) : null;
		if ( $shape ) {
			$wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (shape, source_id) VALUES (%s, %d)', Schema::table( 'number_shapes' ), Text::shape_hash( $shape[0], $format, $lang_id ), $id ) );
		}
		return $id;
	}

	/**
	 * @param string[] $texts
	 * @return array<string, string>
	 */
	public function number_variants( array $texts, int $format, int $source_lang_id, \TarkvaAit\Language\Language $target ): array {
		global $wpdb;
		$by_hash = array();
		foreach ( array_unique( $texts ) as $text ) {
			$shape = Text::number_shape( (string) $text );
			if ( $shape ) {
				$by_hash[ Text::shape_hash( $shape[0], $format, $source_lang_id ) ][ (string) $text ] = $shape[1];
			}
		}
		$out = array();
		foreach ( array_chunk( array_keys( $by_hash ), 200 ) as $chunk ) {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT x.shape, s.text, t.text tr FROM %i x JOIN %i s ON s.id = x.source_id JOIN %i t ON t.source_id = s.id AND t.lang_id = %d AND t.context_id = 0 AND t.form = 0 AND t.status IN (1,2,3,4) WHERE x.shape IN (' . implode( ',', array_fill( 0, count( $chunk ), '%s' ) ) . ') LIMIT 2000', array_merge( array( Schema::table( 'number_shapes' ), Schema::table( 'sources' ), Schema::table( 'translations' ), $target->id ), $chunk ) ) ); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- only %s placeholders, one per shape
			foreach ( (array) $rows as $row ) {
				$old = Text::number_shape( (string) $row->text );
				foreach ( $by_hash[ (string) $row->shape ] ?? array() as $text => $new ) {
					if ( $old && ! isset( $out[ $text ] ) && count( $old[1] ) === count( $new ) && $target->same_word_forms( $old[1], $new ) ) {
						$swapped = Text::swap_numbers( (string) $row->tr, $old[1], $new );
						if ( null !== $swapped ) {
							$out[ $text ] = $swapped;
						}
					}
				}
			}
		}
		return $out;
	}

	public function source_id_by_hash( string $hash ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE hash = %s', Schema::table( 'sources' ), $hash ) );
	}

	public function source( int $source_id ): ?object {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', Schema::table( 'sources' ), $source_id ) ) ?: null;
	}

	public function link( int $object_type, int $object_id, int $field_id, int $source_id ): int {
		global $wpdb;
		$table = Schema::table( 'object_fields' );
		$prev  = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT source_id FROM %i WHERE object_type = %d AND object_id = %d AND field_id = %d', $table, $object_type, $object_id, $field_id ) );
		if ( $prev === $source_id ) {
			return $prev;
		}
		$wpdb->replace(
			$table,
			array(
				'object_type' => $object_type,
				'object_id'   => $object_id,
				'field_id'    => $field_id,
				'source_id'   => $source_id,
				'updated_at'  => current_time( 'mysql', true ),
			)
		);
		do_action( 'tarkva_ait_object_linked', $object_type, $object_id );
		$this->released( array( $prev ) );
		return $prev;
	}

	public function unlink( int $object_type, int $object_id, int $field_id ): void {
		global $wpdb;
		$where = array( 'object_type' => $object_type, 'object_id' => $object_id, 'field_id' => $field_id );
		$prev  = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT source_id FROM %i WHERE object_type = %d AND object_id = %d AND field_id = %d', Schema::table( 'object_fields' ), $object_type, $object_id, $field_id ) );
		$wpdb->delete( Schema::table( 'object_fields' ), $where );
		$this->released( array( $prev ) );
	}

	public function unlink_object( int $object_type, int $object_id ): void {
		global $wpdb;
		$prev = array();
		foreach ( array( 'object_fields', 'object_strings' ) as $table ) {
			$prev = array_merge( $prev, $wpdb->get_col( $wpdb->prepare( 'SELECT source_id FROM %i WHERE object_type = %d AND object_id = %d', Schema::table( $table ), $object_type, $object_id ) ) );
			$wpdb->delete( Schema::table( $table ), array( 'object_type' => $object_type, 'object_id' => $object_id ) );
		}
		$this->released( $prev );
	}

	/** @param array<int|string> $source_ids */
	private function released( array $source_ids ): void {
		global $wpdb;
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $source_ids ) ) ) );
		foreach ( array_chunk( $ids, 500 ) as $chunk ) {
			$wpdb->query(
				// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- a list of %d placeholders
				$wpdb->prepare(
					'DELETE q FROM %i q WHERE q.source_id IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ') AND q.state IN (0,3,4) AND q.kind = %d
					 AND NOT EXISTS (SELECT 1 FROM %i f WHERE f.source_id = q.source_id)
					 AND NOT EXISTS (SELECT 1 FROM %i o WHERE o.source_id = q.source_id)
					 AND NOT EXISTS (SELECT 1 FROM %i g WHERE g.source_id = q.source_id)',
					array_merge( array( Schema::table( 'queue' ) ), $chunk, array( \TarkvaAit\Queue\QueueStore::KIND_TEXT, Schema::table( 'object_fields' ), Schema::table( 'object_strings' ), Schema::table( 'gettext_keys' ) ) )
				)
			);
		}
	}

	public function translation( int $source_id, int $lang_id, int $context_id = 0, int $form = 0 ): ?object {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE source_id = %d AND lang_id = %d AND context_id = %d AND form = %d', Schema::table( 'translations' ), $source_id, $lang_id, $context_id, $form ) ) ?: null;
	}

	/** @return bool */
	public function save_translation( int $source_id, int $lang_id, string $text, int $status, ?string $engine = null, ?int $job_id = null, int $context_id = 0, int $form = 0, bool $force = false ): bool {
		global $wpdb;
		$existing = $this->translation( $source_id, $lang_id, $context_id, $form );
		if ( ! $force && $existing && Status::MACHINE === $status && ! in_array( (int) $existing->status, Status::MT_OVERWRITABLE, true ) ) {
			return false;
		}
		if ( str_contains( $text, '<' ) ) {
			$source = $this->source( $source_id );
			$text   = $source && Text::FORMAT_JSON !== (int) $source->format ? Kses::filter( $text, (string) $source->text ) : $text;
		}
		$wpdb->replace(
			Schema::table( 'translations' ),
			array(
				'source_id'  => $source_id,
				'lang_id'    => $lang_id,
				'context_id' => $context_id,
				'form'       => $form,
				'text'       => $text,
				'status'     => $status,
				'engine'     => $engine,
				'job_id'     => $job_id,
				'updated_at' => current_time( 'mysql', true ),
			)
		);
		do_action( 'tarkva_ait_translation_saved', $source_id, $lang_id, $status, $context_id, $form );
		return true;
	}

	public function delete_translation( int $source_id, int $lang_id, int $context_id = 0 ): bool {
		global $wpdb;
		$gone = (int) $wpdb->delete( Schema::table( 'translations' ), array( 'source_id' => $source_id, 'lang_id' => $lang_id, 'context_id' => $context_id ) );
		if ( $gone ) {
			do_action( 'tarkva_ait_translation_deleted', $source_id, $lang_id, $context_id );
		}
		return $gone > 0;
	}

	/** @return array<int, array{0:int,1:int}> */
	public function objects_using( int $source_id ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT object_type, object_id FROM %i WHERE source_id = %d', Schema::table( 'object_fields' ), $source_id ) );
		return array_map( static fn( $r ) => array( (int) $r->object_type, (int) $r->object_id ), $rows );
	}

	/**
	 * @param int[] $ids
	 * @return array<int, array<int, string>>
	 */
	public function load_objects( int $object_type, array $ids, int $lang_id ): array {
		global $wpdb;
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ), static fn( $i ) => $i >= 0 ) ) );
		if ( ! $ids ) {
			return array();
		}
		$of   = Schema::table( 'object_fields' );
		$tr   = Schema::table( 'translations' );
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT f.object_id, f.field_id, t.text FROM %i f JOIN %i t ON t.source_id = f.source_id AND t.lang_id = %d AND t.context_id = 0 AND t.form = 0 AND t.status IN (1,2,3,4,5) WHERE f.object_type = %d AND f.object_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( $of, $tr, $lang_id, $object_type ), $ids ) ) );
		$out  = array();
		foreach ( $rows as $r ) {
			$out[ (int) $r->object_id ][ (int) $r->field_id ] = (string) $r->text;
		}
		return $out;
	}

	/** @return array<int, array<int, string>> */
	public function load_all( int $object_type, int $lang_id ): array {
		global $wpdb;
		$of   = Schema::table( 'object_fields' );
		$tr   = Schema::table( 'translations' );
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT f.object_id, f.field_id, t.text FROM %i f JOIN %i t ON t.source_id = f.source_id AND t.lang_id = %d AND t.context_id = 0 AND t.form = 0 AND t.status IN (1,2,3,4,5) WHERE f.object_type = %d', $of, $tr, $lang_id, $object_type ) );
		$out  = array();
		foreach ( $rows as $r ) {
			$out[ (int) $r->object_id ][ (int) $r->field_id ] = (string) $r->text;
		}
		return $out;
	}

	/** @param int[] $source_ids */
	public function set_object_strings( int $object_type, int $object_id, int $kind, array $source_ids ): void {
		global $wpdb;
		$table = Schema::table( 'object_strings' );
		$prev  = $wpdb->get_col( $wpdb->prepare( 'SELECT source_id FROM %i WHERE object_type = %d AND object_id = %d AND kind = %d', $table, $object_type, $object_id, $kind ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE object_type = %d AND object_id = %d AND kind = %d', $table, $object_type, $object_id, $kind ) );
		$this->add_object_strings( $object_type, $object_id, $kind, $source_ids );
		$this->released( array_diff( array_map( 'intval', $prev ), array_map( 'intval', $source_ids ) ) );
	}

	/** @param int[] $source_ids */
	public function add_object_strings( int $object_type, int $object_id, int $kind, array $source_ids ): void {
		global $wpdb;
		$table = Schema::table( 'object_strings' );
		$now   = current_time( 'mysql', true );
		foreach ( array_chunk( array_values( array_unique( array_map( 'intval', $source_ids ) ) ), 500 ) as $chunk ) {
			$args = array( $table );
			foreach ( $chunk as $sid ) {
				array_push( $args, $object_type, $object_id, $kind, $sid, $now );
			}
			$wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (object_type, object_id, kind, source_id, updated_at) VALUES ' . implode( ',', array_fill( 0, count( $chunk ), '(%d, %d, %d, %d, %s)' ) ), $args ) ); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- one row of placeholders per item; the checker cannot count a variable-length VALUES list
		}
	}

	/**
	 * @param string[] $texts
	 * @param bool $leave_open
	 * @return array<string, string>
	 */
	public function translations_by_text( array $texts, int $format, int $source_lang_id, int $target_lang_id, bool $leave_open = false ): array {
		$by_hash = array();
		foreach ( $texts as $t ) {
			$norm = Text::normalize( (string) $t, $format );
			if ( '' !== $norm ) {
				$by_hash[ Text::hash( $norm, $format, $source_lang_id ) ] = $norm;
			}
		}
		if ( ! $by_hash ) {
			return array();
		}
		$out      = $this->exact( $by_hash, $format, $source_lang_id, $target_lang_id );
		$variants = array();
		foreach ( $by_hash as $norm ) {
			if ( ! isset( $out[ $norm ] ) ) {
				foreach ( Text::spellings( $norm ) as $spelling ) {
					$variants[ Text::normalize( $spelling, $format ) ][] = $norm;
				}
			}
		}
		if ( $variants ) {
			$alt = array();
			foreach ( array_keys( $variants ) as $spelling ) {
				$alt[ Text::hash( (string) $spelling, $format, $source_lang_id ) ] = (string) $spelling;
			}
			foreach ( $this->exact( $alt, $format, $source_lang_id, $target_lang_id ) as $spelling => $text ) {
				foreach ( $variants[ $spelling ] ?? array() as $norm ) {
					$out[ $norm ] ??= $text;
				}
			}
		}
		if ( Text::FORMAT_JSON !== $format ) {
			foreach ( $out as $norm => $text ) {
				if ( str_contains( (string) $text, '<' ) ) {
					$out[ $norm ] = Kses::filter( (string) $text, (string) $norm );
				}
			}
		}
		if ( ! $this->quiet && \TarkvaAit\Html\Served::on() ) {
			$shown = $by_hash;
			if ( $leave_open ) {
				$open  = array_filter( $by_hash, static fn( string $norm ): bool => ! isset( $out[ $norm ] ) );
				$shown = array_diff_key( $by_hash, array_diff_key( $open, $this->with_jobs( array_keys( $open ), $target_lang_id ) ) );
			}
			\TarkvaAit\Html\Served::texts( array_merge( array_values( $shown ), array_values( $out ) ) );
			\TarkvaAit\Html\Served::pairs( $out );
		}
		return $out;
	}

	/**
	 * @param string[] $texts
	 * @return array<string, string>
	 */
	public function translations_any_format( array $texts, int $source_lang_id, int $target_lang_id, bool $leave_open = false ): array {
		$out   = $this->translations_by_text( $texts, Text::FORMAT_HTML, $source_lang_id, $target_lang_id, $leave_open );
		$plain = array();
		foreach ( $texts as $t ) {
			$norm = Text::normalize( (string) $t, Text::FORMAT_HTML );
			if ( '' !== $norm && ! isset( $out[ $norm ] ) && ! str_contains( $norm, '<' ) ) {
				$plain[ Text::normalize( $norm, Text::FORMAT_PLAIN ) ][] = $norm;
			}
		}
		if ( $plain ) {
			foreach ( $this->translations_by_text( array_map( 'strval', array_keys( $plain ) ), Text::FORMAT_PLAIN, $source_lang_id, $target_lang_id, $leave_open ) as $p => $text ) {
				foreach ( $plain[ $p ] ?? array() as $norm ) {
					$out[ $norm ] = $text;
				}
			}
			$wrapped = array();
			foreach ( $plain as $list ) {
				foreach ( $list as $norm ) {
					if ( ! isset( $out[ $norm ] ) ) {
						$wrapped[ '<p>' . $norm . '</p>' ] = $norm;
					}
				}
			}
			if ( $wrapped ) {
				foreach ( $this->translations_by_text( array_keys( $wrapped ), Text::FORMAT_HTML, $source_lang_id, $target_lang_id, $leave_open ) as $p => $text ) {
					$inner = preg_match( '#^\s*<p>(.*)</p>\s*$#s', $text, $m ) && ! str_contains( $m[1], '<p' ) ? $m[1] : null;
					if ( null !== $inner && isset( $wrapped[ (string) $p ] ) ) {
						$out[ $wrapped[ (string) $p ] ] = $inner;
					}
				}
			}
		}
		return $out;
	}

	/**
	 * @param array<string, string> $by_hash
	 * @return array<string, string>
	 */
	private function exact( array $by_hash, int $format, int $source_lang_id, int $target_lang_id ): array {
		global $wpdb;
		$out = array();
		$keys = array();
		foreach ( array_keys( $by_hash ) as $hash ) {
			$keys[ $hash ] = Cache::key( (string) $target_lang_id, 'tm', bin2hex( $hash ) );
		}
		$cached  = Cache::get_many( array_values( $keys ) );
		$missing = array();
		foreach ( $keys as $hash => $key ) {
			if ( isset( $cached[ $key ] ) ) {
				if ( '' !== $cached[ $key ] ) {
					$out[ $by_hash[ $hash ] ] = (string) $cached[ $key ];
				}
			} else {
				$missing[] = $hash;
			}
		}
		foreach ( array_chunk( $missing, 500 ) as $chunk ) {
			$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT s.hash, t.text FROM %i s JOIN %i t ON t.source_id = s.id AND t.lang_id = %d AND t.context_id = 0 AND t.form = 0 AND t.status IN (1,2,3,4,5) WHERE s.hash IN (' . implode( ',', array_fill( 0, count( $chunk ), '%s' ) ) . ')', array_merge( array( Schema::table( 'sources' ), Schema::table( 'translations' ), $target_lang_id ), $chunk ) ) );
			$found = array();
			foreach ( $rows as $r ) {
				$out[ $by_hash[ (string) $r->hash ] ] = (string) $r->text;
				$found[ (string) $r->hash ]           = (string) $r->text;
			}
			foreach ( $chunk as $hash ) {
				Cache::set( $keys[ $hash ], $found[ $hash ] ?? '' );
			}
		}
		return $out;
	}

	/**
	 * @param string[] $hashes
	 * @return array<string, true>
	 */
	private function with_jobs( array $hashes, int $lang_id ): array {
		global $wpdb;
		$out = array();
		foreach ( array_chunk( $hashes, 500 ) as $chunk ) {
			$found = $wpdb->get_col( $wpdb->prepare( 'SELECT s.hash FROM %i s JOIN %i q ON q.source_id = s.id WHERE q.lang_id = %d AND s.hash IN (' . implode( ',', array_fill( 0, count( $chunk ), '%s' ) ) . ')', array_merge( array( Schema::table( 'sources' ), Schema::table( 'queue' ), $lang_id ), $chunk ) ) );
			foreach ( (array) $found as $hash ) {
				$out[ (string) $hash ] = true;
			}
		}
		return $out;
	}
}
