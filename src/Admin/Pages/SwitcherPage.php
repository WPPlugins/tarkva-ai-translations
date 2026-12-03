<?php

namespace TarkvaAit\Admin\Pages;

use TarkvaAit\Admin\AdminModule;
use TarkvaAit\Admin\Ui;
use TarkvaAit\Frontend\SwitcherSettings;
use TarkvaAit\Plugin;

defined( 'ABSPATH' ) || exit;

final class SwitcherPage {
	public function __construct( Plugin $plugin ) {
		unset( $plugin );
	}

	public function title(): string {
		return __( 'Language switcher', 'tarkva-ai-translations' );
	}

	public function register_actions(): void {
		add_action( 'admin_post_tarkva_ait_save_switcher', array( $this, 'save' ) );
	}

	public function render(): void {
		$o = SwitcherSettings::get();
		Ui::page_open( __( 'Language switcher', 'tarkva-ai-translations' ) );
		AdminModule::notice();
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'tarkva_ait_save_switcher' );
		echo '<input type="hidden" name="action" value="tarkva_ait_save_switcher">';
		$positions = array(
			'bottom-right' => __( 'Bottom right', 'tarkva-ai-translations' ),
			'bottom-left'  => __( 'Bottom left', 'tarkva-ai-translations' ),
			'top-right'    => __( 'Top right', 'tarkva-ai-translations' ),
			'top-left'     => __( 'Top left', 'tarkva-ai-translations' ),
		);
		$displays  = array(
			'flag_name' => __( 'Flag and name', 'tarkva-ai-translations' ),
			'name'      => __( 'Name', 'tarkva-ai-translations' ),
			'flag_code' => __( 'Flag and code', 'tarkva-ai-translations' ),
			'code'      => __( 'Code', 'tarkva-ai-translations' ),
			'flag'      => __( 'Flag', 'tarkva-ai-translations' ),
		);
		$styles    = array(
			'dropdown' => __( 'Dropdown', 'tarkva-ai-translations' ),
			'list'     => __( 'List', 'tarkva-ai-translations' ),
		);

		Ui::card_open( __( 'Floating switcher', 'tarkva-ai-translations' ) );
		echo '<div class="tarkva-ait-pair"><div><h3>' . esc_html__( 'Desktop', 'tarkva-ai-translations' ) . '</h3>';
		Ui::row_open( __( 'Show on desktop', 'tarkva-ai-translations' ) );
		Ui::toggle( 'floating', (bool) $o['floating'] );
		Ui::row_close();
		Ui::row_open( __( 'Position', 'tarkva-ai-translations' ) );
		Ui::choices( 'floating_pos', $positions, (string) $o['floating_pos'] );
		Ui::row_close();
		echo '</div><div><h3>' . esc_html__( 'Mobile', 'tarkva-ai-translations' ) . '</h3>';
		Ui::row_open( __( 'Show on mobile', 'tarkva-ai-translations' ) );
		Ui::toggle( 'floating_mobile', (bool) $o['floating_mobile'] );
		Ui::row_close();
		Ui::row_open( __( 'Position', 'tarkva-ai-translations' ) );
		Ui::choices( 'floating_pos_mobile', $positions, (string) $o['floating_pos_mobile'] );
		Ui::row_close();
		echo '</div></div>';
		Ui::card_close();

		Ui::card_open( __( 'Shortcode and block', 'tarkva-ai-translations' ) );
		Ui::row_open( __( 'Shortcode', 'tarkva-ai-translations' ), 'tarkva-ait-ls-shortcode' );
		echo '<input type="text" id="tarkva-ait-ls-shortcode" class="regular-text code" value="[tarkva_ait_switcher]" readonly data-tarkva-ait-select>';
		Ui::row_close( __( 'Paste it into any page, post or widget. In the block editor, add the Language switcher block instead.', 'tarkva-ai-translations' ) );
		Ui::row_open( __( 'Style', 'tarkva-ai-translations' ) );
		Ui::choices( 'style', $styles, (string) $o['style'] );
		Ui::row_close();
		Ui::card_close();

		Ui::card_open( __( 'Menu item', 'tarkva-ai-translations' ) );
		Ui::row_open( __( 'Add to a menu', 'tarkva-ai-translations' ) );
		echo '<p>' . wp_kses( sprintf( /* translators: 1: URL of the Menus screen, 2: the link to enter */ __( 'In <a href="%1$s">Appearance → Menus</a>, add a Custom Link with the URL %2$s.', 'tarkva-ai-translations' ), esc_url( admin_url( 'nav-menus.php' ) ), '<code>#tarkva-ait-switcher</code>' ), array( 'a' => array( 'href' => true ), 'code' => array() ) ) . '</p>';
		Ui::row_close();
		Ui::row_open( __( 'Style', 'tarkva-ai-translations' ) );
		Ui::choices( 'menu_style', $styles, (string) $o['menu_style'] );
		Ui::row_close();
		Ui::row_open( __( 'Show', 'tarkva-ai-translations' ) );
		Ui::choices( 'menu_display', $displays, (string) $o['menu_display'] );
		Ui::row_close();
		Ui::card_close();

