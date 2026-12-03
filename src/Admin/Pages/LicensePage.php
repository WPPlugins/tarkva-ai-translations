<?php

namespace TarkvaAit\Admin\Pages;

use TarkvaAit\Admin\AdminModule;
use TarkvaAit\Admin\Features;
use TarkvaAit\Admin\TrialOffer;
use TarkvaAit\Admin\Ui;
use TarkvaAit\Plugin;

defined( 'ABSPATH' ) || exit;

final class LicensePage {

	public const SLUG = 'tarkva-ait-license';

	public function __construct( Plugin $plugin ) {
		unset( $plugin );
	}

	public function title(): string {
		return __( 'License', 'tarkva-ai-translations' );
	}

	public function register_actions(): void {}

	public function render(): void {
		Ui::page_open( $this->title() );
		AdminModule::notice();
		if ( TrialOffer::eligible() ) {
			TrialOffer::section();
			echo '</div>';
			return;
		}
		echo '<div class="tarkva-ait-card tarkva-ait-teaser"><h2>' . esc_html__( 'Get a license', 'tarkva-ai-translations' ) . '</h2>';
		echo '<ul>';
		foreach ( Features::short() as $point ) {
			echo '<li>' . esc_html( $point ) . '</li>';
		}
		echo '</ul>';
		echo '<p><a class="button button-primary" href="' . esc_url( Ui::PRO_URL ) . '" target="_blank" rel="noopener">' . esc_html__( 'Buy now', 'tarkva-ai-translations' ) . '</a></p>';
		echo '</div>';
		echo '</div>';
	}
}
