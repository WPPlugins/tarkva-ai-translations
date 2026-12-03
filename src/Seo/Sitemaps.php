<?php

namespace TarkvaAit\Seo;

use TarkvaAit\Core\Module;
use TarkvaAit\Plugin;

defined( 'ABSPATH' ) || exit;

final class Sitemaps implements Module {

	private Plugin $plugin;

	private ?int $level = null;

	public function register( Plugin $plugin ): void {
		$this->plugin = $plugin;
		if ( ! $plugin->registry()->is_configured() ) {
			return;
		}
		add_filter( 'robots_txt', array( $this, 'robots' ), PHP_INT_MAX, 2 );
		$uri = \TarkvaAit\Core\Request::uri();
		if ( ! is_admin() && preg_match( '#sitemap[^/?]*\.xml(?:\?|$)#i', $uri ) ) {
			$this->level = ob_get_level();
			if ( ob_start( array( $this, 'output' ) ) ) {
				add_action( 'shutdown', array( $this, 'finish' ), 0 );
			}
		}
	}

	public function finish(): void {
		$handlers = ob_list_handlers();
		if ( null !== $this->level && ob_get_level() === $this->level + 1 && self::class . '::output' === end( $handlers ) ) {
			ob_end_flush();
		}
		$this->level = null;
	}

	public function output( string $xml, int $phase = 0 ): string {
		if ( ! ( $phase & PHP_OUTPUT_HANDLER_FINAL ) && ! ( $phase & PHP_OUTPUT_HANDLER_END ) ) {
			return $xml;
		}
		try {
			$home = untrailingslashit( (string) get_option( 'home' ) );
			$lang = $this->plugin->context()->current();
			if ( $lang && ! $lang->is_source() ) {
				return null === $lang->url_slug ? $xml : self::only_language( $xml, $home, $lang->url_slug );
			}
			return self::with_languages( $xml, $home, array_filter( array_column( $this->plugin->registry()->targets( true ), 'url_slug' ) ) );
		} catch ( \Throwable ) {
			return $xml;
		}
	}

	/** @param string[] $slugs */
	public static function with_languages( string $xml, string $home, array $slugs ): string {
		if ( ! str_contains( $xml, '</sitemapindex>' ) || ! preg_match_all( '#<sitemap\b[^>]*>.*?</sitemap>#s', $xml, $entries ) ) {
			return $xml;
		}
		$loc  = '#(<loc>\s*(?:<!\[CDATA\[\s*)?)' . preg_quote( $home, '#' ) . '/#';
		$more = '';
		foreach ( $slugs as $slug ) {
			foreach ( $entries[0] as $entry ) {
				$copy = (string) preg_replace_callback( $loc, static fn( array $m ): string => $m[1] . esc_xml( esc_url_raw( $home . '/' . $slug . '/' ) ), $entry, 1, $found );
				if ( $found ) {
					$more .= $copy . "\n";
				}
			}
		}
		return str_replace( '</sitemapindex>', $more . '</sitemapindex>', $xml );
	}

	public static function only_language( string $xml, string $home, string $slug ): string {
		if ( ! str_contains( $xml, '</urlset>' ) ) {
			return $xml;
		}
		return preg_replace_callback(
			'#<url>.*?</url>\s*#s',
			static function ( array $m ) use ( $home, $slug ): string {
				return ! preg_match( '#<loc>\s*(?:<!\[CDATA\[\s*)?([^<\]\s]+)#', $m[0], $loc ) || self::in_language( $loc[1], $home, $slug ) ? $m[0] : '';
			},
			$xml
		) ?? $xml;
	}

	public static function in_language( string $url, string $home, string $slug ): bool {
		$own = $home . '/' . $slug;
		return ! str_starts_with( $url, $home . '/' ) || $url === $own || str_starts_with( $url, $own . '/' );
	}

	private function index_path(): string {
		$path = did_action( 'init' ) && wp_sitemaps_get_server()->sitemaps_enabled() ? (string) wp_parse_url( get_sitemap_url( 'index' ), PHP_URL_PATH ) : '';
		return (string) apply_filters( 'tarkva_ait_sitemap_index_path', $path );
	}

	/** @param mixed ...$rest */
	public function robots( mixed $output, mixed $public = true, mixed ...$rest ): mixed {
		if ( ! is_string( $output ) || ! $public ) {
			return $output;
		}
		$home_url = untrailingslashit( (string) get_option( 'home' ) );
		$home     = (string) wp_parse_url( $home_url, PHP_URL_PATH );
		$paths    = array();
		$path     = $this->index_path();
		if ( '' !== $path ) {
			$paths[] = '/' . ltrim( substr( $path, strlen( rtrim( $home, '/' ) ) ), '/' );
		}
		if ( preg_match_all( '/^Sitemap:\s*(\S+)\s*$/mi', $output, $m ) ) {
			foreach ( $m[1] as $url ) {
				if ( str_starts_with( $url, $home_url . '/' ) ) {
					$paths[] = '/' . ltrim( substr( $url, strlen( $home_url ) ), '/' );
				}
			}
		}
		$links = $this->plugin->get( 'links' );
		$lines = '';
		foreach ( array_unique( $paths ) as $p ) {
			foreach ( $this->plugin->registry()->targets( true ) as $lang ) {
				$url = esc_url_raw( (string) $links->in_language( $lang, static fn() => home_url( $p ) ) );
				if ( ! str_contains( $output, $url ) && ! str_contains( $lines, $url ) ) {
					$lines .= 'Sitemap: ' . $url . "\n";
				}
			}
		}
		return '' === $lines ? $output : rtrim( $output ) . "\n" . $lines;
	}
}
