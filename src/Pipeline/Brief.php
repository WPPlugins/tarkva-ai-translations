<?php

namespace TarkvaAit\Pipeline;

defined( 'ABSPATH' ) || exit;

final class Brief {

	public const OPTION = 'tarkva_ait_brief';

	public const MAX_CHARS = 4000;

	public const LANGUAGE_SETTING = 'instructions';

	public const DEFAULT =
		'- Write natural, fluent text that reads as if it had been written in the target language from the start. Prefer the wording a native speaker would use over a word-for-word translation, without changing the meaning.' . "\n"
		. '- Keep the tone of the original: persuasive copy stays persuasive, instructions stay clear and precise, legal and safety text stays exact.' . "\n"
		. '- Address the reader the way reputable websites in the target language usually do.' . "\n"
		. '- Use the target language\'s own punctuation and quotation marks. Keep numbers, units, prices and dates exactly as written.' . "\n"
		. '- Keep brand names, product and model names and codes as written. Translate descriptive words around them, such as colours, materials and sizes, unless they are part of a name.' . "\n"
		. '- Titles, headings, buttons and menu items: short and clear. Page titles and meta descriptions: natural phrases people would search for, without keyword stuffing.' . "\n"
		. '- Prefer the words local customers actually use (for example the name a local shop gives a product category). The direct translation is right when it is also the common word.' . "\n"
		. '- When a word has several meanings, pick the one that fits the text\'s type and context and the website described below.';

	public static function site(): string {
		$saved = get_option( self::OPTION, '' );
		return is_string( $saved ) && '' !== trim( $saved ) ? $saved : self::DEFAULT;
	}

	public static function is_custom(): bool {
		$saved = get_option( self::OPTION, '' );
		return is_string( $saved ) && '' !== trim( $saved );
	}

	public static function save( string $text ): void {
		$text = self::clean( $text );
		if ( '' === $text || self::clean( self::DEFAULT ) === $text ) {
			delete_option( self::OPTION );
			return;
		}
		update_option( self::OPTION, $text, false );
	}

	public static function clean( string $text ): string {
		return mb_substr( trim( str_replace( array( "\r\n", "\r" ), "\n", $text ) ), 0, self::MAX_CHARS );
	}
}
