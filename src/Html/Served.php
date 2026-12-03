<?php

namespace TarkvaAit\Html;

defined( 'ABSPATH' ) || exit;

final class Served {

	private static bool $on = false;

	/** @var array<string, true> */
	private static array $texts = array();

	/** @var array<int, array<int, true>|true> */
	private static array $objects = array();

	/** @var array<string, true> */
	private static array $excluded = array();

	/** @var array<string, true> */
	private static array $waiting = array();

	/** @var array<string, string> */
	private static array $pairs = array();

	/** @param string[] $excluded */
	public static function start( array $excluded = array() ): void {
		self::$on       = true;
		self::$excluded = array_fill_keys( $excluded, true );
	}

	public static function stop(): void {
		self::$on      = false;
		self::$texts   = array();
		self::$objects = array();
		self::$waiting = array();
		self::$pairs   = array();
	}

	public static function on(): bool {
		return self::$on;
	}

	public static function text( mixed $text ): void {
		if ( self::$on && is_string( $text ) && '' !== $text && strlen( $text ) < 20000 ) {
			self::$texts[ $text ] = true;
		}
	}

	/** @param string[] $texts */
	public static function texts( array $texts ): void {
		foreach ( $texts as $t ) {
			self::text( $t );
		}
	}

	/** @param array<string, string> $pairs */
	public static function pairs( array $pairs ): void {
		if ( self::$on ) {
			self::$pairs += $pairs;
		}
	}

	/** @return array<string, string> */
	public static function collected_pairs(): array {
		return self::$pairs;
	}

	/** @param int[] $ids */
	public static function objects( int $type, array $ids ): void {
		if ( ! self::$on || true === ( self::$objects[ $type ] ?? null ) ) {
			return;
		}
		foreach ( $ids as $id ) {
			self::$objects[ $type ][ (int) $id ] = true;
		}
	}

	public static function all( int $type ): void {
		if ( self::$on ) {
			self::$objects[ $type ] = true;
		}
	}

	/** @return string[] */
	public static function collected_texts(): array {
		return array_keys( self::$texts );
	}

	/** @return array<int, int[]|true> */
	public static function collected_objects(): array {
		$out = array();
		foreach ( self::$objects as $type => $ids ) {
			$out[ $type ] = true === $ids ? true : array_keys( $ids );
		}
		return $out;
	}

	public static function pass( mixed $value ): mixed {
		self::text( $value );
		return $value;
	}

	public static function gettext( mixed $translation, mixed $text = '', mixed $domain = 'default' ): mixed {
		self::called( $translation, array( $text ), $domain );
		return $translation;
	}

	public static function gettext_with_context( mixed $translation, mixed $text = '', mixed $context = '', mixed $domain = 'default' ): mixed {
		self::called( $translation, array( $text ), $domain );
		return $translation;
	}

	public static function ngettext( mixed $translation, mixed $single = '', mixed $plural = '', mixed $number = 0, mixed $domain = 'default' ): mixed {
		self::called( $translation, array( $single, $plural ), $domain );
		return $translation;
	}

	public static function ngettext_with_context( mixed $translation, mixed $single = '', mixed $plural = '', mixed $number = 0, mixed $context = '', mixed $domain = 'default' ): mixed {
		self::called( $translation, array( $single, $plural ), $domain );
		return $translation;
	}

	/** @param array<int, mixed> $msgids */
	private static function called( mixed $translation, array $msgids, mixed $domain ): void {
		if ( ! self::$on ) {
			return;
		}
		$changed = ! in_array( $translation, $msgids, true );
		if ( $changed ) {
			self::text( $translation );
		}
		foreach ( $msgids as $msgid ) {
			$open = ! $changed && is_string( $msgid ) && str_contains( $msgid, '%' ) && 1 === preg_match( '/%(?:\d+\$)?[sdfu]/', $msgid );
			if ( $open ) {
				self::$waiting[ $msgid ] = true;
			}
			if ( $open || isset( self::$excluded[ (string) $domain ] ) ) {
				self::text( $msgid );
			}
		}
	}

	/** @return string[] */
	public static function collected_waiting(): array {
		return array_keys( self::$waiting );
	}
}
