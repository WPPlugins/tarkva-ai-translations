<?php

namespace TarkvaAit\Export;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions -- streaming a local file the user chose; WP_Filesystem cannot read a file row by row.

final class CsvFormat implements ExportFormat {

	public const COLUMNS = array( 'id', 'form', 'source_language', 'target_language', 'format', 'status', 'source', 'translation', 'context' );

	private const ALIASES = array(
		'key'             => 'id',
		'hash'            => 'id',
		'plural_form'     => 'form',
		'language'        => 'target_language',
		'lang'            => 'target_language',
		'locale'          => 'target_language',
		'target_locale'   => 'target_language',
		'source_locale'   => 'source_language',
		'target'          => 'translation',
		'source_text'     => 'source',
		'translated_text' => 'translation',
	);

	private array $meta = array();

	public function id(): string {
		return 'csv';
	}

	public function label(): string {
		return 'CSV';
	}

	public function extension(): string {
		return 'csv';
	}

	public function mime(): string {
		return 'text/csv';
	}

	public function begin( callable $out, array $meta ): void {
		$this->meta = $meta;
		$out( "\xEF\xBB\xBF" . self::line( self::COLUMNS ) );
	}

	public function unit( callable $out, Unit $unit ): void {
		$out(
			self::line(
				array(
					$unit->id,
					(string) $unit->form,
					$unit->source_lang ?: (string) ( $this->meta['source_language'] ?? '' ),
					$unit->target_lang ?: (string) ( $this->meta['target_language'] ?? '' ),
					$unit->format,
					$unit->status,
					$unit->source,
					$unit->translation,
					implode( ' | ', $unit->context ),
				)
			)
		);
	}

	public function end( callable $out ): void {}

	public function accepts( string $extension, string $head ): bool {
		return in_array( $extension, array( 'csv', 'tsv', 'txt' ), true );
	}

	public function read( string $path ): \Generator {
		$h = fopen( $path, 'rb' );
		if ( ! $h ) {
			throw new \RuntimeException( 'Cannot open the file.' );
		}
		try {
			$first = (string) fgets( $h );
			$first = str_starts_with( $first, "\xEF\xBB\xBF" ) ? substr( $first, 3 ) : $first;
			$delim = self::delimiter( $first );
			$head  = str_getcsv( rtrim( $first, "\r\n" ), $delim, '"', '' );
			$cols  = array();
			foreach ( $head as $i => $name ) {
				$name = str_replace( array( ' ', '-' ), '_', strtolower( trim( (string) $name ) ) );
				$name = self::ALIASES[ $name ] ?? $name;
				if ( in_array( $name, self::COLUMNS, true ) && ! isset( $cols[ $name ] ) ) {
					$cols[ $name ] = $i;
				}
			}
			if ( ! isset( $cols['translation'] ) || ( ! isset( $cols['id'] ) && ! isset( $cols['source'] ) ) ) {
				throw new \RuntimeException( 'CSV header must name a "translation" column and an "id" or "source" column.' );
			}
			$get = static fn( array $row, string $col ): string => isset( $cols[ $col ] ) ? (string) ( $row[ $cols[ $col ] ] ?? '' ) : '';
			while ( false !== ( $row = fgetcsv( $h, null, $delim, '"', '' ) ) ) {
				if ( array( null ) === $row || ( 1 === count( $row ) && '' === trim( (string) $row[0] ) ) ) {
					continue;
				}
				[ $id, $form ] = Unit::parse_key( $get( $row, 'id' ) );
				yield new Unit(
					$id,
					'' !== $get( $row, 'form' ) ? (int) $get( $row, 'form' ) : $form,
					strtolower( trim( $get( $row, 'format' ) ) ),
					Unit::normalize_status( $get( $row, 'status' ) ),
					$get( $row, 'source' ),
					$get( $row, 'translation' ),
					array(),
					trim( $get( $row, 'source_language' ) ),
					trim( $get( $row, 'target_language' ) )
				);
			}
		} finally {
			fclose( $h );
		}
	}

	/** @param string[] $fields */
	public static function line( array $fields, string $delim = ',' ): string {
		$out = array();
		foreach ( $fields as $f ) {
			$f     = (string) $f;
			$out[] = ( '' !== $f && ( strpbrk( $f, $delim . "\"\r\n" ) !== false || trim( $f ) !== $f ) ) ? '"' . str_replace( '"', '""', $f ) . '"' : $f;
		}
		return implode( $delim, $out ) . "\r\n";
	}

	public static function delimiter( string $header ): string {
		$plain = (string) preg_replace( '/"[^"]*"/', '', $header );
		$best  = ',';
		$max   = substr_count( $plain, ',' );
		foreach ( array( ';', "\t" ) as $d ) {
			$n = substr_count( $plain, $d );
			if ( $n > $max ) {
				$best = $d;
				$max  = $n;
			}
		}
		return $best;
	}
}
