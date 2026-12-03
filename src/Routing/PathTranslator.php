<?php

namespace TarkvaAit\Routing;

use TarkvaAit\Slug\Slug;
use TarkvaAit\Slug\SlugStore;

defined( 'ABSPATH' ) || exit;

final class PathTranslator {

	public function __construct(
		private readonly SlugStore $slugs,
		private readonly RoutePatterns $patterns,
	) {}

	/**
	 * @param string $path
	 * @return array{path: string, historical: bool, changed: bool, fallback: bool}
	 */
	public function to_source( string $path, int $lang_id ): array {
		$key    = \TarkvaAit\Store\Cache::key( (string) $lang_id, 'path', \TarkvaAit\Store\Cache::path_generation( $lang_id ), md5( $path ) );
		$cached = \TarkvaAit\Store\Cache::get( $key );
		if ( is_array( $cached ) && isset( $cached['path'] ) ) {
			return $cached;
		}
		$result = $this->resolve( $path, $lang_id );
		\TarkvaAit\Store\Cache::set( $key, $result );
		return $result;
	}

	/** @return array{path: string, historical: bool, changed: bool, fallback: bool} */
	private function resolve( string $path, int $lang_id ): array {
		$trailing = str_ends_with( $path, '/' );
		$parts    = array_values( array_filter( explode( '/', $path ), static fn( $p ) => '' !== $p ) );
		if ( ! $parts ) {
			return array( 'path' => $path, 'historical' => false, 'changed' => false, 'fallback' => false );
		}

		$canon = array_map( static fn( $p ) => Slug::from_input( $p )->value, $parts );
		$rows  = $this->slugs->lookup( $lang_id, $canon );
		$bases = array_flip( $this->slugs->bases( $lang_id ) );

		$by_slug = array();
		foreach ( $rows as $r ) {
			$by_slug[ $r->slug ][] = $r;
		}

		$out        = array();
		$prefix     = array();
		$historical = false;
		$changed    = false;
		$fallback   = false;
		$prev       = null;
		foreach ( $parts as $i => $raw ) {
			$slug = $canon[ $i ];
			$row  = $this->choose( $by_slug[ $slug ] ?? array(), $prev, $prefix, ! isset( $parts[ $i + 1 ] ) );
			if ( $row && isset( $canon[ $i + 1 ] ) && $this->literal_wins( $prefix, $raw, $row, $by_slug[ $canon[ $i + 1 ] ] ?? array() ) ) {
				$row = null;
			}
			if ( $row ) {
				$source = $this->source_slug( (int) $row->object_type, (int) $row->object_id );
				if ( null !== $source ) {
					$out[]      = $source;
					$prefix[]   = array( 'ns' => (string) $row->namespace, 'src' => $source );
					$changed    = $changed || $source !== $raw;
					$historical = $historical || ! (int) $row->is_current;
					$prev       = $row;
					continue;
				}
			}
			if ( isset( $bases[ $slug ] ) ) {
				$source   = Slug::from_canonical( $bases[ $slug ] )->to_url_segment();
				$out[]    = $source;
				$prefix[] = array( 'ns' => null, 'src' => $source );
				$changed  = true;
				$prev     = null;
				continue;
			}
			$out[]    = $raw;
			$prefix[] = array( 'ns' => null, 'src' => $raw );
			$fallback = true;
			$prev     = null;
		}

		return array(
			'path'       => implode( '/', $out ) . ( $trailing ? '/' : '' ),
			'historical' => $historical,
			'changed'    => $changed,
			'fallback'   => $fallback,
		);
	}

	private function choose( array $candidates, ?object $prev, array $prefix, bool $last = false ): ?object {
		if ( ! $candidates ) {
			return null;
		}
		if ( 1 === count( $candidates ) ) {
			return $candidates[0];
		}
		$fits = array();
		foreach ( array( $last, false ) as $complete ) {
			foreach ( $candidates as $c ) {
				$fits[ spl_object_id( $c ) ] = $this->patterns->fits( $prefix, (string) $c->namespace, $complete );
			}
			if ( max( $fits ) >= 0 ) {
				break;
			}
		}
		usort(
			$candidates,
			static function ( $a, $b ) use ( $prev, $fits ) {
				$fit   = static fn( $r ) => $fits[ spl_object_id( $r ) ] < 0 ? 0 : 8 + 8 * $fits[ spl_object_id( $r ) ];
				$score = static fn( $r ) => $fit( $r )
					+ ( $prev && (int) $r->parent_id === (int) $prev->object_id ? 4 : 0 )
					+ ( (int) $r->is_current ? 2 : 0 )
					+ ( 0 === (int) $r->parent_id ? 1 : 0 );
				return $score( $b ) <=> $score( $a );
			}
		);
		return $candidates[0];
	}

	/**
	 * @param array<int, array{ns: string|null, src: string}> $prefix
	 * @param object[] $next
	 */
	private function literal_wins( array $prefix, string $raw, object $row, array $next ): bool {
		if ( ! $next ) {
			return false;
		}
		$as_literal = array_merge( $prefix, array( array( 'ns' => null, 'src' => $raw ) ) );
		$as_object  = array_merge( $prefix, array( array( 'ns' => (string) $row->namespace, 'src' => (string) $this->source_slug( (int) $row->object_type, (int) $row->object_id ) ) ) );
		$best       = fn( array $pre ) => max( array_map( fn( $c ) => $this->patterns->fits( $pre, (string) $c->namespace ), $next ) );
		$literal    = $best( $as_literal );
		return $literal > 0 && $literal > $best( $as_object );
	}

	private function source_slug( int $type, int $id ): ?string {
		if ( SlugStore::TYPE_POST === $type ) {
			$name = get_post_field( 'post_name', $id, 'raw' );
			return is_string( $name ) && '' !== $name ? $name : null;
		}
		if ( SlugStore::TYPE_TERM === $type ) {
			$term = get_term( $id );
			return $term instanceof \WP_Term ? $term->slug : null;
		}
		return null;
	}
}
