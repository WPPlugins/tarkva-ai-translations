<?php

namespace TarkvaAit\Routing;

defined( 'ABSPATH' ) || exit;

final class RoutePatterns {

	public const ANY = '*';

	/** @var array<int, array<int, array{t:string, v:string, h:bool}>>|null */
	private ?array $patterns = null;

	/** @return array<int, array<int, array{t:string, v:string, h:bool}>> */
	public function all(): array {
		if ( null === $this->patterns ) {
			$this->patterns = $this->build();
		}
		return $this->patterns;
	}

	public function fits( array $prefix, string $ns, bool $complete = false ): int {
		$best = -1;
		foreach ( $this->all() as $pattern ) {
			$best = max( $best, $this->match( $pattern, 0, $prefix, 0, $ns, 0, $complete ) );
		}
		return $best;
	}

	private function match( array $pattern, int $pi, array $prefix, int $si, string $ns, int $exact, bool $complete = false ): int {
		if ( $si === count( $prefix ) ) {
			$end = count( $pattern );
			if ( isset( $pattern[ $pi ] ) && 'ns' === $pattern[ $pi ]['t'] && $pattern[ $pi ]['v'] === $ns && ( ! $complete || $pi === $end - 1 ) ) {
				return $exact;
			}
			$prev = $pattern[ $pi - 1 ] ?? null;
			return $prev && 'ns' === $prev['t'] && $prev['h'] && $prev['v'] === $ns && ( ! $complete || $pi === $end ) ? $exact : -1;
		}
		if ( ! isset( $pattern[ $pi ] ) ) {
			return -1;
		}
		$tok = $pattern[ $pi ];
		$seg = $prefix[ $si ];
		$hit = match ( $tok['t'] ) {
			'lit' => strtolower( rawurldecode( $seg['src'] ) ) === $tok['v'] ? 1 : -1,
			'any' => 0,
			'ns'  => null === $seg['ns'] ? 0 : ( $seg['ns'] === $tok['v'] ? 1 : -1 ),
			default => -1,
		};
		if ( $hit < 0 ) {
			return -1;
		}
		$best = -1;
		if ( 'ns' === $tok['t'] && $tok['h'] ) {
			$best = $this->match( $pattern, $pi, $prefix, $si + 1, $ns, $exact + $hit, $complete );
		}
		return max( $best, $this->match( $pattern, $pi + 1, $prefix, $si + 1, $ns, $exact + $hit, $complete ) );
	}

	private function build(): array {
		global $wp_rewrite;
		$out = array();

		$out[] = array( $this->ns( 'post:page', true ) );

		$struct = trim( (string) get_option( 'permalink_structure' ), '/' );
		if ( '' !== $struct ) {
			$out[] = $this->tokens( $struct, 'post' );
		}

		foreach ( get_post_types( array( 'public' => true, '_builtin' => false ), 'objects' ) as $pt ) {
			if ( ! is_array( $pt->rewrite ) ) {
				continue;
			}
			$slug  = trim( (string) ( $pt->rewrite['slug'] ?? $pt->name ), '/' );
			$toks  = '' === $slug ? array() : $this->tokens( $slug, null );
			$toks[] = $this->ns( 'post:' . $pt->name, (bool) $pt->hierarchical );
			$out[] = $toks;
		}

		foreach ( get_taxonomies( array( 'public' => true ), 'objects' ) as $tax ) {
			if ( ! is_array( $tax->rewrite ) ) {
				continue;
			}
			$slug   = trim( (string) ( $tax->rewrite['slug'] ?? $tax->name ), '/' );
			if ( 'category' === $tax->name ) {
				$slug = trim( (string) get_option( 'category_base' ), '/' ) ?: 'category';
			} elseif ( 'post_tag' === $tax->name ) {
				$slug = trim( (string) get_option( 'tag_base' ), '/' ) ?: 'tag';
			}
			$toks   = '' === $slug ? array() : $this->tokens( $slug, null );
			$toks[] = $this->ns( 'term:' . $tax->name, ! empty( $tax->rewrite['hierarchical'] ) );
			$out[]  = $toks;
		}

		unset( $wp_rewrite );
		return $out;
	}

	private function tokens( string $structure, ?string $post_type ): array {
		$toks = array();
		foreach ( explode( '/', $structure ) as $part ) {
			if ( '' === $part ) {
				continue;
			}
			if ( preg_match( '/^%([a-z0-9_-]+)%$/', $part, $m ) ) {
				$tag = $m[1];
				if ( 'postname' === $tag && $post_type ) {
					$toks[] = $this->ns( 'post:' . $post_type, false );
				} elseif ( 'category' === $tag ) {
					$toks[] = $this->ns( 'term:category', true );
				} elseif ( taxonomy_exists( $tag ) ) {
					$toks[] = $this->ns( 'term:' . $tag, is_taxonomy_hierarchical( $tag ) );
				} else {
					$toks[] = array( 't' => 'any', 'v' => self::ANY, 'h' => false );
				}
			} else {
				$toks[] = array( 't' => 'lit', 'v' => strtolower( $part ), 'h' => false );
			}
		}
		return $toks;
	}

	private function ns( string $ns, bool $hierarchical ): array {
		return array( 't' => 'ns', 'v' => $ns, 'h' => $hierarchical );
	}
}
