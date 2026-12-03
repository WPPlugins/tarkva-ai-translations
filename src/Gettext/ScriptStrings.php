<?php

namespace TarkvaAit\Gettext;

use TarkvaAit\Store\Text;

defined( 'ABSPATH' ) || exit;

final class ScriptStrings {
	private const ARGS = array(
		'__'  => array( 0, -1, -1, 1 ),
		'_x'  => array( 0, -1, 1, 2 ),
		'_n'  => array( 0, 1, -1, 3 ),
		'_nx' => array( 0, 1, 3, 4 ),
	);

	/** @return list<array{0: string, 1: string, 2: ?string}> */
	public static function for_handle( string $handle, string $domain ): array {
		$script = wp_scripts()->registered[ $handle ] ?? null;
		$path   = $script && is_string( $script->src ) ? self::path_of( $script->src ) : null;
		if ( null === $path ) {
			return array();
		}
		$key    = 'tarkva_ait_js_' . md5( $path );
		$mtime  = (int) filemtime( $path );
		$cached = get_transient( $key );
		if ( ! is_array( $cached ) || ( $cached['t'] ?? 0 ) !== $mtime ) {
			$js     = (string) file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local script file of this site, read once and cached
			$cached = array( 't' => $mtime, 'e' => self::extract( $js ) );
			set_transient( $key, $cached, MONTH_IN_SECONDS );
		}
		$out = array();
		foreach ( (array) $cached['e'] as $e ) {
			if ( $e[3] === $domain ) {
				$out[] = array( $e[0], $e[1], $e[2] );
			}
		}
		return $out;
	}

	public static function path_of( string $src ): ?string {
		$src = (string) strtok( $src, '?#' );
		if ( str_starts_with( $src, '/' ) && ! str_starts_with( $src, '//' ) ) {
			$site = (array) wp_parse_url( site_url( '/' ) );
			$src  = '//' . (string) ( $site['host'] ?? '' ) . ( isset( $site['port'] ) ? ':' . $site['port'] : '' ) . $src;
		}
		$path = null;
		$rel  = (string) preg_replace( '#^https?:#', '', $src );
		foreach ( self::roots() as [ $url, $dir ] ) {
			$url = trailingslashit( (string) preg_replace( '#^https?:#', '', $url ) );
			if ( str_starts_with( $rel, $url ) ) {
				$path = trailingslashit( $dir ) . ltrim( substr( $rel, strlen( $url ) ), '/' );
				break;
			}
		}
		if ( null === $path || ! str_ends_with( $path, '.js' ) ) {
			return null;
		}
		$real = realpath( $path );
		if ( false === $real || ! is_readable( $real ) ) {
			return null;
		}
		foreach ( self::roots() as [ , $dir ] ) {
			$root = realpath( $dir );
			if ( $root && str_starts_with( $real, trailingslashit( $root ) ) ) {
				return $real;
			}
		}
		return null;
	}

	/** @return list<array{0: string, 1: string}> */
	private static function roots(): array {
		return \TarkvaAit\Core\Locations::code_roots();
	}

	/** @return list<array{0: string, 1: string, 2: ?string, 3: string}> */
	public static function extract( string $js ): array {
		if ( ! preg_match_all( '/(?<![\w$])(__|_x|_nx|_n)\)?\s*\(/', $js, $calls, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
			return array();
		}
		$out  = array();
		$seen = array();
		foreach ( $calls as $c ) {
			$args = self::arguments( $js, (int) $c[0][1] + strlen( $c[0][0] ), 5 );
			[ $m, $p, $x, $d ] = self::ARGS[ $c[1][0] ];
			$msgid   = $args[ $m ] ?? null;
			$domain  = $args[ $d ] ?? null;
			$plural  = $p >= 0 ? ( $args[ $p ] ?? null ) : null;
			$context = $x >= 0 ? ( $args[ $x ] ?? null ) : '';
			if ( ! is_string( $msgid ) || '' === $msgid || ! is_string( $domain ) || ! is_string( $context ) || ( $p >= 0 && ! is_string( $plural ) ) ) {
				continue;
			}
			$key = $domain . "\0" . $context . "\0" . $msgid . "\0" . $plural;
			if ( ! isset( $seen[ $key ] ) ) {
				$seen[ $key ] = true;
				$out[]        = array( $context, $msgid, $plural, $domain );
			}
		}
		return $out;
	}

	/** @return list<string|false> */
	private static function arguments( string $js, int $pos, int $max ): array {
		$args = array();
		$len  = strlen( $js );
		while ( count( $args ) < $max && $pos < $len ) {
			while ( $pos < $len && ctype_space( $js[ $pos ] ) ) {
				++$pos;
			}
			$q = $js[ $pos ] ?? '';
			if ( '"' === $q || "'" === $q ) {
				if ( ! preg_match( '/\G' . $q . '((?:[^' . $q . '\\\\]|\\\\.)*)' . $q . '/s', $js, $m, 0, $pos ) ) {
					return $args;
				}
				$args[] = self::unescape( $m[1] );
				$pos   += strlen( $m[0] );
			} else {
				$depth = 0;
				while ( $pos < $len ) {
					$ch = $js[ $pos ];
					if ( '(' === $ch || '[' === $ch || '{' === $ch ) {
						++$depth;
					} elseif ( ')' === $ch || ']' === $ch || '}' === $ch ) {
						if ( 0 === $depth ) {
							break;
						}
						--$depth;
					} elseif ( ',' === $ch && 0 === $depth ) {
						break;
					}
					++$pos;
				}
				$args[] = false;
			}
			while ( $pos < $len && ctype_space( $js[ $pos ] ) ) {
				++$pos;
			}
			if ( ',' !== ( $js[ $pos ] ?? '' ) ) {
				break;
			}
			++$pos;
		}
		return $args;
	}

	private static function unescape( string $s ): string {
		return (string) preg_replace_callback(
			'/\\\\(u\{[0-9a-fA-F]+\}|u[0-9a-fA-F]{4}|x[0-9a-fA-F]{2}|.)/s',
			static function ( array $m ): string {
				$e = $m[1];
				if ( 'u' === $e[0] && strlen( $e ) > 1 ) {
					return Text::chr( (int) hexdec( trim( substr( $e, 1 ), '{}' ) ) );
				}
				if ( 'x' === $e[0] && 3 === strlen( $e ) ) {
					return Text::chr( (int) hexdec( substr( $e, 1 ) ) );
				}
				return match ( $e ) {
					'n'     => "\n",
					't'     => "\t",
					'r'     => "\r",
					default => $e,
				};
			},
			$s
		);
	}
}
