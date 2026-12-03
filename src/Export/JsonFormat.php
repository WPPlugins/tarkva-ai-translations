<?php

namespace TarkvaAit\Export;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions -- streaming a local file the user chose; WP_Filesystem cannot read a file line by line.

final class JsonFormat implements ExportFormat {

	public const SIGNATURE = 'tarkva-ait-translations';
	public const VERSION   = 1;

	private const FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE;

	private bool $first = true;

	public function id(): string {
		return 'json';
	}

	public function label(): string {
		return 'JSON';
	}

	public function extension(): string {
		return 'json';
	}

	public function mime(): string {
		return 'application/json';
	}

	public function begin( callable $out, array $meta ): void {
		$this->first = true;
		$head        = array_merge( array( 'format' => self::SIGNATURE, 'version' => self::VERSION ), $meta );
		$lines       = array();
		foreach ( $head as $k => $v ) {
			$lines[] = self::encode( (string) $k ) . ': ' . self::encode( $v );
		}
		$out( "{\n" . implode( ",\n", $lines ) . ",\n\"units\": [\n" );
	}

	public function unit( callable $out, Unit $unit ): void {
		$row = array(
			'id'          => $unit->id,
			'form'        => $unit->form,
			'format'      => $unit->format,
			'status'      => $unit->status,
			'source'      => $unit->source,
			'translation' => $unit->translation,
			'context'     => $unit->context,
		);
		$out( ( $this->first ? '' : ",\n" ) . self::encode( $row ) );
		$this->first = false;
	}

	public function end( callable $out ): void {
		$out( ( $this->first ? '' : "\n" ) . "]\n}\n" );
	}

	public function accepts( string $extension, string $head ): bool {
		return 'json' === $extension || ( '' === $extension && str_starts_with( ltrim( $head, "\xEF\xBB\xBF \t\r\n" ), '{' ) );
	}

	public function read( string $path ): \Generator {
		$h = fopen( $path, 'rb' );
		if ( ! $h ) {
			throw new \RuntimeException( 'Cannot open the file.' );
		}
		$streamed = false;
		try {
			$header = array();
			$state  = 'start';
			while ( false !== ( $line = fgets( $h ) ) ) {
				$line = trim( $line );
				if ( 'start' === $state ) {
					$line = str_starts_with( $line, "\xEF\xBB\xBF" ) ? substr( $line, 3 ) : $line;
					if ( '{' !== $line ) {
						break;
					}
					$state = 'header';
					continue;
				}
				if ( 'header' === $state ) {
					if ( '"units": [' === $line || '"units":[' === $line ) {
						if ( self::SIGNATURE !== ( $header['format'] ?? '' ) ) {
							break;
						}
						$state = 'units';
						continue;
					}
					$pair = json_decode( '{' . rtrim( $line, ',' ) . '}', true );
					if ( ! is_array( $pair ) ) {
						break;
					}
					$header += $pair;
					continue;
				}
				if ( ']' === $line ) {
					$state = 'done';
					break;
				}
				if ( '' === $line ) {
					continue;
				}
				$row = json_decode( rtrim( $line, ',' ), true );
				if ( ! is_array( $row ) ) {
					throw new \RuntimeException( 'Broken JSON unit line: ' . esc_html( mb_substr( $line, 0, 80 ) ) );
				}
				$streamed = true;
				yield self::to_unit( $row, $header );
			}
			if ( 'done' === $state || $streamed ) {
				return;
			}
		} finally {
			fclose( $h );
		}

		$data = json_decode( (string) file_get_contents( $path ), true );
		if ( ! is_array( $data ) ) {
			throw new \RuntimeException( 'The file is not valid JSON.' );
		}
		$units = isset( $data['units'] ) && is_array( $data['units'] ) ? $data['units'] : ( array_is_list( $data ) ? $data : null );
		if ( null === $units ) {
			throw new \RuntimeException( 'JSON file has no "units" list.' );
		}
		foreach ( $units as $row ) {
			if ( is_array( $row ) ) {
				yield self::to_unit( $row, $data );
			}
		}
	}

	/**
	 * @param array<string, mixed> $row
	 * @param array<string, mixed> $header
	 */
	private static function to_unit( array $row, array $header ): Unit {
		[ $id, $form ] = Unit::parse_key( (string) ( $row['id'] ?? '' ) );
		$context       = $row['context'] ?? array();
		return new Unit(
			$id,
			isset( $row['form'] ) ? (int) $row['form'] : $form,
			strtolower( (string) ( $row['format'] ?? '' ) ),
			Unit::normalize_status( (string) ( $row['status'] ?? '' ) ),
			(string) ( $row['source'] ?? '' ),
			(string) ( $row['translation'] ?? $row['target'] ?? '' ),
			is_array( $context ) ? array_map( 'strval', $context ) : array( (string) $context ),
			(string) ( $row['source_language'] ?? $header['source_language'] ?? '' ),
			(string) ( $row['target_language'] ?? $header['target_language'] ?? '' )
		);
	}

	private static function encode( mixed $value ): string {
		return (string) wp_json_encode( $value, self::FLAGS );
	}
}
