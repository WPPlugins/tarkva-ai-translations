<?php

namespace TarkvaAit\Compat\AiEngine;

use TarkvaAit\Core\Module;
use TarkvaAit\Plugin;

defined( 'ABSPATH' ) || exit;

final class AiEngineModule implements Module {

	private const TEXTS = array( 'startSentence', 'textSend', 'textClear', 'textInputPlaceholder', 'textEmptyHint', 'textCompliance', 'headerSubtitle', 'popupTitle', 'iconText', 'iconAlt', 'userName', 'guestName' );

	public function register( Plugin $plugin ): void {
		if ( $plugin->registry()->is_configured() ) {
			add_action( 'plugins_loaded', array( $this, 'init' ), 20 );
		}
	}

	public function init(): void {
		if ( defined( 'MWAI_VERSION' ) ) {
			add_filter( 'tarkva_ait_registered_options', array( $this, 'options' ) );
		}
	}

	/** @param mixed $options */
	public function options( mixed $options ): mixed {
		if ( is_array( $options ) ) {
			$options['mwai_chatbots'] = array( '*' => array_fill_keys( self::TEXTS, true ) );
		}
		return $options;
	}
}
