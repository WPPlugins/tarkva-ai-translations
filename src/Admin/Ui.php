<?php

namespace TarkvaAit\Admin;

defined( 'ABSPATH' ) || exit;

final class Ui {
	public const PRO_URL = 'https://tarkva.com/ai-translations-for-wordpress/';

	public static function date( int $timestamp, bool $time = true ): string {
		return (string) wp_date( $time ? 'd/m/Y H:i' : 'd/m/Y', $timestamp );
	}

	public static function utc_date( string $utc, bool $time = true ): string {
		$stamp = strtotime( $utc . ' UTC' );
		return false === $stamp ? $utc : self::date( $stamp, $time );
	}

	public static function day( string $ymd ): string {
		$stamp = strtotime( $ymd . ' UTC' );
		return false === $stamp ? $ymd : gmdate( 'd/m/Y', $stamp );
	}

	public static function is_pro(): bool {
		return function_exists( 'tarkva_ait_is_pro' ) && tarkva_ait_is_pro();
	}

	public static function page_open( string $title ): void {
		echo '<hr class="wp-header-end tarkva-ait-end">';
		self::bar();
		echo '<div class="wrap tarkva-ait"><h1 class="screen-reader-text">' . esc_html( $title ) . '</h1>';
	}

	private static function bar(): void {
		global $submenu, $plugin_page;
		echo '<div class="tarkva-ait-bar"><div class="tarkva-ait-brand">';
		if ( file_exists( TARKVA_AIT_DIR . 'assets/tarkva-logo.png' ) ) {
			printf( '<a class="tarkva-ait-logo" href="https://tarkva.com" target="_blank" rel="noopener"><img src="%s" alt="Tarkva" width="85" height="26"></a>', esc_url( add_query_arg( 'ver', (string) filemtime( TARKVA_AIT_DIR . 'assets/tarkva-logo.png' ), plugins_url( 'assets/tarkva-logo.png', TARKVA_AIT_FILE ) ) ) );
		}
		echo '<span>' . esc_html__( 'AI Translations', 'tarkva-ai-translations' ) . '</span></div>';
		echo '<nav class="tarkva-ait-nav" aria-label="' . esc_attr__( 'Translation', 'tarkva-ai-translations' ) . '">';
		$items = is_array( $submenu ) && isset( $submenu[ AdminModule::SLUG ] ) ? (array) $submenu[ AdminModule::SLUG ] : array();
		foreach ( $items as $item ) {
			if ( ! is_array( $item ) || ! isset( $item[0], $item[1], $item[2] ) || ! current_user_can( (string) $item[1] ) ) {
				continue;
			}
			$slug = (string) $item[2];
			$url  = admin_url( 'admin.php?page=' . $slug );
			$name = wp_strip_all_tags( (string) $item[0] );
			if ( $slug === (string) $plugin_page ) {
				echo '<a class="is-active" aria-current="page" href="' . esc_url( $url ) . '">' . esc_html( $name ) . '</a>';
			} else {
				echo '<a href="' . esc_url( $url ) . '">' . esc_html( $name ) . '</a>';
			}
		}
		echo '</nav></div>';
	}

	public static function card_open( string $title, bool $pro = false, string $id = '' ): void {
		printf( '<div class="tarkva-ait-card"%s><h2>%s', '' !== $id ? ' id="' . esc_attr( $id ) . '"' : '', esc_html( $title ) );
		if ( $pro ) {
			self::pro_tag();
		}
		echo '</h2>';
	}

	public static function card_close(): void {
		echo '</div>';
	}

	public static function row_open( string $label, string $for = '' ): void {
		echo '<div class="tarkva-ait-row"><div class="tarkva-ait-label">';
		if ( '' !== $for ) {
			printf( '<label for="%s">%s</label>', esc_attr( $for ), esc_html( $label ) );
		} else {
			echo esc_html( $label );
		}
		echo '</div><div>';
	}

	public static function row_close( string $help = '' ): void {
		if ( '' !== $help ) {
			printf( '<p class="description">%s</p>', esc_html( $help ) );
		}
		echo '</div></div>';
	}

	public static function toggle( string $name, bool $checked, string $label = '', string $id = '', string $form = '' ): void {
		printf(
			'<label class="tarkva-ait-toggle"><input type="checkbox" name="%1$s" value="1"%2$s%3$s%4$s><span></span>%5$s</label>',
			esc_attr( $name ),
			checked( $checked, true, false ),
			'' !== $id ? ' id="' . esc_attr( $id ) . '"' : '',
			'' !== $form ? ' form="' . esc_attr( $form ) . '"' : '',
			esc_html( $label )
		);
	}

	/** @param array<string, string> $options */
	public static function choices( string $name, array $options, string $current ): void {
		echo '<div class="tarkva-ait-choices">';
		foreach ( $options as $value => $label ) {
			printf( '<label><input type="radio" name="%1$s" value="%2$s"%3$s> %4$s</label>', esc_attr( $name ), esc_attr( (string) $value ), checked( $current, (string) $value, false ), esc_html( $label ) );
		}
		echo '</div>';
	}

	public static function pro_tag(): void {
		printf( '<span class="%1$s">%2$s</span>', esc_attr( 'tarkva-ait-pro-tag' . ( self::is_pro() ? ' tarkva-ait-pro-tag-active' : '' ) ), esc_html__( 'PRO', 'tarkva-ai-translations' ) );
	}
}
