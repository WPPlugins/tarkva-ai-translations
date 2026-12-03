<?php

namespace TarkvaAit\Data;

use TarkvaAit\Core\Module;
use TarkvaAit\Plugin;
use TarkvaAit\Queue\QueueStore;
use TarkvaAit\Store\Text;
use TarkvaAit\Store\TextStore;

defined( 'ABSPATH' ) || exit;

final class OptionsLayer implements Module {

	private Plugin $plugin;

	/** @var array<string, array|bool> */
	private array $options = array();

	private bool $busy = false;

	private const CORE = array(
		'blogname'        => true,
		'blogdescription' => true,
	);

	private const CORE_SYNCED = 'tarkva_ait_core_options_synced';

	public function register( Plugin $plugin ): void {
		$this->plugin = $plugin;
		if ( ! $plugin->registry()->is_configured() ) {
			return;
		}
		add_action( 'plugins_loaded', array( $this, 'early' ), 1 );
		add_action( 'init', array( $this, 'init' ), 1 );
	}

	public function early(): void {
		$this->options = (array) apply_filters( 'tarkva_ait_registered_options', self::CORE + self::widgets() + (array) get_option( 'tarkva_ait_options_config', array() ) );
		foreach ( array_keys( $this->options ) as $name ) {
			add_filter( "option_{$name}", array( $this, 'read' ), 20, 2 );
		}
	}

	public function init(): void {
		$this->options = (array) apply_filters( 'tarkva_ait_registered_options', self::CORE + self::widgets() + (array) get_option( 'tarkva_ait_options_config', array() ) );
		foreach ( array_keys( $this->options ) as $name ) {
			add_filter( "option_{$name}", array( $this, 'read' ), 20, 2 );
			add_action( "update_option_{$name}", array( $this, 'on_update' ), 20, 3 );
			add_action( "add_option_{$name}", array( $this, 'on_add' ), 20, 2 );
		}
		add_action( 'tarkva_ait_sync_finished', array( $this, 'sync_all' ) );
		add_action( 'tarkva_ait_import_finished', array( $this, 'sync_all' ) );
		$signature = md5( (string) wp_json_encode( $this->options ) );
		if ( is_admin() && get_option( self::CORE_SYNCED ) !== $signature ) {
			add_action(
				'admin_init',
				function () use ( $signature ): void {
					$this->sync_all();
					update_option( self::CORE_SYNCED, $signature, true );
				}
			);
		}
	}

	/** @return array<string, array<string, array<string, bool>>> */
	private static function widgets(): array {
		$out = array();
		foreach ( array_keys( wp_load_alloptions() ) as $name ) {
			if ( str_starts_with( (string) $name, 'widget_' ) ) {
				$out[ (string) $name ] = array( '*' => array_fill_keys( array( 'title', 'text', 'content', 'caption' ), true ) );
			}
		}
		return $out;
	}

	/** @param mixed ...$rest */
	public function on_update( mixed $old, mixed $value, mixed $name = '', mixed ...$rest ): void {
		$this->sync( (string) $name, $value );
	}

	public function on_add( mixed $name, mixed $value = null ): void {
		$this->sync( (string) $name, $value );
	}

	public function sync_all(): void {
		foreach ( array_keys( $this->options ) as $name ) {
			$this->busy = true;
			$value      = get_option( $name );
			$this->busy = false;
			$this->sync( $name, $value );
		}
	}

	private function sync( string $name, mixed $value ): void {
		$source = $this->plugin->registry()->source();
		if ( ! $source || ! isset( $this->options[ $name ] ) ) {
			return;
		}
		$store  = $this->plugin->get( 'text_store' );
		$fields = $this->plugin->get( 'fields' );
		$held = str_starts_with( $name, 'widget_' ) || in_array( $name, (array) apply_filters( 'tarkva_ait_options_held', array() ), true );
		foreach ( $this->leaves( $value, $this->options[ $name ], $name ) as $path => $text ) {
			$format = Text::format_of( $text );
			$fid    = $fields->id( TextStore::OBJ_OPTION, 'option:' . $path, $format, 'options' );
			if ( ! Text::is_translatable( Text::normalize( $text, $format ) ) ) {
				$store->unlink( TextStore::OBJ_OPTION, 0, $fid );
				continue;
			}
			$sid = $store->source_id( $text, $format, $source->id );
			$store->link( TextStore::OBJ_OPTION, 0, $fid, $sid );
			if ( $held ) {
				continue;
			}
			foreach ( $this->plugin->registry()->targets() as $lang ) {
				if ( ! $store->translation( $sid, $lang->id ) ) {
					$this->plugin->get( 'queue' )->enqueue( $sid, $lang->id, QueueStore::KIND_TEXT, QueueStore::PRIO_SHORT, array( 'type' => 'option', 'field' => $path ) );
				}
			}
		}
	}

	/** @param mixed ...$rest */
	public function read( mixed $value, mixed $name = '', mixed ...$rest ): mixed {
		$lang = $this->plugin->context()->current();
		if ( $this->busy || ! $lang || $lang->is_source() || ! isset( $this->options[ (string) $name ] ) ) {
			return $value;
		}
		$pre = $this->plugin->get( 'preloader' );
		$tr  = function ( string $path, string $text ) use ( $pre, $lang ): string {
			$translated = $pre->get( TextStore::OBJ_OPTION, 0, 'option:' . $path, $lang->id );
			return null === $translated ? $text : \TarkvaAit\Store\Kses::html( $translated, $text );
		};
		return $this->map( $value, $this->options[ (string) $name ], (string) $name, $tr );
	}

	/** @return array<string, string> */
	private function leaves( mixed $value, array|bool $tree, string $path ): array {
		if ( is_object( $value ) ) {
			$value = (array) $value;
		}
		if ( true === $tree ) {
			if ( is_string( $value ) ) {
				return array( $path => $value );
			}
			$tree = array( '*' => true );
		}
		if ( ! is_array( $value ) || ! is_array( $tree ) ) {
			return array();
		}
		$out = array();
		foreach ( $value as $k => $v ) {
			$sub = $tree[ (string) $k ] ?? $tree['*'] ?? null;
			if ( null === $sub ) {
				continue;
			}
			if ( ! isset( $tree[ (string) $k ] ) && is_string( $v ) && preg_match( '/^[a-z0-9_.#\-]*$/', $v ) ) {
				continue;
			}
			$out += $this->leaves( $v, $sub, $path . '/' . $k );
		}
		return $out;
	}

	private function map( mixed $value, array|bool $tree, string $path, callable $tr ): mixed {
		if ( true === $tree && is_string( $value ) ) {
			return $tr( $path, $value );
		}
		if ( true === $tree ) {
			$tree = array( '*' => true );
		}
		$is_obj = is_object( $value );
		$arr    = $is_obj ? (array) $value : $value;
		if ( ! is_array( $arr ) || ! is_array( $tree ) ) {
			return $value;
		}
		foreach ( $arr as $k => $v ) {
			$sub = $tree[ (string) $k ] ?? $tree['*'] ?? null;
			if ( null !== $sub ) {
				$arr[ $k ] = $this->map( $v, $sub, $path . '/' . $k, $tr );
			}
		}
		return $is_obj ? (object) $arr : $arr;
	}
}
