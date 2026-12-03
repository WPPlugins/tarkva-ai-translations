<?php

namespace TarkvaAit\Admin\Pages;

use TarkvaAit\Admin\AdminModule;
use TarkvaAit\Admin\Ui;
use TarkvaAit\Pipeline\Brief;
use TarkvaAit\Pipeline\Budget;
use TarkvaAit\Pipeline\Engine\EngineAdapter;
use TarkvaAit\Pipeline\Engine\EngineRegistry;
use TarkvaAit\Pipeline\Engine\EngineSettings;
use TarkvaAit\Pipeline\Engine\ModelCatalog;
use TarkvaAit\Pipeline\Engine\WordPressAiEngine;
use TarkvaAit\Plugin;

defined( 'ABSPATH' ) || exit;

final class EnginesPage {

	public const SLUG = 'tarkva-ait-engines';

	public const OPTION_ABOUT = 'tarkva_ait_site_about';

	private GlossaryPage $glossary;

	private QueuePage $queue;

	public function __construct( private readonly Plugin $plugin ) {
		$this->glossary = new GlossaryPage( $plugin );
		$this->queue    = new QueuePage( $plugin );
	}

	public function title(): string {
		return __( 'Machine translation', 'tarkva-ai-translations' );
	}

	public function register_actions(): void {
		add_action( 'admin_post_tarkva_ait_save_engines', array( $this, 'save' ) );
		$this->glossary->register_actions();
		$this->queue->register_actions();
	}

	public function render(): void {
		Ui::page_open( __( 'Machine translation', 'tarkva-ai-translations' ) );
		AdminModule::notice();
		$tab = AdminModule::tabs(
			self::SLUG,
			array(
				'automation'   => __( 'Automation', 'tarkva-ai-translations' ),
				'engines'      => __( 'Engines', 'tarkva-ai-translations' ),
				'usage'        => __( 'Usage and limits', 'tarkva-ai-translations' ),
				'glossary'     => __( 'Glossary', 'tarkva-ai-translations' ),
				'instructions' => __( 'AI instructions', 'tarkva-ai-translations' ),
			)
		);
		match ( $tab ) {
			'engines'      => $this->engines(),
			'instructions' => $this->instructions(),
			'glossary'     => $this->glossary->content(),
			'usage'        => $this->usage(),
			default        => $this->automation(),
		};
		echo '</div>';
	}

	private function automation(): void {
		if ( has_action( 'tarkva_ait_automation_tab' ) ) {
			do_action( 'tarkva_ait_automation_tab' );
			return;
		}
		AutomaticPage::content();
	}

