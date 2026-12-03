<?php

namespace TarkvaAit\Export;

use TarkvaAit\Pipeline\Placeholders;

defined( 'ABSPATH' ) || exit;

final class InlineCodes {

	/**
	 * @param bool $entities_as_text
	 * @return array{source: string, translation: string, source_map: array<string, string>, translation_map: array<string, string>}
	 */
	public static function align( string $source, string $translation, int $format, bool $entities_as_text = true ): array {
		$src = self::protect( $source, $format, $entities_as_text );
		$trg = self::protect( $translation, $format, $entities_as_text );

		$queues = array();
		$max    = 0;
		foreach ( Placeholders::tokens( $src['text'] ) as $token ) {
			[ $kind, $id ] = self::parse( $token );
			$max           = max( $max, $id );
			if ( 'close' === $kind ) {
				continue;
			}
			$queues[ self::signature( $kind, $src['map'][ $token ] ?? '' ) ][] = $id;
		}

		$ids  = array();
		$next = $max;
		foreach ( Placeholders::tokens( $trg['text'] ) as $token ) {
			[ $kind, $id ] = self::parse( $token );
			if ( 'close' === $kind || isset( $ids[ $id ] ) ) {
				continue;
			}
			$sig        = self::signature( $kind, $trg['map'][ $token ] ?? '' );
			$ids[ $id ] = ! empty( $queues[ $sig ] ) ? (int) array_shift( $queues[ $sig ] ) : ++$next;
		}

		$map  = array();
		$text = (string) preg_replace_callback(
			'~<(/?)([gx])(\d+)(/?)>~',
			static function ( array $m ) use ( $ids, $trg, &$map ): string {
				$new          = '<' . $m[1] . $m[2] . ( $ids[ (int) $m[3] ] ?? (int) $m[3] ) . $m[4] . '>';
				$map[ $new ]  = $trg['map'][ $m[0] ] ?? '';
				return $new;
			},
			$trg['text']
		);

		return array(
			'source'          => $src['text'],
			'translation'     => $text,
			'source_map'      => $src['map'],
			'translation_map' => $map,
		);
	}

	/** @return array{text: string, map: array<string, string>} */
	private static function protect( string $text, int $format, bool $entities_as_text ): array {
		$p   = Placeholders::protect( $text, $format );
		$map = $p['map'];
		if ( ! $entities_as_text ) {
			return array( 'text' => Placeholders::normalize( $p['text'] ), 'map' => $map );
		}
		$out = (string) preg_replace_callback(
			'~<x(\d+)/>~',
			static function ( array $m ) use ( &$map ): string {
				$orig = $map[ $m[0] ] ?? '';
				if ( preg_match( '/^&(?:[a-zA-Z][a-zA-Z0-9]*|#\d+|#[xX][0-9a-fA-F]+);$/', $orig ) ) {
					unset( $map[ $m[0] ] );
					return html_entity_decode( $orig, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
				}
				return $m[0];
			},
			Placeholders::normalize( $p['text'] )
		);
		return array( 'text' => $out, 'map' => $map );
	}

	/** @return array{0: string, 1: int} */
	private static function parse( string $token ): array {
		preg_match( '~^<(/?)([gx])(\d+)/?>$~', $token, $m );
		$kind = 'x' === ( $m[2] ?? 'x' ) ? 'void' : ( '' !== ( $m[1] ?? '' ) ? 'close' : 'open' );
		return array( $kind, (int) ( $m[3] ?? 0 ) );
	}

	private static function signature( string $kind, string $orig ): string {
		if ( preg_match( '~^<(/?)([a-zA-Z][a-zA-Z0-9:._-]*)~', $orig, $m ) ) {
			$tag = strtolower( $m[2] );
			if ( 'script' === $tag || 'style' === $tag ) {
				return 'raw:' . $orig;
			}
			return ( 'open' === $kind ? 'pair:' : ( '' !== $m[1] ? 'end:' : 'tag:' ) ) . $tag;
		}
		if ( str_starts_with( $orig, '<!--' ) ) {
			return 'comment';
		}
		if ( preg_match( '~^\[(/?)([a-z_][a-z0-9_-]*)~', $orig, $m ) ) {
			return 'shortcode:' . $m[1] . $m[2];
		}
		if ( preg_match( '~^(?:https?://|www\.)~i', $orig ) ) {
			return 'url';
		}
		return 'exact:' . $orig;
	}
}
