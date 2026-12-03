<?php

namespace TarkvaAit\Queue;

use TarkvaAit\Core\Module;
use TarkvaAit\Plugin;

defined( 'ABSPATH' ) || exit;

final class QueueModule implements Module {

	public function register( Plugin $plugin ): void {
		if ( ! $plugin->registry()->is_configured() ) {
			return;
		}
		$plugin->get( 'slug_generator' )->register();
		add_action(
			'tarkva_ait_translation_saved',
			static function ( mixed $source_id = 0, mixed $lang_id = 0, mixed $status = 0, mixed $context_id = 0, mixed $form = 0 ) use ( $plugin ): void {
				if ( \TarkvaAit\Store\Status::REVIEW !== (int) $status && 0 === (int) $form && in_array( (int) $context_id, array( 0, \TarkvaAit\Gettext\Overrides::CONTEXT ), true ) ) {
					$plugin->get( 'queue' )->close_text( (int) $source_id, (int) $lang_id );
				}
			},
			20,
			5
		);
	}
}
