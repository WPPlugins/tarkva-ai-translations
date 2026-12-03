<?php

namespace TarkvaAit\Html;

defined( 'ABSPATH' ) || exit;

final class Selector {

	/** @return string[] */
	public static function split( string $line ): array {
		$parts = array_map( 'trim', preg_split( '/,(?![^\[]*\])/', $line ) ?: array() );
		return array_values( array_filter( $parts, static fn( string $p ): bool => '' !== $p ) );
	}

	/** @return list<array{tag: string, id: string, classes: string[], attrs: list<array{0: string, 1: string, 2: string}>, child: bool}>|null */
	public static function parse( string $selector ): ?array {
		$selector = trim( $selector );
		$length   = strlen( $selector );
		$pos      = 0;
		$steps    = array();
		while ( $pos < $length ) {
			if ( ! preg_match( '/\G(\*|[a-z][\w-]*)?((?:[.#][\w-]+|\[[^\]]*\])*)/iu', $selector, $m, 0, $pos ) || '' === $m[0] ) {
				return null;
			}
			$step = self::step( $m[1], $m[2] );
			if ( null === $step ) {
				return null;
			}
			$pos += strlen( $m[0] );
			if ( $pos >= $length ) {
				$steps[] = $step;
				return $steps;
			}
			if ( ! preg_match( '/\G\s*(>)\s*|\G\s+/', $selector, $c, 0, $pos ) ) {
				return null;
			}
			$step['child'] = ! empty( $c[1] );
			$steps[]       = $step;
			$pos          += strlen( $c[0] );
		}
		return null;
	}

	/** @return array{tag: string, id: string, classes: string[], attrs: list<array{0: string, 1: string, 2: string}>, child: bool}|null */
	private static function step( string $tag, string $rest ): ?array {
		$step = array(
			'tag'     => '*' === $tag ? '' : strtolower( $tag ),
			'id'      => '',
			'classes' => array(),
			'attrs'   => array(),
			'child'   => false,
		);
		preg_match_all( '/([.#])([\w-]+)|\[\s*@?([\w:-]+)\s*(?:([~|^$*]?=)\s*(?:"([^"]*)"|\'([^\']*)\'|([^\]\s]*))\s*)?\]|\[[^\]]*\]/u', $rest, $parts, PREG_SET_ORDER );
		foreach ( $parts as $p ) {
			if ( '.' === ( $p[1] ?? '' ) ) {
				$step['classes'][] = strtolower( $p[2] );
			} elseif ( '#' === ( $p[1] ?? '' ) ) {
				$step['id'] = strtolower( $p[2] );
			} elseif ( '' !== ( $p[3] ?? '' ) ) {
				$step['attrs'][] = array( strtolower( $p[3] ), $p[4] ?? '', ( $p[5] ?? '' ) . ( $p[6] ?? '' ) . ( $p[7] ?? '' ) );
			} else {
				return null;
			}
		}
		return $step;
	}

	/**
	 * @param list<array<string, mixed>> $steps
	 * @param list<array{0: string, 1: array<string, array<int, mixed>>}> $chain
	 */
	public static function matches( array $steps, array $chain ): bool {
		$step = count( $steps ) - 1;
		$at   = count( $chain ) - 1;
		return $step >= 0 && $at >= 0 && self::one( $steps[ $step ], $chain[ $at ] ) && self::upward( $steps, $step, $chain, $at );
	}

	/**
	 * @param list<array<string, mixed>> $steps
	 * @param list<array{0: string, 1: array<string, array<int, mixed>>}> $chain
	 */
	private static function upward( array $steps, int $step, array $chain, int $at ): bool {
		if ( 0 === $step ) {
			return true;
		}
		$outer = $steps[ $step - 1 ];
		for ( $i = $at - 1; $i >= 0; $i-- ) {
			if ( self::one( $outer, $chain[ $i ] ) && self::upward( $steps, $step - 1, $chain, $i ) ) {
				return true;
			}
			if ( $outer['child'] ) {
				return false;
			}
		}
		return false;
	}

	/**
	 * @param array<string, mixed> $step
	 * @param array{0: string, 1: array<string, array<int, mixed>>} $element
	 */
	private static function one( array $step, array $element ): bool {
		[ $name, $attrs ] = $element;
		if ( '' !== $step['tag'] && $step['tag'] !== $name ) {
			return false;
		}
		if ( '' !== $step['id'] && strtolower( (string) ( $attrs['id'][0] ?? '' ) ) !== $step['id'] ) {
			return false;
		}
		if ( $step['classes'] ) {
			$have = preg_split( '/\s+/', strtolower( (string) ( $attrs['class'][0] ?? '' ) ), -1, PREG_SPLIT_NO_EMPTY ) ?: array();
			if ( array_diff( $step['classes'], $have ) ) {
				return false;
			}
		}
		foreach ( $step['attrs'] as [ $attr, $operator, $value ] ) {
			if ( ! isset( $attrs[ $attr ] ) || ! self::compare( (string) $attrs[ $attr ][0], $operator, $value ) ) {
				return false;
			}
		}
		return true;
	}

	private static function compare( string $actual, string $operator, string $value ): bool {
		return match ( $operator ) {
			''      => true,
			'='     => $actual === $value,
			'^='    => '' !== $value && str_starts_with( $actual, $value ),
			'$='    => '' !== $value && str_ends_with( $actual, $value ),
			'*='    => '' !== $value && str_contains( $actual, $value ),
			'~='    => in_array( $value, preg_split( '/\s+/', $actual, -1, PREG_SPLIT_NO_EMPTY ) ?: array(), true ),
			'|='    => $actual === $value || str_starts_with( $actual, $value . '-' ),
			default => false,
		};
	}
}
