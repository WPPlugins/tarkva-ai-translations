<?php

namespace TarkvaAit\Cli;

use WP_CLI;
use TarkvaAit\Gettext\Overrides;
use TarkvaAit\Plugin;

defined( 'ABSPATH' ) || exit;

final class InterfaceTextCommand {

	public function __construct( private readonly Plugin $plugin ) {}

	public function set( array $args, array $assoc ): void {
		[ $locale, $shown, $new ] = $args;
		$lang      = $this->plugin->registry()->by_locale( $locale ) ?? WP_CLI::error( "Not configured: $locale" );
		$overrides = new Overrides( $this->plugin );
		$found     = $overrides->find( $shown, $lang );
		foreach ( $found as $f ) {
			WP_CLI::log( sprintf( '%s: %s%s', $f['domain'], '' !== $f['context'] ? $f['context'] . ' | ' : '', $f['msgid'] ) );
		}
		$n = $overrides->set( $lang, $shown, $new, $assoc['domain'] ?? null );
		WP_CLI::success( $found ? "Replaced in $n place(s)." : 'Not found in the installed language files; replaced wherever exactly this original text is used.' );
	}

	public function list_( array $args, array $assoc ): void {
		$rows = array();
		foreach ( ( new Overrides( $this->plugin ) )->all() as $o ) {
			$rows[] = array(
				'source'   => $o->source_id,
				'language' => $this->plugin->registry()->by_id( (int) $o->lang_id )?->locale,
				'domain'   => '' === (string) $o->domain ? '(any)' : $o->domain,
				'original' => $o->msgid,
				'shown'    => $o->text,
			);
		}
		WP_CLI\Utils\format_items( $assoc['format'] ?? 'table', $rows, array( 'source', 'language', 'domain', 'original', 'shown' ) );
	}

	public function remove( array $args ): void {
		$lang = $this->plugin->registry()->by_locale( $args[1] ) ?? WP_CLI::error( "Not configured: {$args[1]}" );
		( new Overrides( $this->plugin ) )->remove( (int) $args[0], $lang->id );
		WP_CLI::success( 'Removed.' );
	}
}
