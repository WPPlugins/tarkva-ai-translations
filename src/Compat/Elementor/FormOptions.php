<?php

namespace TarkvaAit\Compat\Elementor;

defined( 'ABSPATH' ) || exit;

final class FormOptions {

	/** @return string[] */
	public static function lines( string $options ): array {
		return (array) preg_split( "/\r\n|\r|\n/", $options );
	}

	/** @return array{0: string, 1: ?string} */
	public static function split( string $line ): array {
		$pos = strpos( $line, '|' );
		if ( false === $pos ) {
			return array( $line, null );
		}
		return array( substr( $line, 0, $pos ), substr( $line, $pos + 1 ) );
	}

	public static function join( string $translated_label, string $source_label, ?string $value ): string {
		if ( null !== $value ) {
			return $translated_label . '|' . $value;
		}
		return $translated_label === $source_label ? $source_label : $translated_label . '|' . $source_label;
	}

	/** @param callable(string):?string $translate */
	public static function translate( string $options, callable $translate ): string {
		$out = array();
		foreach ( self::lines( $options ) as $line ) {
			[ $label, $value ] = self::split( $line );
			$new               = '' === trim( $label ) ? null : $translate( $label );
			$out[]             = null === $new ? $line : self::join( $new, $label, $value );
		}
		return implode( "\n", $out );
	}
}
