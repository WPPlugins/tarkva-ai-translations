<?php

namespace TarkvaAit\Compat\ProductFeeds;

use TarkvaAit\Compat\Wpml\WpmlApi;
use TarkvaAit\Language\Language;

defined( 'ABSPATH' ) || exit;

final class FeedLanguage {
	public static function stored( int $feed_id ): string {
		foreach ( array_merge( array( ProductFeedsModule::META ), ProductFeedsModule::OTHER_META ) as $key ) {
			$value = (string) get_post_meta( $feed_id, $key, true );
			if ( '' !== $value ) {
				return $value;
			}
		}
		return '';
	}

	/**
	 * @param Language[] $languages
	 * @return array{kept: string[], unknown: string[]}
	 */
	public static function overview( array $languages ): array {
		global $wpdb;
		$feeds = array();
		foreach ( get_posts( array( 'post_type' => array( 'product-feed', 'adt_product_feed' ), 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids' ) ) as $id ) {
			$feeds[ (string) get_the_title( (int) $id ) ] = self::stored( (int) $id );
		}
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT option_name, option_value FROM %i WHERE option_name LIKE %s', $wpdb->options, 'wf\_feed\_%' ) ) as $row ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a read for a report; no API lists another plugin's options by name
			$feeds[ substr( (string) $row->option_name, 8 ) ] = CtxFeedModule::language_of( (string) $row->option_value );
		}
		$out = array( 'kept' => array(), 'unknown' => array() );
		foreach ( array_filter( $feeds ) as $title => $value ) {
			$lang = self::match( $value, $languages );
			$out[ $lang ? 'kept' : 'unknown' ][] = $title . ': ' . ( $lang ? $lang->name : $value );
		}
		return $out;
	}

	/** @param Language[] $languages */
	public static function match( string $value, array $languages ): ?Language {
		$value = strtolower( str_replace( '-', '_', trim( $value ) ) );
		if ( '' === $value ) {
			return null;
		}
		foreach ( $languages as $lang ) {
			if ( strtolower( $lang->locale ) === $value ) {
				return $lang;
			}
		}
		foreach ( $languages as $lang ) {
			if ( ( null !== $lang->url_slug && strtolower( $lang->url_slug ) === $value ) || WpmlApi::code( $lang ) === $value ) {
				return $lang;
			}
		}
		return null;
	}

	public static function feed_id( mixed $payload ): int {
		if ( ! is_array( $payload ) || ! isset( $payload['info'] ) || ! is_array( $payload['info'] ) ) {
			return 0;
		}
		$id = $payload['info']['post_id'] ?? 0;
		return is_numeric( $id ) ? max( 0, (int) $id ) : 0;
	}

	public static function form_value( mixed $payload, string $key ): ?string {
		$form = is_array( $payload ) ? ( $payload['feed_config'] ?? null ) : null;
		if ( ! is_string( $form ) || ! str_contains( $form, $key ) ) {
			return null;
		}
		parse_str( $form, $fields );
		$value = $fields[ $key ] ?? null;
		return is_string( $value ) ? $value : null;
	}
}
