<?php

namespace TarkvaAit\Pipeline;

use TarkvaAit\Store\Text;

defined( 'ABSPATH' ) || exit;

final class LongText {
	public const MIN_CHARS = 400;

	private const BETWEEN = '~<!--.*?-->|<(script|style|pre|code)\b.*?</\1\s*>|</?(?:p|h[1-6]|ul|ol|dl|dt|dd|li|table|thead|tbody|tfoot|tr|td|th|caption|div|blockquote|figure|figcaption|section|article|aside|header|footer|nav|main|hr|br)\b[^>]*>~is';

	/** @return list<string|array{lead: string, text: string, trail: string}> */
	public static function split( string $html ): array {
		$out = array();
		$pos = 0;
		preg_match_all( self::BETWEEN, $html, $found, PREG_OFFSET_CAPTURE );
		foreach ( $found[0] as [ $tag, $offset ] ) {
			if ( preg_match( '~^<br\b~i', $tag ) && ! self::sentence_ends( substr( $html, $pos, $offset - $pos ) ) ) {
				continue;
			}
			self::add( $out, substr( $html, $pos, $offset - $pos ) );
			$out[] = $tag;
			$pos   = $offset + strlen( $tag );
		}
		self::add( $out, substr( $html, $pos ) );
		return $out;
	}

	private static function sentence_ends( string $piece ): bool {
		$text = trim( html_entity_decode( wp_strip_all_tags( $piece ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		return '' === $text || (bool) preg_match( '/[.!?…:;]["\'»”’)\]]*$/u', $text );
	}

	/** @param list<string|array{lead: string, text: string, trail: string}> $out */
	private static function add( array &$out, string $piece ): void {
		$text = trim( $piece );
		if ( '' === $text || ! Text::is_translatable( Text::normalize( $text, Text::FORMAT_HTML ) ) ) {
			if ( '' !== $piece ) {
				$out[] = $piece;
			}
			return;
		}
		$start = (int) strpos( $piece, $text );
		$out[] = array( 'lead' => substr( $piece, 0, $start ), 'text' => $text, 'trail' => substr( $piece, $start + strlen( $text ) ) );
	}

	/** @return string[] */
	public static function blocks( string $html, int $format ): array {
		if ( Text::FORMAT_HTML !== $format || mb_strlen( $html ) < self::MIN_CHARS ) {
			return array();
		}
		$texts = array();
		foreach ( self::split( $html ) as $entry ) {
			if ( is_array( $entry ) ) {
				$texts[] = Text::normalize( $entry['text'], Text::FORMAT_HTML );
			}
		}
		$texts = array_values( array_unique( $texts ) );
		return count( $texts ) > 1 ? $texts : array();
	}

	/** @param array<string, string> $translations */
	public static function join( string $html, array $translations ): ?string {
		$out = '';
		foreach ( self::split( $html ) as $entry ) {
			if ( is_string( $entry ) ) {
				$out .= $entry;
				continue;
			}
			$translated = $translations[ Text::normalize( $entry['text'], Text::FORMAT_HTML ) ] ?? null;
			if ( null === $translated ) {
				return null;
			}
			$out .= $entry['lead'] . $translated . $entry['trail'];
		}
		return $out;
	}
}
