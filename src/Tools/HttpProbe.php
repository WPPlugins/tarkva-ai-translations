<?php

namespace TarkvaAit\Tools;

defined( 'ABSPATH' ) || exit;

final class HttpProbe {
	private const MAX_BODY = 1048576;

	/**
	 * @param array<string, string> $resolve
	 * @param float $timeout
	 * @param int $delay_ms
	 * @param int $concurrency
	 */
	public function __construct(
		private readonly array $resolve = array(),
		private readonly float $timeout = 10.0,
		private readonly int $delay_ms = 200,
		private readonly int $concurrency = 1,
	) {}

	public function concurrency(): int {
		return max( 1, $this->concurrency );
	}

	/**
	 * @param string[] $urls
	 * @return array<string, array{status: int, location: string, body: string, error: string}>
	 */
	public function get_many( array $urls ): array {
		$urls = array_values( array_unique( $urls ) );
		if ( ! $urls ) {
			return array();
		}
		if ( 1 === count( $urls ) || $this->concurrency() <= 1 || ! class_exists( '\WpOrg\Requests\Requests' ) ) {
			$out = array();
			foreach ( $urls as $u ) {
				$out[ $u ] = $this->get( $u );
			}
			return $out;
		}
		$out = array();
		foreach ( array_chunk( $urls, $this->concurrency() ) as $chunk ) {
			$requests = array();
			foreach ( $chunk as $i => $u ) {
				[ $connect, $headers ] = $this->target( $u );
				$requests[ $i ]        = array(
					'url'     => $connect,
					'headers' => $headers,
					'type'    => 'GET',
				);
			}
			$responses = \WpOrg\Requests\Requests::request_multiple(
				$requests,
				array(
					'timeout'          => $this->timeout,
					'connect_timeout'  => min( 5.0, $this->timeout ),
					'follow_redirects' => false,
					'useragent'        => self::user_agent(),
				)
			);
			foreach ( $chunk as $i => $u ) {
				$r = $responses[ $i ] ?? null;
				if ( $r instanceof \WpOrg\Requests\Response ) {
					$out[ $u ] = array(
						'status'   => (int) $r->status_code,
						'location' => (string) ( $r->headers['location'] ?? '' ),
						'body'     => substr( (string) $r->body, 0, self::MAX_BODY ),
						'error'    => '',
					);
				} else {
					$out[ $u ] = array(
						'status'   => 0,
						'location' => '',
						'body'     => '',
						'error'    => $r instanceof \Throwable ? $r->getMessage() : 'no response',
					);
				}
			}
			$this->pause();
		}
		return $out;
	}

	/** @return array{status: int, location: string, body: string, error: string} */
	public function get( string $url ): array {
		[ $connect, $headers ] = $this->target( $url );
		$r                     = wp_remote_get(
			$connect,
			array(
				'timeout'             => $this->timeout,
				'redirection'         => 0,
				'headers'             => $headers,
				'cookies'             => array(),
				'user-agent'          => self::user_agent(),
				'limit_response_size' => self::MAX_BODY,
			)
		);
		$this->pause();
		if ( is_wp_error( $r ) ) {
			return array( 'status' => 0, 'location' => '', 'body' => '', 'error' => $r->get_error_message() );
		}
		return array(
			'status'   => (int) wp_remote_retrieve_response_code( $r ),
			'location' => (string) wp_remote_retrieve_header( $r, 'location' ),
			'body'     => (string) wp_remote_retrieve_body( $r ),
			'error'    => '',
		);
	}

	/**
	 * @param array{status: int, location: string, body: string, error: string} $first
	 * @return array{url: string, status: int, hops: int, loop: bool, body: string}
	 */
	public function follow( string $url, array $first, int $max = 3 ): array {
		$seen = array( $url => true );
		$res  = $first;
		$hops = 0;
		while ( $res['status'] >= 300 && $res['status'] < 400 && '' !== $res['location'] && $hops < $max ) {
			$url = PageSignals::absolute( $res['location'], $url );
			if ( isset( $seen[ $url ] ) ) {
				return array( 'url' => $url, 'status' => $res['status'], 'hops' => $hops + 1, 'loop' => true, 'body' => '' );
			}
			$seen[ $url ] = true;
			$res          = $this->get( $url );
			++$hops;
		}
		return array( 'url' => $url, 'status' => $res['status'], 'hops' => $hops, 'loop' => false, 'body' => $res['body'] );
	}

	/** @return array{0: string, 1: array<string, string>} */
	private function target( string $url ): array {
		$p = wp_parse_url( $url );
		if ( ! is_array( $p ) || empty( $p['host'] ) ) {
			return array( $url, array() );
		}
		$host = strtolower( (string) $p['host'] ) . ( isset( $p['port'] ) ? ':' . $p['port'] : '' );
		if ( ! isset( $this->resolve[ $host ] ) ) {
			return array( $url, array() );
		}
		$auth    = (string) ( $p['scheme'] ?? 'http' ) . '://' . $this->resolve[ $host ];
		$connect = $auth . ( $p['path'] ?? '/' ) . ( isset( $p['query'] ) ? '?' . $p['query'] : '' );
		return array( $connect, array( 'Host' => $host ) );
	}

	private function pause(): void {
		if ( $this->delay_ms > 0 ) {
			usleep( $this->delay_ms * 1000 );
		}
	}

	private static function user_agent(): string {
		return 'Mozilla/5.0 (compatible; tarkva-ait-parity/' . ( defined( 'TARKVA_AIT_VERSION' ) ? TARKVA_AIT_VERSION : '1' ) . '; +' . (string) get_option( 'home' ) . ')';
	}
}
