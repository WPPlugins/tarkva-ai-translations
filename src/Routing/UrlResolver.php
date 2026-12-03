<?php

namespace TarkvaAit\Routing;

use TarkvaAit\Language\Language;
use TarkvaAit\Language\Registry;

defined( 'ABSPATH' ) || exit;

final class UrlResolver {

	public function __construct(
		private readonly Registry $registry,
		private readonly PathTranslator $paths,
	) {}

	/** @return array{0: string, 1: ?Language} */
	public function to_source( string $url ): array {
		$home = untrailingslashit( (string) get_option( 'home' ) );
		$abs  = str_starts_with( $url, '/' ) ? $home . $url : $url;
		if ( ! str_starts_with( set_url_scheme( $abs, 'http' ), set_url_scheme( $home, 'http' ) ) ) {
			return array( $url, null );
		}
		$rest  = substr( set_url_scheme( $abs, 'http' ), strlen( set_url_scheme( $home, 'http' ) ) );
		$query = '';
		if ( false !== ( $q = strpos( $rest, '?' ) ) ) {
			$query = substr( $rest, $q );
			$rest  = substr( $rest, 0, $q );
		}
		[ $lang, $matched ] = RequestLanguage::detect( $this->registry, RequestLanguage::home_path() . ltrim( $rest, '/' ), array() );
		if ( ! $lang || '' === $matched ) {
			return array( $url, null );
		}
		$after  = (string) preg_replace( '#^/?[^/]+/?#', '', $rest, 1 );
		$result = $this->paths->to_source( $after, $lang->id );
		return array( $home . '/' . ltrim( $result['path'], '/' ) . $query, $lang );
	}

	public function post_id( string $url ): int {
		$source = $this->to_source( $url )[0];
		$src    = $this->registry->source();
		$links  = \TarkvaAit\Plugin::instance()->get( 'links' );
		return $src ? (int) $links->in_language( $src, static fn() => url_to_postid( $source ) ) : url_to_postid( $source );
	}
}
