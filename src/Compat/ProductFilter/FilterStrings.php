<?php

namespace TarkvaAit\Compat\ProductFilter;

defined( 'ABSPATH' ) || exit;

final class FilterStrings {
	public const BLOCK_KEYS = array( 'f_title', 'f_description', 'f_custom_title', 'f_dropdown_first_option_text', 'f_dropdown_search_text', 'f_search_label', 'f_stock_statuses[in]', 'f_stock_statuses[out]', 'f_stock_statuses[on]', 'f_add_text', 'f_add_text5', 'f_checkbox_label', 'f_under_text', 'f_over_text', 'f_custom_text' );

	public const BLOCK_PREFIXES = array( 'f_option_labels[' );

	public const GLOBAL_KEYS = array( 'filtering_button_word', 'show_clean_button_word', 'show_clean_block_word', 'hide_button_hide_text', 'hide_button_show_text', 'text_no_products', 'overlay_word', 'selected_clean_word' );

	public const GLOBAL_INDEX = 999;

	public static function is_block_key( string $key ): bool {
		if ( in_array( $key, self::BLOCK_KEYS, true ) ) {
			return true;
		}
		foreach ( self::BLOCK_PREFIXES as $prefix ) {
			if ( str_starts_with( $key, $prefix ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @param mixed $setting_data
	 * @return array<int, array<string, string>>
	 */
	public static function extract( mixed $setting_data ): array {
		$settings = is_array( $setting_data ) && isset( $setting_data['settings'] ) && is_array( $setting_data['settings'] ) ? $setting_data['settings'] : array();
		$out      = array();
		foreach ( self::GLOBAL_KEYS as $key ) {
			if ( isset( $settings[ $key ] ) && self::is_text( $settings[ $key ] ) ) {
				$out[ self::GLOBAL_INDEX ][ $key ] = (string) $settings[ $key ];
			}
		}
		foreach ( self::blocks( $settings ) as $index => $block ) {
			if ( $index >= self::GLOBAL_INDEX ) {
				break;
			}
			foreach ( $block['settings'] ?? array() as $key => $value ) {
				if ( self::is_block_key( (string) $key ) && self::is_text( $value ) ) {
					$out[ $index ][ (string) $key ] = (string) $value;
				}
			}
		}
		return $out;
	}

	/**
	 * @param array<string, mixed> $settings
	 * @return array<int, array<string, mixed>>
	 */
	public static function blocks( array $settings ): array {
		$order = $settings['filters']['order'] ?? '';
		$list  = is_string( $order ) ? json_decode( $order, true ) : $order;
		if ( ! is_array( $list ) ) {
			return array();
		}
		$out = array();
		foreach ( array_values( $list ) as $i => $block ) {
			if ( is_array( $block ) && isset( $block['settings'] ) && is_array( $block['settings'] ) ) {
				$out[ $i ] = $block;
			}
		}
		return $out;
	}

	/**
	 * @param array<string, mixed> $settings
	 * @param callable(string):?string $tr
	 * @return array<string, mixed>
	 */
	public static function translate_settings( array $settings, callable $tr ): array {
		foreach ( self::GLOBAL_KEYS as $key ) {
			if ( isset( $settings[ $key ] ) && self::is_text( $settings[ $key ] ) ) {
				$settings[ $key ] = $tr( (string) $settings[ $key ] ) ?? $settings[ $key ];
			}
		}
		$order = $settings['filters']['order'] ?? null;
		$list  = is_string( $order ) ? json_decode( $order, true ) : null;
		if ( is_array( $list ) ) {
			foreach ( $list as $i => $block ) {
				if ( is_array( $block ) && isset( $block['settings'] ) && is_array( $block['settings'] ) ) {
					$list[ $i ]['settings'] = self::translate_block( $block['settings'], $tr );
				}
			}
			$encoded = json_encode( $list, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- pure class (no WordPress); plain data.
			if ( is_string( $encoded ) ) {
				$settings['filters']['order'] = $encoded;
			}
		}
		return $settings;
	}

	/**
	 * @param array<string, mixed> $block
	 * @param callable(string):?string $tr
	 * @return array<string, mixed>
	 */
	public static function translate_block( array $block, callable $tr ): array {
		foreach ( $block as $key => $value ) {
			if ( self::is_block_key( (string) $key ) && self::is_text( $value ) ) {
				$block[ $key ] = $tr( (string) $value ) ?? $value;
			}
		}
		return $block;
	}

	private static function is_text( mixed $value ): bool {
		return is_string( $value ) && '' !== trim( $value ) && (bool) preg_match( '/\p{L}/u', $value ) && ! preg_match( '/^#[0-9a-f]{3,8}$/i', trim( $value ) );
	}
}
