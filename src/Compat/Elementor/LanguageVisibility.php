<?php

namespace TarkvaAit\Compat\Elementor;

use TarkvaAit\Plugin;

defined( 'ABSPATH' ) || exit;

final class LanguageVisibility {

	public const HIDE      = 'tarkva_ait_hide';
	public const HIDE_IN   = 'tarkva_ait_hide_in';
	public const ONLY      = 'tarkva_ait_only';
	public const ONLY_IN   = 'tarkva_ait_only_in';
	public const TRANSLATE = 'tarkva_ait_only_translate';

	public function __construct( private readonly Plugin $plugin ) {}

	public function register(): void {
		foreach ( array( 'widget', 'section', 'container', 'column' ) as $type ) {
			add_filter( "elementor/frontend/{$type}/should_render", array( $this, 'should_render' ), 10, 2 );
		}
		foreach ( array( 'common', 'section', 'container' ) as $stack ) {
			add_action( "elementor/element/{$stack}/_section_responsive/after_section_end", array( $this, 'controls' ) );
		}
		add_filter( 'elementor/element/is_dynamic_content', array( $this, 'never_cached' ), 20, 2 );
	}

	/**
	 * @param mixed $dynamic
	 * @param mixed $data
	 */
	public function never_cached( mixed $dynamic, mixed $data = array() ): mixed {
		$settings = (array) ( ( (array) $data )['settings'] ?? array() );
		return $dynamic || 'yes' === ( $settings[ self::HIDE ] ?? '' ) || 'yes' === ( $settings[ self::ONLY ] ?? '' );
	}

	/** @param \Elementor\Controls_Stack $element */
	public function controls( object $element ): void {
		$options = array();
		foreach ( $this->plugin->registry()->all() as $lang ) {
			$options[ $lang->locale ] = $lang->name;
		}
		$element->start_controls_section(
			'tarkva_ait_languages',
			array(
				'label' => __( 'Languages', 'tarkva-ai-translations' ),
				'tab'   => \Elementor\Controls_Manager::TAB_ADVANCED,
			)
		);
		$element->add_control(
			self::HIDE,
			array(
				'label' => __( 'Hide in some languages', 'tarkva-ai-translations' ),
				'type'  => \Elementor\Controls_Manager::SWITCHER,
			)
		);
		$element->add_control(
			self::HIDE_IN,
			array(
				'label'       => __( 'Hide in these languages', 'tarkva-ai-translations' ),
				'type'        => \Elementor\Controls_Manager::SELECT2,
				'multiple'    => true,
				'label_block' => true,
				'options'     => $options,
				'condition'   => array( self::HIDE => 'yes' ),
			)
		);
		$element->add_control(
			self::ONLY,
			array(
				'label'     => __( 'Show in one language only', 'tarkva-ai-translations' ),
				'type'      => \Elementor\Controls_Manager::SWITCHER,
				'separator' => 'before',
			)
		);
		$element->add_control(
			self::ONLY_IN,
			array(
				'label'       => __( 'Language', 'tarkva-ai-translations' ),
				'type'        => \Elementor\Controls_Manager::SELECT2,
				'label_block' => true,
				'options'     => $options,
				'condition'   => array( self::ONLY => 'yes' ),
			)
		);
		$element->add_control(
			self::TRANSLATE,
			array(
				'label'       => __( 'Translate this element', 'tarkva-ai-translations' ),
				'description' => __( 'Only if its text is written in the default language.', 'tarkva-ai-translations' ),
				'type'        => \Elementor\Controls_Manager::SWITCHER,
				'condition'   => array( self::ONLY => 'yes' ),
			)
		);
		$element->end_controls_section();
	}

	public function should_render( mixed $render, mixed $element = null ): mixed {
		$lang = $this->plugin->context()->current();
		if ( ! $render || ! $lang || ! is_object( $element ) || ! method_exists( $element, 'get_data' ) || \Elementor\Plugin::$instance->preview->is_preview_mode() ) {
			return $render;
		}
		return ! self::hidden( (array) $element->get_data( 'settings' ), $lang->locale );
	}

	/** @param array<string, mixed> $settings */
	public static function hidden( array $settings, string $locale ): bool {
		if ( 'yes' === ( $settings[ self::ONLY ] ?? '' ) && ! empty( $settings[ self::ONLY_IN ] ) && $locale !== $settings[ self::ONLY_IN ] ) {
			return true;
		}
		return 'yes' === ( $settings[ self::HIDE ] ?? '' ) && in_array( $locale, (array) ( $settings[ self::HIDE_IN ] ?? array() ), true );
	}

	/** @param array<string, mixed> $settings */
	public static function written_in_its_language( array $settings ): bool {
		return 'yes' === ( $settings[ self::ONLY ] ?? '' ) && ! empty( $settings[ self::ONLY_IN ] ) && 'yes' !== ( $settings[ self::TRANSLATE ] ?? '' );
	}
}
