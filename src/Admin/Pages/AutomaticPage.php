<?php

namespace TarkvaAit\Admin\Pages;

use TarkvaAit\Admin\Features;
use TarkvaAit\Admin\TrialOffer;
use TarkvaAit\Admin\Ui;

defined( 'ABSPATH' ) || exit;

final class AutomaticPage {

	public static function content(): void {
		echo '<div class="tarkva-ait-card tarkva-ait-teaser"><h2>' . esc_html__( 'Automatic translation', 'tarkva-ai-translations' );
		Ui::pro_tag();
		echo '</h2><p>' . esc_html__( 'PRO is a separate add-on from tarkva.com.', 'tarkva-ai-translations' ) . '</p><ul>';
		foreach ( Features::all() as $point ) {
			echo '<li>' . esc_html( $point ) . '</li>';
		}
		echo '</ul>';
		if ( TrialOffer::eligible() ) {
			TrialOffer::steps();
			echo '<div class="tarkva-ait-actions"><a class="button button-primary" href="' . esc_url( TrialOffer::url() ) . '" target="_blank" rel="noopener">' . esc_html__( 'Try PRO free', 'tarkva-ai-translations' ) . '</a>';
			echo '<a class="button" href="' . esc_url( Ui::PRO_URL ) . '" target="_blank" rel="noopener">' . esc_html__( 'Get a license', 'tarkva-ai-translations' ) . '</a></div>';
		} else {
			echo '<div class="tarkva-ait-actions"><a class="button button-primary" href="' . esc_url( Ui::PRO_URL ) . '" target="_blank" rel="noopener">' . esc_html__( 'Get a license', 'tarkva-ai-translations' ) . '</a></div>';
		}
		echo '</div>';
	}
}
