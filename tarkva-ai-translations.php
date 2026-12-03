<?php
/**
 * Plugin Name:       Tarkva - AI Translations
 * Plugin URI:        https://tarkva.com/ai-translations-for-wordpress/
 * Description:       Translate your whole site into any language with AI or manually, with translated URLs and one-click import of your previous translations.
 * Version:           1.0.9
 * Requires at least: 6.9
 * Requires PHP:      8.1
 * Author:            Tarkva
 * Author URI:        https://tarkva.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       tarkva-ai-translations
 * WC requires at least: 8.0
 *
 * @package TarkvaAit
 */

defined( 'ABSPATH' ) || exit;

define( 'TARKVA_AIT_VERSION', '1.0.9' );
define( 'TARKVA_AIT_API', 3 );
define( 'TARKVA_AIT_FILE', __FILE__ );
define( 'TARKVA_AIT_DIR', plugin_dir_path( __FILE__ ) );

spl_autoload_register(
	static function ( string $class ): void {
		if ( ! str_starts_with( $class, 'TarkvaAit\\' ) ) {
			return;
		}
		$file = TARKVA_AIT_DIR . 'src/' . str_replace( '\\', '/', substr( $class, 10 ) ) . '.php';
		if ( is_readable( $file ) ) {
			require $file;
		}
	}
);

register_activation_hook( __FILE__, array( \TarkvaAit\Core\Lifecycle::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( \TarkvaAit\Core\Lifecycle::class, 'deactivate' ) );

require TARKVA_AIT_DIR . 'functions.php';
require TARKVA_AIT_DIR . 'template-tags.php';

add_action(
	'before_woocommerce_init',
	static function (): void {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', TARKVA_AIT_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', TARKVA_AIT_FILE, true );
		}
	}
);

\TarkvaAit\Core\AddonGuard::register();
\TarkvaAit\Plugin::instance()->boot();