		Ui::card_open( __( 'Display', 'tarkva-ai-translations' ) );
		Ui::row_open( __( 'Show in floating and shortcode', 'tarkva-ai-translations' ) );
		Ui::choices( 'display', $displays, (string) $o['display'] );
		Ui::row_close();
		Ui::row_open( __( 'Language names', 'tarkva-ai-translations' ) );
		Ui::choices( 'names', array( 'native' => __( 'Native', 'tarkva-ai-translations' ), 'english' => __( 'English', 'tarkva-ai-translations' ), 'site' => __( 'Page language', 'tarkva-ai-translations' ) ), (string) $o['names'] );
		Ui::row_close( __( 'Page language: names in the language the visitor is reading.', 'tarkva-ai-translations' ) );
		Ui::row_open( __( 'Flag shape', 'tarkva-ai-translations' ) );
		Ui::choices( 'flag_shape', array( 'rect' => __( 'Rectangle', 'tarkva-ai-translations' ), 'square' => __( 'Square', 'tarkva-ai-translations' ), 'circle' => __( 'Circle', 'tarkva-ai-translations' ) ), (string) $o['flag_shape'] );
		Ui::row_close();
		Ui::row_open( __( 'Dropdown opens on', 'tarkva-ai-translations' ) );
		Ui::choices( 'open_on', array( 'hover' => __( 'Hover', 'tarkva-ai-translations' ), 'click' => __( 'Click', 'tarkva-ai-translations' ) ), (string) $o['open_on'] );
		Ui::row_close();
		Ui::card_close();

		Ui::card_open( __( 'Design', 'tarkva-ai-translations' ) );
		Ui::row_open( __( 'Size', 'tarkva-ai-translations' ) );
		Ui::choices( 'size', array( 'small' => __( 'Small', 'tarkva-ai-translations' ), 'normal' => __( 'Normal', 'tarkva-ai-translations' ), 'large' => __( 'Large', 'tarkva-ai-translations' ) ), (string) $o['size'] );
		Ui::row_close();
		Ui::row_open( __( 'Rounded corners', 'tarkva-ai-translations' ), 'tarkva-ait-ls-radius' );
		echo '<input type="number" id="tarkva-ait-ls-radius" name="radius" min="0" max="30" value="' . esc_attr( (string) (int) $o['radius'] ) . '" class="small-text"> px';
		Ui::row_close();
		Ui::row_open( __( 'Transparent background', 'tarkva-ai-translations' ) );
		Ui::toggle( 'bg_transparent', (bool) $o['bg_transparent'] );
		Ui::row_close( __( 'The language button shows the page behind it. The language list always keeps its background.', 'tarkva-ai-translations' ) );
		foreach ( array( 'bg' => __( 'Background', 'tarkva-ai-translations' ), 'hover_bg' => __( 'Hover background', 'tarkva-ai-translations' ), 'text' => __( 'Text', 'tarkva-ai-translations' ), 'border' => __( 'Border', 'tarkva-ai-translations' ) ) as $k => $label ) {
			Ui::row_open( $label, 'tarkva-ait-ls-' . $k );
			echo '<input type="color" id="tarkva-ait-ls-' . esc_attr( $k ) . '" name="' . esc_attr( $k ) . '" value="' . esc_attr( (string) $o[ $k ] ) . '"> <code>' . esc_html( (string) $o[ $k ] ) . '</code>';
			Ui::row_close();
		}
		Ui::card_close();

		Ui::card_open( __( 'Automatic language', 'tarkva-ai-translations' ), true );
		if ( has_action( 'tarkva_ait_switcher_settings' ) ) {
			do_action( 'tarkva_ait_switcher_settings' );
		} else {
			echo '<p>' . esc_html__( 'Serve first-time visitors their browser language and remember their language preference.', 'tarkva-ai-translations' ) . '</p>';
		}
		Ui::card_close();

		echo '<div class="tarkva-ait-actions">';
		submit_button( __( 'Save changes', 'tarkva-ai-translations' ), 'primary', 'submit', false );
		echo ' <label><input type="checkbox" name="reset" value="1"> ' . esc_html__( 'Restore defaults', 'tarkva-ai-translations' ) . '</label></div>';
		echo '</form></div>';
	}

	public function save(): void {
		check_admin_referer( 'tarkva_ait_save_switcher' );
		AdminModule::allowed();
		if ( ! empty( $_POST['reset'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce and capability checked by AdminModule::check() above
			delete_option( SwitcherSettings::OPTION );
		} else {
			$in = array();
			foreach ( array_keys( SwitcherSettings::defaults() ) as $k ) {
				if ( isset( $_POST[ $k ] ) ) {
					$in[ $k ] = sanitize_text_field( wp_unslash( $_POST[ $k ] ) );
				}
			}
			foreach ( array( 'floating', 'floating_mobile', 'bg_transparent' ) as $k ) {
				$in[ $k ] = ! empty( $_POST[ $k ] );
			}
			update_option( SwitcherSettings::OPTION, SwitcherSettings::sanitize( $in, SwitcherSettings::defaults() ), true );
		}
		do_action( 'tarkva_ait_switcher_saved' );
		AdminModule::back( 'tarkva-ait-switcher', __( 'Changes saved.', 'tarkva-ai-translations' ) );
	}

}
