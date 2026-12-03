<?php

namespace TarkvaAit\Admin;

defined( 'ABSPATH' ) || exit;

final class Features {

	/** @return string[] */
	public static function short(): array {
		return array(
			__( 'Tarkva AI: Free translation budget included, no API keys or setup needed', 'tarkva-ai-translations' ),
			__( 'Automatic translation of new and changed content', 'tarkva-ai-translations' ),
			__( 'All existing content translated for a new language', 'tarkva-ai-translations' ),
			__( 'Advanced SEO: category SEO texts, template SEO texts and structured data', 'tarkva-ai-translations' ),
			__( 'Visitors get their browser language, and their choice is remembered', 'tarkva-ai-translations' ),
			__( 'Limit product category translations to chosen languages', 'tarkva-ai-translations' ),
			__( 'Updates & support', 'tarkva-ai-translations' ),
		);
	}

	/** @return string[] */
	public static function all(): array {
		return self::short();
	}
}
