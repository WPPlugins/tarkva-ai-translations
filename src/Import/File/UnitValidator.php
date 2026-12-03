<?php

namespace TarkvaAit\Import\File;

use TarkvaAit\Export\InlineCodes;
use TarkvaAit\Pipeline\Validator;

defined( 'ABSPATH' ) || exit;

final class UnitValidator {

	/** @return string[] */
	public static function check( string $source, string $translation, int $format, string $target_locale ): array {
		if ( '' === trim( $translation ) ) {
			return array( 'Translation is empty.' );
		}
		if ( ! mb_check_encoding( $translation, 'UTF-8' ) ) {
			return array( 'Translation is not valid UTF-8.' );
		}
		if ( \TarkvaAit\Import\JunkFilter::wrong_language( $translation, $target_locale, (string) ( \TarkvaAit\Language\Catalog::get( $target_locale )['alphabet'] ?? 'latin' ) ) ) {
			return array( 'Translation is in another language.' );
		}
		$a      = InlineCodes::align( $source, $translation, $format );
		$errors = Validator::check( $a['source'], $a['translation'], $target_locale );
		return array_values( array_filter( $errors, static fn( string $e ): bool => ! str_starts_with( $e, 'Output is identical to the source' ) ) );
	}
}
