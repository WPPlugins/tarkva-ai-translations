<?php

namespace TarkvaAit\Export;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions -- sniffing the first bytes of a local file the user chose.

final class Formats {

	/** @return array<string, ExportFormat> */
	public static function all(): array {
		$list = (array) apply_filters( 'tarkva_ait_export_formats', array( new CsvFormat(), new JsonFormat(), new XliffFormat() ) );
		$out  = array();
		foreach ( $list as $f ) {
			if ( $f instanceof ExportFormat ) {
				$out[ $f->id() ] = $f;
			}
		}
		return $out;
	}

	public static function get( string $id ): ?ExportFormat {
		$id = strtolower( trim( $id ) );
		$id = in_array( $id, array( 'xlf', 'xliff2', 'xliff20' ), true ) ? 'xliff' : $id;
		return self::all()[ $id ] ?? null;
	}

	public static function for_file( string $path, string $name = '', string $id = '' ): ?ExportFormat {
		if ( '' !== $id ) {
			return self::get( $id );
		}
		$ext  = strtolower( pathinfo( '' !== $name ? $name : $path, PATHINFO_EXTENSION ) );
		$head = '';
		$h    = @fopen( $path, 'rb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- unreadable files are reported by the caller
		if ( $h ) {
			$head = (string) fread( $h, 1024 );
			fclose( $h );
		}
		foreach ( self::all() as $format ) {
			if ( $format->accepts( $ext, $head ) ) {
				return $format;
			}
		}
		$trim = ltrim( $head, "\xEF\xBB\xBF \t\r\n" );
		if ( str_starts_with( $trim, '<' ) ) {
			return self::get( 'xliff' );
		}
		return self::get( str_starts_with( $trim, '{' ) || str_starts_with( $trim, '[' ) ? 'json' : 'csv' );
	}
}
