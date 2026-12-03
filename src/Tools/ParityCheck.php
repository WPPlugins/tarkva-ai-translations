<?php

namespace TarkvaAit\Tools;

use TarkvaAit\Plugin;

defined( 'ABSPATH' ) || exit;

final class ParityCheck {

	public const COLUMNS = array( 'url', 'language', 'status', 'final_url', 'object', 'canonical_match', 'problem', 'canonical_url', 'expected_url', 'original_url', 'found_in' );

	private const MAX_SITEMAPS = 200;

	private ObjectResolver $resolver;

	/** @var array<string, int> */
	private array $summary = array();

	/**
	 * @param array<string, string> $map_host
	 * @param int $limit
	 * @param bool $discover
	 */
	public function __construct(
		private readonly Plugin $plugin,
		private readonly HttpProbe $http,
		private readonly array $map_host = array(),
		private readonly int $limit = 0,
		private readonly bool $discover = true,
	) {
		$this->resolver = new ObjectResolver( $plugin );
	}

	/** @return array<string, string> */
	public static function from_list( string $text ): array {
		$home = untrailingslashit( (string) get_option( 'home' ) );
		$out  = array();
		foreach ( preg_split( '/\R/', $text ) ?: array() as $line ) {
			$line = trim( $line );
			if ( '' === $line || str_starts_with( $line, '#' ) ) {
				continue;
			}
			$out[ str_starts_with( $line, '/' ) ? $home . $line : $line ] = 'list';
		}
		return $out;
	}

	/**
	 * @param callable(string): void|null $log
	 * @return array<string, string>
	 */
	public function from_sitemap( string $sitemap, ?callable $log = null ): array {
		$queue = array( $sitemap );
		$seen  = array();
		$out   = array();
		while ( $queue && count( $seen ) < self::MAX_SITEMAPS ) {
			$url = (string) array_shift( $queue );
			if ( isset( $seen[ $url ] ) ) {
				continue;
			}
			$seen[ $url ] = true;
			$first        = $this->http->get( $url );
			$res          = $this->http->follow( $url, $first );
			if ( 200 !== $res['status'] ) {
				if ( $log ) {
					$log( sprintf( 'Sitemap %s: HTTP %d%s', $url, $res['status'], '' !== $first['error'] ? ' ' . $first['error'] : '' ) );
				}
				continue;
			}
			$map = PageSignals::sitemap( $res['body'] );
			if ( 'index' === $map['type'] ) {
				array_push( $queue, ...$map['locs'] );
				continue;
			}
			foreach ( $map['locs'] as $loc ) {
				$out[ $loc ] ??= 'sitemap';
			}
			foreach ( $map['alternates'] as $alt ) {
				$out[ $alt ] ??= 'sitemap-alternate';
			}
			if ( $log ) {
				$log( sprintf( 'Sitemap %s: %d URLs', $url, count( $map['locs'] ) ) );
			}
		}
		return $out;
	}

	/**
	 * @param array<string, string> $seeds
	 * @param callable(array<string, string>): void $emit
	 * @param callable(int, int): void|null $progress
	 * @return array<string, int>
	 */
	public function run( array $seeds, callable $emit, ?callable $progress = null ): array {
		$this->summary = array( 'checked' => 0, 'ok' => 0 );
		$queue         = $seeds;
		$done          = array();
		while ( $queue && ( 0 === $this->limit || $this->summary['checked'] < $this->limit ) ) {
			$room  = 0 === $this->limit ? PHP_INT_MAX : $this->limit - $this->summary['checked'];
			$batch = array_slice( $queue, 0, min( $this->http->concurrency(), $room ), true );
			foreach ( array_keys( $batch ) as $u ) {
				unset( $queue[ $u ] );
				$done[ $u ] = true;
			}

			$targets = array();
			foreach ( $batch as $original => $found ) {
				$targets[ $original ] = $this->map( $original );
			}
			$responses = $this->http->get_many( array_values( $targets ) );

			$pages = array();
			if ( $this->discover ) {
				$foreign = array_keys( array_filter( $targets, static fn( $t, $o ) => $t !== $o, ARRAY_FILTER_USE_BOTH ) );
				$pages   = $foreign ? $this->http->get_many( $foreign ) : array();
			}

			foreach ( $batch as $original => $found ) {
				$target = $targets[ $original ];
				$first  = $responses[ $target ] ?? array( 'status' => 0, 'location' => '', 'body' => '', 'error' => 'no response' );
				if ( $this->discover ) {
					$page = $original === $target ? $first : ( $pages[ $original ] ?? null );
					if ( $page && 200 === $page['status'] ) {
						foreach ( PageSignals::alternates( $page['body'], $original ) as $alt ) {
							if ( ! isset( $done[ $alt ] ) && ! isset( $queue[ $alt ] ) && self::same_host( $alt, $original ) ) {
								$queue[ $alt ] = 'hreflang';
							}
						}
					}
				}
				$emit( $this->check( $original, $target, $found, $first ) );
			}
			if ( $progress ) {
				$progress( $this->summary['checked'], count( $queue ) );
			}
		}
		$this->summary['not_checked'] = count( $queue );
		return $this->summary;
	}

