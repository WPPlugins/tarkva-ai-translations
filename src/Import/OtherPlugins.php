<?php

namespace TarkvaAit\Import;

defined( 'ABSPATH' ) || exit;

final class OtherPlugins {

	/** @return array<int, array{name:string, note:string}> */
	public static function found(): array {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$folders   = array_map( static fn( string $file ): string => (string) strtok( $file, '/' ), array_keys( get_plugins() ) );
		$installed = static fn( string $dir ): bool => in_array( $dir, $folders, true );
		$cloud     = __( 'Its translations are stored on its own servers, not on this site. If your plan lets you export them as a file (CSV or XLIFF), import that file under Translation files. Otherwise this plugin translates the site again.', 'tarkva-ai-translations' );
		$out       = array();
		foreach ( array( 'weglot' => 'Weglot', 'conveythis-translate' => 'ConveyThis', 'linguise' => 'Linguise' ) as $dir => $name ) {
			if ( $installed( $dir ) ) {
				$out[] = array( 'name' => $name, 'note' => $cloud );
			}
		}
		if ( get_option( 'qtranslate_enabled_languages' ) ) {
			$out[] = array( 'name' => 'qTranslate', 'note' => __( 'It keeps all languages inside each post ([:en]…[:]). This format cannot be imported yet.', 'tarkva-ai-translations' ) );
		}
		if ( $installed( 'multilingualpress' ) && is_multisite() ) {
			$out[] = array( 'name' => 'MultilingualPress', 'note' => __( 'It keeps each language as a separate site of the network. Those sites cannot be imported yet; export their content with Tools → Export if you need it.', 'tarkva-ai-translations' ) );
		}
		return $out;
	}
}
