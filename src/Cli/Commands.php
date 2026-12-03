<?php

namespace TarkvaAit\Cli;

use TarkvaAit\Plugin;

defined( 'ABSPATH' ) || exit;

final class Commands {

	public static function register( Plugin $plugin ): void {
		$language = new LanguageCommand( $plugin );
		\WP_CLI::add_command( 'tarkva-ait language', $language );
		\WP_CLI::add_command( 'tarkva-ait language list', array( $language, 'list_' ) );
		\WP_CLI::add_command( 'tarkva-ait status', array( new StatusCommand( $plugin ), '__invoke' ) );
		\WP_CLI::add_command( 'tarkva-ait slug', new SlugCommand( $plugin ) );
		$translate = new TranslateCommand( $plugin );
		\WP_CLI::add_command( 'tarkva-ait sync', array( $translate, 'sync' ) );
		\WP_CLI::add_command( 'tarkva-ait prune', array( $translate, 'prune' ) );
		\WP_CLI::add_command( 'tarkva-ait translate', $translate );
		\WP_CLI::add_command( 'tarkva-ait queue', new QueueCommand() );
		\WP_CLI::add_command( 'tarkva-ait glossary', new GlossaryCommand( $plugin ) );
		\WP_CLI::add_command( 'tarkva-ait elementor', new ElementorCommand( $plugin ) );
		$interface = new InterfaceTextCommand( $plugin );
		\WP_CLI::add_command( 'tarkva-ait interface-text', $interface );
		\WP_CLI::add_command( 'tarkva-ait interface-text list', array( $interface, 'list_' ) );
		ImportCommand::register( $plugin );
		ExportCommand::register( $plugin );
		ParityCommand::register( $plugin );

		do_action( 'tarkva_ait_cli_register', $plugin );
	}
}