	/**
	 * @param array{status: int, location: string, body: string, error: string} $first
	 * @return array<string, string>
	 */
	private function check( string $original, string $url, string $found, array $first ): array {
		$problems = array();
		$final    = $this->http->follow( $url, $first );
		$res      = $this->resolver->resolve( $url );
		$lang     = $res['lang'];
		$status   = $first['status'];

		if ( 0 === $status ) {
			$problems[] = 'request_failed: ' . $first['error'];
		} elseif ( $status >= 300 && $status < 400 ) {
			$problems[] = $final['loop'] ? 'redirect_loop' : 'redirect';
			if ( ! $final['loop'] && 200 !== $final['status'] ) {
				$problems[] = 'final_status_' . $final['status'];
			}
		} elseif ( 404 === $status || 410 === $status ) {
			$problems[] = 'not_found';
		} elseif ( $status >= 500 ) {
			$problems[] = 'server_error';
		} elseif ( 200 !== $status ) {
			$problems[] = 'status_' . $status;
		}
		if ( ! $res['on_site'] ) {
			$problems[] = 'not_on_this_site';
		}

		$canonical = '';
		$match     = '';
		if ( 200 === $status ) {
			if ( '' === $res['object'] ) {
				$problems[] = 'no_object';
			}
			$canonical = (string) PageSignals::canonical( $first['body'], $url );
			$compare   = '' !== $canonical ? $canonical : $res['expected'];
			if ( '' !== $compare ) {
				$match = ObjectResolver::same_path( $compare, $url ) ? 'yes' : 'no';
				if ( 'no' === $match ) {
					$problems[] = 'canonical_mismatch';
				}
			}
			$html_lang = PageSignals::html_lang( $first['body'] );
			if ( $lang && null !== $html_lang && strtolower( (string) strtok( $html_lang, '-_' ) ) !== strtolower( (string) strtok( $lang->hreflang, '-_' ) ) ) {
				$problems[] = 'wrong_language: page is ' . $html_lang;
			}
		}

		++$this->summary['checked'];
		if ( ! $problems ) {
			++$this->summary['ok'];
		}
		$this->count( 'status_' . $status );
		$this->count( 'lang_' . ( $lang ? $lang->locale : '-' ) );
		foreach ( $problems as $p ) {
			$this->count( 'problem_' . (string) strtok( $p, ':' ) );
		}

		return array(
			'url'             => $url,
			'language'        => $lang ? $lang->locale : '',
			'status'          => (string) $status,
			'final_url'       => $final['url'],
			'object'          => $res['object'],
			'canonical_match' => $match,
			'problem'         => implode( '; ', $problems ),
			'canonical_url'   => $canonical,
			'expected_url'    => $res['expected'],
			'original_url'    => $original === $url ? '' : $original,
			'found_in'        => $found,
		);
	}

	public function map( string $url ): string {
		$p = wp_parse_url( $url );
		if ( ! is_array( $p ) || empty( $p['host'] ) ) {
			return $url;
		}
		$host = strtolower( (string) $p['host'] ) . ( isset( $p['port'] ) ? ':' . $p['port'] : '' );
		foreach ( $this->map_host as $old => $new ) {
			if ( strtolower( $old ) === $host ) {
				$scheme = (string) ( wp_parse_url( (string) get_option( 'home' ), PHP_URL_SCHEME ) ?: ( $p['scheme'] ?? 'http' ) );
				return $scheme . '://' . $new . ( $p['path'] ?? '/' ) . ( isset( $p['query'] ) ? '?' . $p['query'] : '' );
			}
		}
		return $url;
	}

	private static function same_host( string $a, string $b ): bool {
		$h = static fn( string $u ): string => strtolower( (string) wp_parse_url( $u, PHP_URL_HOST ) ) . ':' . (string) wp_parse_url( $u, PHP_URL_PORT );
		return $h( $a ) === $h( $b );
	}

	private function count( string $key ): void {
		$this->summary[ $key ] = ( $this->summary[ $key ] ?? 0 ) + 1;
	}
}
