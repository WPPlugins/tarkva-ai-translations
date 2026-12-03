<?php

namespace TarkvaAit\Cli;

use WP_CLI;
use TarkvaAit\Language\Language;
use TarkvaAit\Plugin;

defined( 'ABSPATH' ) || exit;

final class LanguageCommand {

	public function __construct( private readonly Plugin $plugin ) {}

	public function list_( array $args, array $assoc ): void {
		$rows = array();
		foreach ( $this->plugin->registry()->all() as $l ) {
			$rows[] = array(
				'id'       => $l->id,
				'locale'   => $l->locale,
				'role'     => $l->is_source() ? 'source' : 'target',
				'status'   => array( 1 => 'active', 2 => 'hidden', 3 => 'disabled' )[ $l->status ] ?? $l->status,
				'url_slug' => $l->url_slug ?? '(root)',
				'hreflang' => implode( ',', $l->hreflang_codes() ),
				'name'     => $l->name,
				'dir'      => $l->rtl ? 'rtl' : 'ltr',
			);
		}
		WP_CLI\Utils\format_items( $assoc['format'] ?? 'table', $rows, array( 'id', 'locale', 'role', 'status', 'url_slug', 'hreflang', 'name', 'dir' ) );
	}

	public function add( array $args, array $assoc ): void {
		$role = isset( $assoc['source'] ) ? Language::ROLE_SOURCE : Language::ROLE_TARGET;
		$opts = array();
		if ( isset( $assoc['slug'] ) ) {
			$opts['url_slug'] = $assoc['slug'];
		}
		if ( isset( $assoc['hreflang'] ) ) {
			$opts['hreflang'] = $assoc['hreflang'];
		}
		if ( isset( $assoc['alias'] ) ) {
			$opts['hreflang_aliases'] = array_filter( array_map( 'trim', explode( ',', $assoc['alias'] ) ) );
		}
		if ( isset( $assoc['active'] ) ) {
			$opts['status'] = Language::STATUS_ACTIVE;
		}
		try {
			$lang = $this->plugin->registry()->add( $args[0], $role, $opts );
			WP_CLI::success( sprintf( 'Added %s (%s) as %s%s.', $lang->locale, $lang->name, $lang->is_source() ? 'source' : 'target', $lang->url_slug ? " at /{$lang->url_slug}/" : '' ) );
		} catch ( \InvalidArgumentException $e ) {
			WP_CLI::error( $e->getMessage() );
		}
	}

	public function update( array $args, array $assoc ): void {
		$reg  = $this->plugin->registry();
		$lang = $reg->by_locale( $args[0] ) ?? WP_CLI::error( "Not configured: {$args[0]}" );
		$changes = array();
		if ( isset( $assoc['slug'] ) ) {
			$changes['url_slug'] = $assoc['slug'];
		}
		if ( isset( $assoc['hreflang'] ) ) {
			$changes['hreflang'] = $assoc['hreflang'];
		}
		if ( isset( $assoc['alias'] ) ) {
			$changes['hreflang_aliases'] = array_filter( array_map( 'trim', explode( ',', $assoc['alias'] ) ) );
		}
		if ( isset( $assoc['status'] ) ) {
			$changes['status'] = array( 'active' => 1, 'hidden' => 2, 'disabled' => 3 )[ $assoc['status'] ] ?? WP_CLI::error( 'Status must be active, hidden or disabled.' );
		}
		if ( isset( $assoc['url-translation'] ) ) {
			$changes['settings']['slug_policy'] = in_array( $assoc['url-translation'], array( 'generate', 'keep' ), true ) ? $assoc['url-translation'] : WP_CLI::error( 'Use generate or keep.' );
		}
		if ( isset( $assoc['flag'] ) ) {
			$changes['settings'][ \TarkvaAit\Frontend\Flags::SETTING ] = (string) preg_replace( '/[^a-z0-9-]/', '', strtolower( (string) $assoc['flag'] ) );
		}
		if ( isset( $assoc['instructions'] ) ) {
			$changes['settings'][ \TarkvaAit\Pipeline\Brief::LANGUAGE_SETTING ] = mb_substr( (string) $assoc['instructions'], 0, 2000 );
		}
		try {
			$reg->update( $lang->id, $changes );
		} catch ( \InvalidArgumentException $e ) {
			WP_CLI::error( $e->getMessage() );
		}
		WP_CLI::success( "Updated {$lang->locale}." );
	}

	public function migrate_source( array $args, array $assoc ): void {
		$reg = $this->plugin->registry();
		$new = $reg->by_locale( $args[0] ) ?? WP_CLI::error( "Not configured: {$args[0]}" );
		$old = $reg->source() ?? WP_CLI::error( 'No source language.' );
		$slug = (string) ( $assoc['old-slug'] ?? \TarkvaAit\Language\Catalog::suggest_url_slug( $old->locale ) );
		$dry   = isset( $assoc['dry-run'] );
		$stats = array();
		if ( ! $dry ) {
			WP_CLI::confirm( "Rewrite site content from {$old->locale} to {$new->locale} and serve {$old->locale} at /{$slug}/? Back up the database first.", $assoc );
		}
		try {
			$stats = ( new \TarkvaAit\Tools\SourceMigration( $this->plugin ) )->run( $new, $slug, $dry );
		} catch ( \InvalidArgumentException $e ) {
			WP_CLI::error( $e->getMessage() );
		}
		foreach ( $stats as $k => $v ) {
			WP_CLI::log( sprintf( '%-30s %s', $k, (string) $v ) );
		}
		WP_CLI::success( $dry ? 'Dry run: nothing changed.' : "Source language is now {$new->locale}. Run wp tarkva-ait sync to queue what still needs translating." );
	}

	public function remove( array $args ): void {
		$reg  = $this->plugin->registry();
		$lang = $reg->by_locale( $args[0] ) ?? WP_CLI::error( "Not configured: {$args[0]}" );
		try {
			$reg->remove( $lang->id );
		} catch ( \InvalidArgumentException $e ) {
			WP_CLI::error( $e->getMessage() );
		}
		WP_CLI::success( "Removed {$lang->locale}." );
	}
}
