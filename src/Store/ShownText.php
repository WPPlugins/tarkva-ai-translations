<?php

namespace TarkvaAit\Store;

defined( 'ABSPATH' ) || exit;

final class ShownText {

	public static function shown( string $raw ): string {
		return wpautop( wptexturize( $raw ) );
	}

	public static function as_raw( string $html, string $raw ): string {
		if ( ! preg_match( '#<p[\s>]#i', $raw ) ) {
			$html = (string) preg_replace( '#\s*</p>\s*<p>\s*#i', "\n\n", $html );
			$html = (string) preg_replace( '#^\s*<p>|</p>\s*$#i', '', $html );
		}
		if ( ! preg_match( '#<br\b#i', $raw ) ) {
			$html = (string) preg_replace( '#<br\s*/?>\n?#i', "\n", $html );
		}
		if ( ! str_contains( $raw, '&#' ) ) {
			$html = (string) preg_replace_callback( '/&#\d+;/', static fn( $m ) => html_entity_decode( $m[0], ENT_QUOTES | ENT_HTML5, 'UTF-8' ), $html );
		}
		return trim( $html );
	}

	/** @param callable(string[]): array<string, string> $lookup */
	public static function translate( string $raw, callable $lookup ): ?string {
		$shown    = self::shown( $raw );
		$segments = \TarkvaAit\Html\HtmlFallback::segments( $shown );
		if ( ! $segments ) {
			return null;
		}
		$found = $lookup( array_column( $segments, 'text' ) );
		$out   = '';
		$pos   = 0;
		foreach ( $segments as $seg ) {
			$tr = $found[ Text::normalize( $seg['text'], Text::FORMAT_HTML ) ] ?? null;
			if ( null === $tr ) {
				return null;
			}
			$out .= substr( $shown, $pos, $seg['start'] - $pos ) . $seg['lead'] . $tr . $seg['trail'];
			$pos  = $seg['start'] + strlen( $seg['raw'] );
		}
		return self::as_raw( $out . substr( $shown, $pos ), $raw );
	}
}
