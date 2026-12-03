<?php

namespace TarkvaAit\Admin\Pages;

use TarkvaAit\Admin\Ui;
use TarkvaAit\Plugin;
use TarkvaAit\Store\Schema;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- plugin-owned tables (Schema::table()); values always go through $wpdb->prepare().

final class QueuePage {
	private const USAGE_DAYS = 100;

	private const USAGE_PER_PAGE = 25;

	public function __construct( Plugin $plugin ) {
		unset( $plugin );
	}

	public function register_actions(): void {}

	public function content(): void {
		global $wpdb;
		do_action( 'tarkva_ait_queue_page' );
		$jobs = $wpdb->get_results( $wpdb->prepare( 'SELECT j.created_at, j.engine, j.model, l.name, j.items, j.chars_in, j.tokens_in, j.tokens_out, j.error FROM %i j LEFT JOIN %i l ON l.id = j.lang_id ORDER BY j.id DESC LIMIT 15', Schema::table( 'jobs' ), Schema::table( 'languages' ) ) );
		if ( $jobs ) {
			Ui::card_open( __( 'Recent requests', 'tarkva-ai-translations' ) );
			echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Time', 'tarkva-ai-translations' ) . '</th><th>' . esc_html__( 'Engine', 'tarkva-ai-translations' ) . '</th><th>' . esc_html__( 'Language', 'tarkva-ai-translations' ) . '</th><th>' . esc_html__( 'Texts', 'tarkva-ai-translations' ) . '</th><th>' . esc_html__( 'Characters', 'tarkva-ai-translations' ) . '</th><th>' . esc_html__( 'Tokens in / out', 'tarkva-ai-translations' ) . '</th><th>' . esc_html__( 'Error', 'tarkva-ai-translations' ) . '</th></tr></thead><tbody>';
			foreach ( $jobs as $j ) {
				printf( '<tr><td>%s</td><td>%s</td><td>%s</td><td>%d</td><td>%s</td><td>%s / %s</td><td class="description">%s</td></tr>', esc_html( Ui::utc_date( (string) $j->created_at ) ), esc_html( $j->engine . ( $j->model && $j->model !== $j->engine ? " · $j->model" : '' ) ), esc_html( (string) $j->name ), (int) $j->items, esc_html( number_format_i18n( (int) $j->chars_in ) ), esc_html( number_format_i18n( (int) $j->tokens_in ) ), esc_html( number_format_i18n( (int) $j->tokens_out ) ), esc_html( (string) $j->error ) );
			}
			echo '</tbody></table>';
			Ui::card_close();
		}

		$since = gmdate( 'Y-m-d', time() - ( self::USAGE_DAYS - 1 ) * DAY_IN_SECONDS );
		$days  = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(DISTINCT day) FROM %i WHERE day >= %s', Schema::table( 'usage_daily' ), $since ) );
		$pages = max( 1, (int) ceil( $days / self::USAGE_PER_PAGE ) );
		$page  = min( $pages, max( 1, absint( $_GET['usage_page'] ?? 1 ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- page number of a read-only list
		$usage = $wpdb->get_results( $wpdb->prepare( 'SELECT day, SUM(words) words, SUM(tokens_in) tin, SUM(tokens_out) tout FROM %i WHERE day >= %s GROUP BY day ORDER BY day DESC LIMIT %d OFFSET %d', Schema::table( 'usage_daily' ), $since, self::USAGE_PER_PAGE, ( $page - 1 ) * self::USAGE_PER_PAGE ) );
		if ( $usage ) {
			Ui::card_open( __( 'Per day', 'tarkva-ai-translations' ) );
			echo '<table class="widefat striped" style="max-width:640px"><thead><tr><th>' . esc_html__( 'Day (UTC)', 'tarkva-ai-translations' ) . '</th><th>' . esc_html__( 'Words', 'tarkva-ai-translations' ) . '</th><th>' . esc_html__( 'AI tokens in / out', 'tarkva-ai-translations' ) . '</th></tr></thead><tbody>';
			foreach ( $usage as $u ) {
				printf( '<tr><td>%s</td><td>%s</td><td>%s / %s</td></tr>', esc_html( Ui::day( (string) $u->day ) ), esc_html( number_format_i18n( (int) $u->words ) ), esc_html( number_format_i18n( (int) $u->tin ) ), esc_html( number_format_i18n( (int) $u->tout ) ) );
			}
			echo '</tbody></table>';
			if ( $pages > 1 ) {
				echo '<div class="tablenav" style="max-width:640px"><div class="tablenav-pages">' . wp_kses_post(
					(string) paginate_links(
						array(
							'base'    => add_query_arg( 'usage_page', '%#%' ),
							'format'  => '',
							'current' => $page,
							'total'   => $pages,
						)
					)
				) . '</div></div>';
			}
			Ui::card_close();
		}
	}
}
