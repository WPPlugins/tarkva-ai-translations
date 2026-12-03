<?php

namespace TarkvaAit\Html;

defined( 'ABSPATH' ) || exit;

final class Handled {

	private const PLACEHOLDER = '/%(?:\d+\$)?[sdfu]/';

	private const MIN_WORDS = 4;

	/** @var array<string, true> */
	private array $pieces = array();

	/** @var string[] */
	private array $patterns = array();

	/** @var string[]|null */
	private ?array $compiled = null;

	private ?string $blob = null;

	/**
	 * @param string[] $texts
	 * @param string[] $names
	 */
	public function __construct( array $texts = array(), array $names = array() ) {
		$this->add( $texts );
		foreach ( $names as $n ) {
			$n = PageText::fold_key( (string) $n );
			if ( '' !== $n ) {
				$this->pieces[ $n ] = true;
			}
		}
	}

	/** @param string[] $texts */
	public function add( array $texts ): void {
		foreach ( $texts as $text ) {
			$text = (string) $text;
			if ( '' === $text || isset( $this->pieces[ $text ] ) || ! preg_match( '/\p{L}/u', $text ) ) {
				continue;
			}
			$simple = ! str_contains( $text, '<' ) && ! str_contains( $text, "\n" );
			foreach ( $simple ? array( PageText::fold_key( $text ) ) : PageText::pieces( $text ) as $piece ) {
				if ( str_contains( $piece, '%' ) && preg_match( self::PLACEHOLDER, $piece ) ) {
					array_push( $this->patterns, ...self::patterns( preg_split( self::PLACEHOLDER, $piece ) ?: array() ) );
				} elseif ( '' !== $piece ) {
					$this->pieces[ $piece ] = true;
				}
			}
		}
		$this->compiled = null;
		$this->blob     = null;
	}

	public function whole( string $folded ): bool {
		if ( isset( $this->pieces[ $folded ] ) ) {
			return true;
		}
		foreach ( $this->compiled() as $re ) {
			if ( 1 === preg_match( $re, $folded ) ) {
				return true;
			}
		}
		return false;
	}

	public function has( string $folded ): bool {
		if ( $this->whole( $folded ) ) {
			return true;
		}
		$core = trim( (string) preg_replace( '/\s*(?:\.\.\.|\[\.\.\.\]|\[…\])$/u', '', $folded ) );
		if ( count( preg_split( '/\s+/u', $core, -1, PREG_SPLIT_NO_EMPTY ) ?: array() ) < self::MIN_WORDS ) {
			return false;
		}
		$this->blob ??= "\n" . implode( "\n", array_keys( $this->pieces ) ) . "\n";
		return str_contains( $this->blob, $core );
	}

	/** @param list<array{0: int, 1: int, 2: string, 3: string}> $nodes */
	public function covers( array $nodes ): bool {
		foreach ( $nodes as $n ) {
			if ( ! $this->has( $n[3] ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * @param string[] $parts
	 * @return string[]
	 */
	private static function patterns( array $parts ): array {
		$out  = array();
		$last = count( $parts ) - 1;
		for ( $s = 0; $s <= $last; $s++ ) {
			for ( $e = $s; $e <= $last; $e++ ) {
				$run = array_slice( $parts, $s, $e - $s + 1 );
				if ( preg_match_all( '/\p{L}/u', implode( '', $run ) ) < ( 0 === $s && $last === $e ? 4 : 8 ) ) {
					continue;
				}
				$run[0]                    = 0 === $s ? ltrim( $run[0] ) : $run[0];
				$run[ count( $run ) - 1 ] = $last === $e ? rtrim( $run[ count( $run ) - 1 ] ) : $run[ count( $run ) - 1 ];
				$out[]                     = ( $s > 0 ? '.*?' : '' ) . implode( '.*?', array_map( static fn( $p ) => preg_quote( $p, '/' ), $run ) ) . ( $e < $last ? '.*?' : '' );
			}
		}
		return $out;
	}

	/** @return string[] */
	private function compiled(): array {
		if ( null === $this->compiled ) {
			$this->compiled = array();
			foreach ( array_chunk( array_values( array_unique( $this->patterns ) ), 100 ) as $chunk ) {
				$this->compiled[] = '/^(?:' . implode( '|', $chunk ) . ')$/u';
			}
		}
		return $this->compiled;
	}
}
