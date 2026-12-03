<?php

namespace TarkvaAit\Compat\Loyalty;

defined( 'ABSPATH' ) || exit;

final class TemplateRules {
	private const MIN_LETTERS = 4;

	/**
	 * @param array<string, string> $templates
	 * @return array<string, string>
	 */
	public static function from_templates( array $templates, string $prefix ): array {
		$rules = array();
		foreach ( $templates as $name => $template ) {
			$regex = self::regex( (string) $template );
			if ( null !== $regex ) {
				$rules[ $prefix . preg_replace( '/[^a-z0-9_]+/i', '_', (string) $name ) ] = $regex;
			}
		}
		return $rules;
	}

	public static function regex( string $template ): ?string {
		$plain = self::plain( $template );
		$parts = preg_split( '/\{[a-z0-9_]+\}/i', $plain );
		if ( ! is_array( $parts ) || count( $parts ) < 2 ) {
			return null;
		}
		$letters = (int) preg_match_all( '/\p{L}/u', implode( '', $parts ) );
		if ( $letters < self::MIN_LETTERS ) {
			return null;
		}
		$pieces = array();
		foreach ( $parts as $part ) {
			$pieces[] = (string) preg_replace( '/(?:\\\\ )+|\s+/u', '\s+', preg_quote( $part, '/' ) );
		}
		return '/^' . implode( '[^{}]+?', $pieces ) . '$/u';
	}

	private static function plain( string $text ): string {
		$t = (string) preg_replace( '/<[^>]*>/', ' ', $text );
		$t = html_entity_decode( $t, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$t = str_replace( "\u{00A0}", ' ', $t );
		return trim( (string) preg_replace( '/\s+/u', ' ', $t ) );
	}
}
