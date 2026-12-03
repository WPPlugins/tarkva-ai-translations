<?php

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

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

\TarkvaAit\Core\Lifecycle::uninstall();