	private function form_open( string $section ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'tarkva_ait_save_engines' );
		echo '<input type="hidden" name="action" value="tarkva_ait_save_engines"><input type="hidden" name="section" value="' . esc_attr( $section ) . '">';
	}

	private function engines(): void {
		/** @var EngineRegistry $engines */
		$engines = $this->plugin->get( 'engines' );
		$this->get_started( $engines );
		$this->form_open( 'engines' );
		Ui::card_open( __( 'Translation engines', 'tarkva-ai-translations' ) );
		echo '<p>' . esc_html__( 'Used by Translate now and automatic translation, from top to bottom: when one fails or is not set up, the next one takes over.', 'tarkva-ai-translations' ) . '</p>';
		echo '<div class="tarkva-ait-engines">';
		foreach ( $engines->ordered() as $id ) {
			$engine = $engines->get( $id );
			if ( ! $engine || ( 'pseudo' === $id && ! $engine->is_configured() ) ) {
				continue;
			}
			$this->engine_item( $id, $engine, $engines->enabled( $id ) );
		}
		echo '</div>';
		if ( ! function_exists( 'wp_ai_client_prompt' ) ) {
			echo '<p class="description">' . esc_html__( 'AI providers (OpenAI, Anthropic, Google) need WordPress 7.0 or later.', 'tarkva-ai-translations' ) . '</p>';
		}
		echo '<div class="tarkva-ait-actions">';
		submit_button( __( 'Save changes', 'tarkva-ai-translations' ), 'primary', 'submit', false );
		echo '</div>';
		Ui::card_close();
		echo '</form>';
	}

	private function get_started( EngineRegistry $engines ): void {
		if ( ! function_exists( 'wp_get_connectors' ) ) {
			return;
		}
		foreach ( $engines->ordered() as $id ) {
			$engine = $engines->get( $id );
			if ( $engine && 'pseudo' !== $id && $engine->is_configured() ) {
				return;
			}
		}
		$links = array();
		foreach ( WordPressAiEngine::connectors() as $connector ) {
			if ( '' !== $connector['credentials_url'] ) {
				$links[] = '<a href="' . esc_url( $connector['credentials_url'] ) . '" target="_blank" rel="noopener">' . esc_html( $connector['name'] ) . '</a>';
			}
		}
		Ui::card_open( __( 'Connect an AI in three steps', 'tarkva-ai-translations' ) );
		echo '<ol>';
		if ( $links ) {
			echo '<li>' . esc_html__( 'Create an API key with your AI provider:', 'tarkva-ai-translations' ) . ' ' . wp_kses( implode( ', ', $links ), array( 'a' => array( 'href' => true, 'target' => true, 'rel' => true ) ) ) . '</li>';
		} else {
			echo '<li>' . esc_html__( 'Create an API key with your AI provider.', 'tarkva-ai-translations' ) . '</li>';
		}
		/* translators: %s: URL of the Connectors screen */
		echo '<li>' . wp_kses( sprintf( __( 'Open <a href="%s">Settings → Connectors</a>, install the provider\'s connector if asked, and paste the key.', 'tarkva-ai-translations' ), esc_url( admin_url( 'options-connectors.php' ) ) ), array( 'a' => array( 'href' => true ) ) ) . '</li>';
		echo '<li>' . esc_html__( 'Come back here: the provider shows Ready, and translating works.', 'tarkva-ai-translations' ) . '</li>';
		echo '</ol><p class="description">' . esc_html__( 'You pay your provider directly. Prefer DeepL or Google Translate? Add a key under Translation engines below.', 'tarkva-ai-translations' ) . '</p>';
		Ui::card_close();
	}

	private function engine_item( string $id, EngineAdapter $engine, bool $enabled ): void {
		$schema    = (array) apply_filters( 'tarkva_ait_engine_settings_schema', $engine->settings_schema(), $id );
		$connector = $engine instanceof WordPressAiEngine && '' !== $engine->provider() ? ( WordPressAiEngine::connectors()[ $engine->provider() ] ?? null ) : null;
		$has_key   = '' !== (string) EngineSettings::get( $id, 'api_key', '' ) || EngineSettings::from_constant( $id, 'api_key' );
		$models    = $engine instanceof WordPressAiEngine ? $engine->models() : $this->models( $engine, $has_key );
		[ $state, $label ] = $this->state( $engine, $connector, $has_key, $models );
		$paused            = \TarkvaAit\Pipeline\Engine\EngineHealth::down_until( $id );
		if ( $paused ) {
			/* translators: %s: time of day */
			[ $state, $label ] = array( 'is-todo', sprintf( __( 'Paused until %s', 'tarkva-ai-translations' ), wp_date( 'H:i', $paused ) ) );
		}

		echo '<div class="tarkva-ait-engine" data-tarkva-ait-item>';
		echo '<input type="hidden" name="order[]" value="' . esc_attr( $id ) . '">';
		echo '<div class="tarkva-ait-order"><button type="button" class="button" data-tarkva-ait-move="up" aria-label="' . esc_attr__( 'Move up', 'tarkva-ai-translations' ) . '">&#9650;</button><button type="button" class="button" data-tarkva-ait-move="down" aria-label="' . esc_attr__( 'Move down', 'tarkva-ai-translations' ) . '">&#9660;</button></div>';
		printf( '<div class="tarkva-ait-engine-name"><strong>%1$s</strong><span class="description">%2$s</span></div>', esc_html( $engine->label() ), esc_html( $this->kind( $id, $engine ) ) );
		printf( '<span class="tarkva-ait-state %1$s">%2$s</span>', esc_attr( $state ), esc_html( $label ) );
		echo '<span>';
		Ui::toggle( 'enabled[' . $id . ']', $enabled, '', '', '' );
		echo '</span>';

		echo '<div class="tarkva-ait-engine-body">';
		if ( $connector ) {
			$this->connector_note( $engine->label(), $connector );
		} elseif ( 'wp_ai' === $id ) {
			echo '<p class="description">' . wp_kses_post( sprintf( /* translators: %s: URL */ __( 'Uses the AI provider connected in <a href="%s">Settings → Connectors</a>; WordPress chooses which one.', 'tarkva-ai-translations' ), esc_url( admin_url( 'options-connectors.php' ) ) ) ) . '</p>';
		} elseif ( 'pseudo' === $id ) {
			echo '<p class="description">' . esc_html__( 'For testing: puts the language code in front of the text. Only with WP_DEBUG.', 'tarkva-ai-translations' ) . '</p>';
		}
		foreach ( $connector && ! $connector['ready'] ? array() : $schema as $key => $field ) {
			$this->field( $id, (string) $key, (array) $field, $models );
		}
		if ( $connector && $connector['ready'] && in_array( $engine instanceof WordPressAiEngine ? $engine->provider() : '', array( 'openai', 'anthropic' ), true ) && ! isset( $schema['batch'] ) ) {
			echo '<div class="tarkva-ait-row"><div class="tarkva-ait-label">' . esc_html__( 'Batch API', 'tarkva-ai-translations' ) . '</div><div><p>' . esc_html__( 'Large backlogs at about half the price, delivered within 24 hours.', 'tarkva-ai-translations' ) . ' <a href="' . esc_url( Ui::PRO_URL ) . '" target="_blank" rel="noopener">' . esc_html__( 'Get PRO', 'tarkva-ai-translations' ) . '</a>';
			Ui::pro_tag();
			echo '</p></div></div>';
		}
		echo '</div></div>';
	}

	private function kind( string $id, EngineAdapter $engine ): string {
		if ( $engine instanceof WordPressAiEngine ) {
			return __( 'AI, through WordPress Connectors', 'tarkva-ai-translations' );
		}
		return match ( $id ) {
			'tarkva_ai' => __( 'Tarkva AI offers the most simple setup for efficient and accurate translations. No API key configuration or third-party subscriptions.', 'tarkva-ai-translations' ),
			'deepl'     => __( 'Machine translation, your own DeepL key', 'tarkva-ai-translations' ),
			'google'    => __( 'Machine translation, your own Google Cloud key', 'tarkva-ai-translations' ),
			'pseudo'    => __( 'Test engine', 'tarkva-ai-translations' ),
			default     => '',
		};
	}

	/**
	 * @param array{installed:bool, active:bool, key:bool, ready:bool}|null $connector
	 * @param string[] $models
	 * @return array{0:string, 1:string}
	 */
	private function state( EngineAdapter $engine, ?array $connector, bool $has_key, array $models ): array {
		if ( $engine->is_configured() ) {
			return array( 'is-ok', __( 'Ready', 'tarkva-ai-translations' ) );
		}
		if ( $connector ) {
			return match ( true ) {
				! $connector['installed'] => array( '', __( 'Not connected', 'tarkva-ai-translations' ) ),
				! $connector['active']    => array( 'is-todo', __( 'Connector inactive', 'tarkva-ai-translations' ) ),
				! $connector['key']       => array( 'is-todo', __( 'Key missing', 'tarkva-ai-translations' ) ),
				default                   => array( 'is-error', __( 'Key not accepted', 'tarkva-ai-translations' ) ),
			};
		}
		if ( $has_key && $models ) {
			return array( 'is-todo', __( 'Choose a model', 'tarkva-ai-translations' ) );
		}
		if ( $has_key && $engine instanceof ModelCatalog ) {
			return array( 'is-error', __( 'Key not accepted', 'tarkva-ai-translations' ) );
		}
		return array( '', __( 'Not set up', 'tarkva-ai-translations' ) );
	}

	/** @param array{installed:bool, active:bool, key:bool, ready:bool, credentials_url:string} $c */
	private function connector_note( string $name, array $c ): void {
		$connectors = esc_url( admin_url( 'options-connectors.php' ) );
		$text       = match ( true ) {
			$c['ready']      => /* translators: 1: URL of the Connectors screen, 2: provider name */ __( 'Connected in <a href="%1$s">Settings → Connectors</a>.', 'tarkva-ai-translations' ),
			! $c['installed'] => /* translators: 1: URL of the Connectors screen, 2: provider name */ __( 'Install the %2$s connector under <a href="%1$s">Settings → Connectors</a> and add your API key there.', 'tarkva-ai-translations' ),
			! $c['active']    => /* translators: 1: URL of the Connectors screen, 2: provider name */ __( 'Activate the %2$s connector under <a href="%1$s">Settings → Connectors</a>.', 'tarkva-ai-translations' ),
			! $c['key']       => /* translators: 1: URL of the Connectors screen, 2: provider name */ __( 'Add your %2$s API key under <a href="%1$s">Settings → Connectors</a>.', 'tarkva-ai-translations' ),
			default           => /* translators: 1: URL of the Connectors screen, 2: provider name */ __( 'WordPress could not use the %2$s key. Check it under <a href="%1$s">Settings → Connectors</a>.', 'tarkva-ai-translations' ),
		};
		echo '<p class="description">' . wp_kses( sprintf( $text, $connectors, esc_html( $name ) ), array( 'a' => array( 'href' => true ) ) );
		if ( ! $c['key'] && '' !== $c['credentials_url'] ) {
			echo ' <a href="' . esc_url( $c['credentials_url'] ) . '" target="_blank" rel="noopener">' . esc_html__( 'Get a key', 'tarkva-ai-translations' ) . '</a>';
		}
		echo '</p>';
	}

	/**
	 * @param array<string, mixed> $field
	 * @param string[] $models
	 */
	private function field( string $id, string $key, array $field, array $models ): void {
		$name     = 'engines[' . $id . '][' . $key . ']';
		$value    = EngineSettings::get( $id, $key );
		$help     = (string) ( $field['help'] ?? '' );
		$field_id = 'tarkva-ait-' . $id . '-' . $key;
		Ui::row_open( (string) ( $field['label'] ?? $key ), $field_id );
		if ( 'note' === ( $field['type'] ?? '' ) ) {
			echo esc_html( $help );
			$help = '';
		} elseif ( EngineSettings::from_constant( $id, $key ) ) {
			echo '<em>' . esc_html__( 'Set in wp-config.php', 'tarkva-ai-translations' ) . '</em>';
		} elseif ( 'select' === ( $field['type'] ?? '' ) ) {
			echo '<select id="' . esc_attr( $field_id ) . '" name="' . esc_attr( $name ) . '">';
			foreach ( (array) ( $field['options'] ?? array() ) as $ov => $ol ) {
				printf( '<option value="%s"%s>%s</option>', esc_attr( (string) $ov ), selected( (string) $value, (string) $ov, false ), esc_html( (string) $ol ) );
			}
			echo '</select>';
		} elseif ( 'password' === ( $field['type'] ?? '' ) ) {
			echo '<input type="password" class="tarkva-ait-wide" id="' . esc_attr( $field_id ) . '" name="' . esc_attr( $name ) . '" value="" placeholder="' . esc_attr( $value ? '••••••••' . substr( (string) $value, -4 ) : '' ) . '" autocomplete="off">';
			if ( '' !== (string) $value ) {
				echo ' <label><input type="checkbox" name="' . esc_attr( 'engines_remove[' . $id . '][' . $key . ']' ) . '" value="1"> ' . esc_html__( 'Remove key', 'tarkva-ai-translations' ) . '</label>';
			}
		} else {
			$options = 'model' === $key ? $models : array_map( 'strval', (array) ( $field['options'] ?? array() ) );
			$list    = $options ? 'tarkva-ait-list-' . $id . '-' . $key : '';
			echo '<input type="text" class="tarkva-ait-wide" id="' . esc_attr( $field_id ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( (string) $value ) . '"' . ( '' !== $list ? ' list="' . esc_attr( $list ) . '" autocomplete="off"' : '' ) . '>';
			if ( '' !== $list ) {
				echo '<datalist id="' . esc_attr( $list ) . '">';
				foreach ( $options as $opt ) {
					echo '<option value="' . esc_attr( (string) $opt ) . '"></option>';
				}
				echo '</datalist>';
				if ( 'model' === $key ) {
					$help = __( 'Pick from the list or type a model name. Empty: the provider\'s default model.', 'tarkva-ai-translations' );
				}
			}
		}
		if ( ! empty( $field['pro'] ) ) {
			Ui::pro_tag();
		}
		Ui::row_close( $help );
	}

	private function instructions(): void {
		$this->form_open( 'instructions' );
		Ui::card_open( __( 'About your website', 'tarkva-ai-translations' ) );
		echo '<p>' . esc_html__( 'Sent with every AI request, together with your site title and tagline, so ambiguous words get the meaning that fits your site.', 'tarkva-ai-translations' ) . '</p>';
		echo '<textarea class="large-text" rows="2" name="about" maxlength="500" aria-label="' . esc_attr__( 'About your website', 'tarkva-ai-translations' ) . '">' . esc_textarea( (string) get_option( self::OPTION_ABOUT, '' ) ) . '</textarea>';
		Ui::card_close();
		Ui::card_open( __( 'AI instructions', 'tarkva-ai-translations' ) );
		echo '<p>' . esc_html__( 'Style and wording rules sent with every AI request. Each request holds a few texts, so state anything that must stay the same everywhere (such as formal or informal address) as a fixed rule. DeepL and Google ignore these. Rules for one language: Languages → Settings.', 'tarkva-ai-translations' ) . '</p>';
		echo '<textarea class="large-text code" rows="12" name="brief" maxlength="' . (int) Brief::MAX_CHARS . '" aria-label="' . esc_attr__( 'AI instructions', 'tarkva-ai-translations' ) . '">' . esc_textarea( Brief::site() ) . '</textarea>';
		if ( Brief::is_custom() ) {
			echo '<p><label><input type="checkbox" name="brief_reset" value="1"> ' . esc_html__( 'Restore the default instructions', 'tarkva-ai-translations' ) . '</label></p>';
		}
		Ui::card_close();
		echo '<div class="tarkva-ait-actions">';
		submit_button( __( 'Save changes', 'tarkva-ai-translations' ), 'primary', 'submit', false );
		echo '</div></form>';
	}

	private function usage(): void {
		$limits = Budget::limits();
		$usage  = new Budget();
		$today  = $usage->used_words( gmdate( 'Y-m-d' ) );
		$month  = $usage->used_words( gmdate( 'Y-m-01' ), gmdate( 'Y-m-d' ) );
		$periods = array(
			__( 'Today', 'tarkva-ai-translations' )      => array( gmdate( 'Y-m-d' ), gmdate( 'Y-m-d' ) ),
			__( 'This month', 'tarkva-ai-translations' ) => array( gmdate( 'Y-m-01' ), gmdate( 'Y-m-d' ) ),
			__( 'Last month', 'tarkva-ai-translations' ) => array( gmdate( 'Y-m-01', strtotime( 'first day of last month' ) ), gmdate( 'Y-m-t', strtotime( 'first day of last month' ) ) ),
			__( 'All time', 'tarkva-ai-translations' )   => array( '2000-01-01', gmdate( 'Y-m-d' ) ),
		);
		$rows  = array_map( static fn( array $p ) => $usage->totals( $p[0], $p[1] ), $periods );
		$chars = (bool) array_sum( array_column( $rows, 'chars' ) );
		Ui::card_open( __( 'Usage', 'tarkva-ai-translations' ) );
		echo '<table class="widefat striped tarkva-ait-usage"><thead><tr><th></th><th>' . esc_html__( 'Words', 'tarkva-ai-translations' ) . '</th><th>' . esc_html__( 'AI tokens in', 'tarkva-ai-translations' ) . '</th><th>' . esc_html__( 'AI tokens out', 'tarkva-ai-translations' ) . '</th>' . ( $chars ? '<th>' . esc_html__( 'Characters (DeepL, Google)', 'tarkva-ai-translations' ) . '</th>' : '' ) . '</tr></thead><tbody>';
		foreach ( $rows as $label => $r ) {
			echo '<tr><th scope="row">' . esc_html( (string) $label ) . '</th><td>' . esc_html( number_format_i18n( $r['words'] ) ) . '</td><td>' . esc_html( number_format_i18n( $r['tokens_in'] ) ) . '</td><td>' . esc_html( number_format_i18n( $r['tokens_out'] ) ) . '</td>' . ( $chars ? '<td>' . esc_html( number_format_i18n( $r['chars'] ) ) . '</td>' : '' ) . '</tr>';
		}
		echo '</tbody></table><p class="description">' . esc_html__( 'Tokens and characters as each provider reports them.', 'tarkva-ai-translations' ) . '</p>';
		Ui::card_close();
		$this->form_open( 'limits' );
		Ui::card_open( __( 'Word limits', 'tarkva-ai-translations' ) );
		echo '<p>' . esc_html__( 'Limit the amount of words sent to translation. All languages use the same pool of words. Leave empty for no limit.', 'tarkva-ai-translations' ) . '</p>';
		foreach ( array( 'daily' => array( __( 'Per day', 'tarkva-ai-translations' ), $today, __( 'Used today', 'tarkva-ai-translations' ) ), 'monthly' => array( __( 'Per month', 'tarkva-ai-translations' ), $month, __( 'Used this month', 'tarkva-ai-translations' ) ) ) as $k => [ $label, $used, $used_label ] ) {
			Ui::row_open( $label, 'tarkva-ait-' . $k );
			echo '<input id="tarkva-ait-' . esc_attr( $k ) . '" type="number" step="1" min="0" class="regular-text" name="' . esc_attr( $k . '_words' ) . '" value="' . esc_attr( $limits[ $k ] ? (string) $limits[ $k ] : '' ) . '"> ' . esc_html__( 'words', 'tarkva-ai-translations' );
			$max = (int) $limits[ $k ];
			echo '<p class="description">' . esc_html( $used_label . ': ' . number_format_i18n( $used ) . ( $max ? ' / ' . number_format_i18n( $max ) : '' ) ) . '</p>';
			if ( $max ) {
				$pct = min( 100, (int) round( 100 * $used / $max ) );
				printf( '<div class="tarkva-ait-meter%1$s"><span style="width:%2$d%%"></span></div>', $pct >= 90 ? ' is-high' : '', (int) $pct );
			}
			Ui::row_close();
		}
		echo '<div class="tarkva-ait-actions">';
		submit_button( __( 'Save changes', 'tarkva-ai-translations' ), 'primary', 'submit', false );
		echo '</div>';
		Ui::card_close();
		echo '</form>';
		$this->queue->content();
	}

	/** @return string[] */
	private function models( EngineAdapter $engine, bool $has_key ): array {
		if ( ! $engine instanceof ModelCatalog || ( ! $has_key && '' === (string) EngineSettings::get( $engine->id(), 'base_url', '' ) ) ) {
			return array();
		}
		$key  = self::models_key( $engine );
		$list = get_transient( $key );
		if ( ! is_array( $list ) ) {
			$list = $engine->list_models();
			set_transient( $key, $list, $list ? 12 * HOUR_IN_SECONDS : 10 * MINUTE_IN_SECONDS );
		}
		return array_values( array_filter( $list, 'is_string' ) );
	}

	private static function models_key( EngineAdapter $engine ): string {
		$id = $engine->id();
		return 'tarkva_ait_models_' . $id . '_' . substr( md5( (string) EngineSettings::get( $id, 'api_key', '' ) . '|' . (string) EngineSettings::get( $id, 'base_url', '' ) ), 0, 10 );
	}

	public function save(): void {
		check_admin_referer( 'tarkva_ait_save_engines' );
		AdminModule::allowed();
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce and capability checked by AdminModule::check() above
		$section = sanitize_key( wp_unslash( $_POST['section'] ?? 'engines' ) );
		if ( 'engines' === $section ) {
			/** @var EngineRegistry $registry */
			$registry = $this->plugin->get( 'engines' );
			$posted   = (array) map_deep( wp_unslash( $_POST['engines'] ?? array() ), 'sanitize_text_field' );
			$removed  = (array) map_deep( wp_unslash( $_POST['engines_remove'] ?? array() ), 'sanitize_text_field' );
			foreach ( $registry->all() as $id => $engine ) {
				$id = (string) $id;
				$schema = (array) apply_filters( 'tarkva_ait_engine_settings_schema', $engine->settings_schema(), $id );
				$clean  = array();
				foreach ( (array) ( $posted[ $id ] ?? array() ) as $k => $v ) {
					$k = (string) $k;
					if ( ! isset( $schema[ $k ] ) || EngineSettings::from_constant( $id, $k ) ) {
						continue;
					}
					$v = sanitize_text_field( (string) $v );
					if ( '' === $v && 'password' === ( $schema[ $k ]['type'] ?? '' ) ) {
						continue;
					}
					$clean[ $k ] = $v;
				}
				foreach ( array_keys( (array) ( $removed[ $id ] ?? array() ) ) as $k ) {
					if ( 'password' === ( $schema[ (string) $k ]['type'] ?? '' ) ) {
						$clean[ (string) $k ] = '';
					}
				}
				if ( $clean ) {
					EngineSettings::update( $id, $clean );
				}
				delete_transient( self::models_key( $engine ) );
				delete_transient( 'tarkva_ait_models_' . $id );
			}
			$order   = array_values( array_intersect( array_map( 'sanitize_key', (array) wp_unslash( $_POST['order'] ?? array() ) ), array_keys( $registry->all() ) ) );
			$enabled = array_map( 'sanitize_key', array_keys( (array) map_deep( wp_unslash( $_POST['enabled'] ?? array() ), 'sanitize_key' ) ) );
			$chain   = array_values( array_filter( $order, static fn( string $id ) => in_array( $id, $enabled, true ) ) );
			update_option( EngineRegistry::OPTION_ORDER, $order, false );
			update_option( EngineRegistry::OPTION_CHAIN, $chain ? $chain : array( EngineRegistry::NONE ), false );
		} elseif ( 'instructions' === $section ) {
			Brief::save( empty( $_POST['brief_reset'] ) ? sanitize_textarea_field( wp_unslash( $_POST['brief'] ?? '' ) ) : '' );
			update_option( self::OPTION_ABOUT, mb_substr( sanitize_textarea_field( wp_unslash( $_POST['about'] ?? '' ) ), 0, 500 ), false );
		} elseif ( 'limits' === $section ) {
			update_option( Budget::OPTION, array( 'daily_words' => max( 0, intval( $_POST['daily_words'] ?? 0 ) ), 'monthly_words' => max( 0, intval( $_POST['monthly_words'] ?? 0 ) ) ) );
		}
		// phpcs:enable
		$tabs = array( 'engines' => 'engines', 'instructions' => 'instructions', 'limits' => 'usage' );
		AdminModule::back( self::SLUG, __( 'Changes saved.', 'tarkva-ai-translations' ), 'success', array( 'tab' => $tabs[ $section ] ?? 'engines' ) );
	}
}
