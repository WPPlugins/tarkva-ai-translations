<?php

namespace TarkvaAit\Routing;

use TarkvaAit\Language\Language;
use TarkvaAit\Language\Registry;

defined( 'ABSPATH' ) || exit;

final class RequestLanguage {

	public const PARAM = 'tarkva_ait_lang';

	public static function home_path(): string {
		$path = (string) wp_parse_url( (string) get_option( 'home' ), PHP_URL_PATH );
		return '/' . trim( $path, '/' ) . ( '' === trim( $path, '/' ) ? '' : '/' );
	}

	/** @return array{0: ?Language, 1: string} */
	public static function detect( Registry $registry, string $request_uri, array $query ): array {
		$path = (string) wp_parse_url( $request_uri, PHP_URL_PATH );
		$home = self::home_path();
		if ( str_starts_with( $path, $home ) ) {
			$path = substr( $path, strlen( $home ) );
		}
		$first = strtolower( rawurldecode( (string) strtok( ltrim( $path, '/' ), '/' ) ) );
		if ( '' !== $first ) {
			$lang = $registry->by_url_slug( $first );
			if ( $lang && Language::STATUS_DISABLED !== $lang->status ) {
				return array( $lang, $first );
			}
			foreach ( $registry->all() as $t ) {
				if ( in_array( $first, (array) $t->setting( 'url_slug_history', array() ), true ) ) {
					return array( $t, $first );
				}
			}
		}

		$background = wp_doing_ajax() || isset( $query['wc-ajax'] ) || isset( $query['rest_route'] ) || str_starts_with( ltrim( $path, '/' ), rest_get_url_prefix() . '/' );
		$own_call = str_starts_with( \TarkvaAit\Core\Request::user_agent(), 'WordPress/' );
		if ( $background && ! $own_call && isset( $query[ self::PARAM ] ) && is_string( $query[ self::PARAM ] ) ) {
			$lang = $registry->by_url_slug( sanitize_key( $query[ self::PARAM ] ) ) ?? $registry->by_locale( sanitize_text_field( $query[ self::PARAM ] ) );
			if ( $lang && ! $lang->is_source() && Language::STATUS_DISABLED !== $lang->status ) {
				return array( $lang, '' );
			}
		}
		return array( null, '' );
	}
}
