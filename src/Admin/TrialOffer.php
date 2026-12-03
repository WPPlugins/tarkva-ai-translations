<?php

namespace TarkvaAit\Admin;

defined( 'ABSPATH' ) || exit;

final class TrialOffer {

	public const DAYS = 14;

	public const WORDS = 20000;

	public const USED = 'tarkva_ait_trial_used';

	public const LEGACY = 'tarkva_ait_pro_seen';

	private const DISMISSED = 'tarkva_ait_trial_offer_dismissed';

	public static function url(): string {
		return Ui::PRO_URL . '#try';
	}

	public static function eligible(): bool {
		return ! defined( 'TARKVA_AIT_PRO_VERSION' ) && ! self::used();
	}

	public static function used(): bool {
		return (bool) get_option( self::USED ) || (bool) get_option( self::LEGACY );
	}

	public static function terms(): string {
		/* translators: 1: number of days, 2: number of words */
		return sprintf( __( 'Free for %1$d days: every PRO feature and %2$s words of translation. No card needed.', 'tarkva-ai-translations' ), self::DAYS, number_format_i18n( self::WORDS ) );
	}

	public function register(): void {
		add_action( 'admin_notices', array( $this, 'notice' ) );
		add_action( 'admin_post_tarkva_ait_trial_dismiss', array( $this, 'dismiss' ) );
	}

	public static function section(): void {
		echo '<div class="tarkva-ait-card tarkva-ait-teaser tarkva-ait-trial"><h2>' . esc_html__( 'Try PRO free', 'tarkva-ai-translations' );
		Ui::pro_tag();
		echo '</h2><p><strong>' . esc_html( self::terms() ) . '</strong></p><ul>';
		foreach ( Features::short() as $point ) {
			echo '<li>' . esc_html( $point ) . '</li>';
		}
		echo '</ul>';
		self::steps( false );
		echo '<div class="tarkva-ait-actions"><a class="button button-primary" href="' . esc_url( self::url() ) . '" target="_blank" rel="noopener">' . esc_html__( 'Try PRO free', 'tarkva-ai-translations' ) . '</a>';
		echo '<a class="button" href="' . esc_url( Ui::PRO_URL ) . '" target="_blank" rel="noopener">' . esc_html__( 'Buy now', 'tarkva-ai-translations' ) . '</a></div>';
		echo '<p class="description">' . esc_html__( 'Everything translated during the trial stays on your site.', 'tarkva-ai-translations' ) . '</p></div>';
	}

	public static function steps( bool $terms = true ): void {
		if ( $terms ) {
			echo '<p><strong>' . esc_html( self::terms() ) . '</strong></p>';
		}
		echo '<h3>' . esc_html__( 'How to start', 'tarkva-ai-translations' ) . '</h3><ol>';
		echo '<li>' . esc_html__( 'Download PRO from tarkva.com with the button below. Keep the zip file as it is.', 'tarkva-ai-translations' ) . '</li>';
		/* translators: %s: link to the Upload Plugin screen */
		echo '<li>' . wp_kses( sprintf( __( 'Go to <a href="%s">Plugins → Add New Plugin → Upload Plugin</a>, choose the zip file, click Install Now, then Activate Plugin.', 'tarkva-ai-translations' ), esc_url( admin_url( 'plugin-install.php?tab=upload' ) ) ), array( 'a' => array( 'href' => true ) ) ) . '</li>';
		echo '<li>' . esc_html__( 'On the License page that opens, click Start free trial.', 'tarkva-ai-translations' ) . '</li>';
		echo '</ol>';
	}

	public function notice(): void {
		if ( ! self::eligible() || get_option( self::DISMISSED ) || ! current_user_can( AdminModule::CAP ) ) {
			return;
		}
		printf(
			'<div class="notice notice-info"><p><strong>%1$s</strong> %2$s</p><p><a class="button button-primary" href="%3$s" target="_blank" rel="noopener">%4$s</a> <a class="button-link" href="%5$s">%6$s</a></p></div>',
			esc_html__( 'Translate your whole site automatically.', 'tarkva-ai-translations' ),
			esc_html( self::terms() ),
			esc_url( self::url() ),
			esc_html__( 'Try PRO free', 'tarkva-ai-translations' ),
			esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=tarkva_ait_trial_dismiss' ), 'tarkva_ait_trial_dismiss' ) ),
			esc_html__( 'Dismiss', 'tarkva-ai-translations' )
		);
	}

	public function dismiss(): void {
		if ( ! current_user_can( AdminModule::CAP ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'tarkva-ai-translations' ) );
		}
		check_admin_referer( 'tarkva_ait_trial_dismiss' );
		update_option( self::DISMISSED, time(), false );
		wp_safe_redirect( wp_get_referer() ?: admin_url() );
		exit;
	}
}
