<?php

namespace TarkvaAit\Compat\Elementor;

defined( 'ABSPATH' ) || exit;

final class FieldMap {

	private const TRANSIENT = 'tarkva_ait_elementor_fields';

	private const RULES = 2;

	private const SKIP_TYPES = array( 'common', 'common-base', 'common-optimized', 'shortcode', 'html', 'menu-anchor', 'code-highlight', 'lottie' );

	private const DENY_NAME_RE = '/(?:^|_)(?:id|ids|css|class|classes|selector|selectors|anchor|html_tag|tag|slug|key|keys|attributes|username|number|phone|mail|email|address|shortcode|svg|json|query|token|api|hash|webhook|webhooks|redirect|redirect_to|form_name|field_value|video_link)(?:_|$)/';

	private const DEFAULTS = array(
		'form' => array(
			'form_fields'            => array(
				'field_label'     => DataWalker::KIND_LINE,
				'placeholder'     => DataWalker::KIND_LINE,
				'field_options'   => DataWalker::KIND_OPTIONS,
				'acceptance_text' => DataWalker::KIND_AREA,
				'field_html'      => DataWalker::KIND_AREA,
			),
			'button_text'            => DataWalker::KIND_LINE,
			'step_next_label'        => DataWalker::KIND_LINE,
			'step_previous_label'    => DataWalker::KIND_LINE,
			'success_message'        => DataWalker::KIND_LINE,
			'error_message'          => DataWalker::KIND_LINE,
			'server_message'         => DataWalker::KIND_LINE,
			'invalid_message'        => DataWalker::KIND_LINE,
			'required_field_message' => DataWalker::KIND_LINE,
		),
	);

	/** @var array<string, array<string, string|array<string, string>>>|null */
	private ?array $map = null;

	/** @return array<string, array<string, string|array<string, string>>> */
	public function get(): array {
		if ( null !== $this->map ) {
			return $this->map;
		}
		$sig    = $this->signature();
		$cached = get_transient( self::TRANSIENT );
		if ( is_array( $cached ) && ( $cached['sig'] ?? '' ) === $sig && is_array( $cached['map'] ?? null ) ) {
			$map = $cached['map'];
		} else {
			$map = $this->build();
			if ( did_action( 'init' ) && $map ) {
				set_transient( self::TRANSIENT, array( 'sig' => $sig, 'map' => $map ), WEEK_IN_SECONDS );
			}
		}

		$map       = (array) apply_filters( 'tarkva_ait_elementor_fields', $map );
		$this->map = $map;
		return $map;
	}

	public function hash(): string {
		return md5( (string) wp_json_encode( $this->get() ) );
	}

	public function flush(): void {
		$this->map = null;
		delete_transient( self::TRANSIENT );
	}

	/** @return array<string, array<string, string|array<string, string>>> */
	private function build(): array {
		$map = array();
		try {
			$class = '\Elementor\Plugin';
			if ( did_action( 'init' ) && class_exists( $class ) && is_object( $class::$instance ?? null ) ) {
				$map = $this->introspect( $class::$instance );
			}
		} catch ( \Throwable $e ) {
			$map = array();
		}
		foreach ( self::DEFAULTS as $type => $fields ) {
			$map[ $type ] = ( $map[ $type ] ?? array() ) + $fields;
		}
		foreach ( $this->wpml_config_files() as $file ) {
			$xml = (string) file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reads a local wpml-config.xml shipped by an installed plugin
			foreach ( self::parse_wpml_widgets( $xml ) as $type => $fields ) {
				$map[ $type ] = array_replace( $map[ $type ] ?? array(), $fields );
			}
		}
		ksort( $map );
		return $map;
	}

	/** @return array<string, array<string, string|array<string, string>>> */
	private function introspect( object $el ): array {
		$types = array_merge( (array) $el->elements_manager->get_element_types(), (array) $el->widgets_manager->get_widget_types() );
		$map   = array();
		foreach ( $types as $name => $element ) {
			$name = (string) $name;
			if ( in_array( $name, self::SKIP_TYPES, true ) || ! is_object( $element ) ) {
				continue;
			}
			$fields = array();
			if ( method_exists( $element, 'get_props_schema' ) ) {
				$fields = self::from_props_schema( (array) $element::get_props_schema() );
			}
			if ( method_exists( $element, 'get_controls' ) ) {
				$fields += self::from_controls( (array) $element->get_controls() );
			}
			if ( $fields ) {
				$map[ $name ] = $fields;
			}
		}
		return $map;
	}

	/**
	 * @param array<string, mixed> $controls
	 * @return array<string, string|array<string, string>>
	 */
	public static function from_controls( array $controls ): array {
		$fields = array();
		foreach ( $controls as $name => $control ) {
			if ( ! is_array( $control ) ) {
				continue;
			}
			if ( in_array( $control['tab'] ?? '', array( 'style', 'advanced' ), true ) ) {
				continue;
			}
			$name = (string) ( $control['name'] ?? $name );
			if ( 'repeater' === ( $control['type'] ?? '' ) && isset( $control['fields'] ) && is_array( $control['fields'] ) && ! str_starts_with( $name, '_' ) ) {
				$sub = array();
				foreach ( $control['fields'] as $sub_name => $sub_control ) {
					if ( is_array( $sub_control ) ) {
						$sub_name = (string) ( $sub_control['name'] ?? $sub_name );
						$kind     = self::classify( $sub_name, $sub_control );
						if ( null !== $kind ) {
							$sub[ $sub_name ] = $kind;
						}
					}
				}
				if ( $sub ) {
					$fields[ $name ] = $sub;
				}
				continue;
			}
			$kind = self::classify( $name, $control );
			if ( null !== $kind ) {
				$fields[ $name ] = $kind;
			}
		}
		return $fields;
	}

	/** @param array<string, mixed> $control */
	public static function classify( string $name, array $control ): ?string {
		$kind = match ( (string) ( $control['type'] ?? '' ) ) {
			'text'     => DataWalker::KIND_LINE,
			'textarea' => DataWalker::KIND_AREA,
			'wysiwyg'  => DataWalker::KIND_VISUAL,
			'url'      => DataWalker::KIND_LINK,
			default    => null,
		};
		if ( null === $kind || str_starts_with( $name, '_' ) ) {
			return null;
		}
		if ( DataWalker::KIND_LINK === $kind ) {
			return $kind;
		}
		if ( 'field_options' === $name ) {
			return DataWalker::KIND_OPTIONS;
		}
		if ( str_starts_with( $name, 'email_' ) || preg_match( self::DENY_NAME_RE, $name ) || preg_match( '/(?:^|_)(?:url|link)$/', $name ) ) {
			return null;
		}
		$dynamic = $control['dynamic'] ?? null;
		if ( is_array( $dynamic ) ) {
			if ( array_key_exists( 'active', $dynamic ) && false === $dynamic['active'] ) {
				return null;
			}
			if ( in_array( 'url', (array) ( $dynamic['categories'] ?? array() ), true ) ) {
				return null;
			}
		}
		return $kind;
	}

	/**
	 * @param array<string, mixed> $schema
	 * @return array<string, string>
	 */
	public static function from_props_schema( array $schema ): array {
		$fields = array();
		foreach ( $schema as $key => $prop ) {
			if ( ! is_object( $prop ) || ! method_exists( $prop, 'get_key' ) ) {
				continue;
			}
			$types = array( (string) $prop::get_key() );
			if ( 'union' === $types[0] && method_exists( $prop, 'get_prop_types' ) ) {
				$types = array_map( 'strval', array_keys( (array) $prop->get_prop_types() ) );
			}
			if ( str_starts_with( (string) $key, '_' ) ) {
				continue;
			}
			if ( array_intersect( $types, array( 'html', 'escaped-html', 'html-v2', 'html-v3' ) ) ) {
				$fields[ (string) $key ] = DataWalker::KIND_AREA;
			} elseif ( in_array( 'link', $types, true ) ) {
				$fields[ (string) $key ] = DataWalker::KIND_LINK;
			}
		}
		return $fields;
	}

	/** @return array<string, array<string, string|array<string, string>>> */
	public static function parse_wpml_widgets( string $xml ): array {
		if ( '' === $xml || false === stripos( $xml, 'elementor-widgets' ) || ! function_exists( 'simplexml_load_string' ) ) {
			return array();
		}
		$prev = libxml_use_internal_errors( true );
		$doc  = simplexml_load_string( $xml, 'SimpleXMLElement', LIBXML_NONET );
		libxml_clear_errors();
		libxml_use_internal_errors( $prev );
		if ( false === $doc || ! isset( $doc->{'elementor-widgets'} ) ) {
			return array();
		}
		$map = array();
		foreach ( $doc->{'elementor-widgets'}->widget as $widget ) {
			$name = (string) $widget['name'];
			if ( '' === $name ) {
				continue;
			}
			$fields = array();
			foreach ( $widget->fields as $group ) {
				foreach ( $group->field as $field ) {
					$entry = self::wpml_field( $field );
					if ( $entry ) {
						$fields[ $entry[0] ] = $entry[1];
					}
				}
			}
			foreach ( $widget->{'fields-in-item'} as $group ) {
				$items = (string) $group['items_of'];
				if ( '' === $items ) {
					continue;
				}
				$sub = array();
				foreach ( $group->field as $field ) {
					$entry = self::wpml_field( $field );
					if ( $entry ) {
						$sub[ $entry[0] ] = $entry[1];
					}
				}
				if ( $sub ) {
					$fields[ $items ] = $sub;
				}
			}
			if ( $fields ) {
				$map[ $name ] = $fields;
			}
		}
		return $map;
	}

	/** @return array{0: string, 1: string}|null */
	private static function wpml_field( \SimpleXMLElement $field ): ?array {
		$path = trim( (string) $field );
		$type = strtoupper( (string) $field['editor_type'] );
		if ( '' === $path ) {
			return null;
		}
		if ( str_contains( $path, '>' ) ) {
			[ $base, $leaf ] = array_map( 'trim', explode( '>', $path, 2 ) );
			return 'url' === $leaf && '' !== $base ? array( $base, DataWalker::KIND_LINK ) : null;
		}
		$kind = match ( $type ) {
			'AREA'   => DataWalker::KIND_AREA,
			'VISUAL' => DataWalker::KIND_VISUAL,
			'LINK'   => DataWalker::KIND_LINK,
			default  => DataWalker::KIND_LINE,
		};
		return array( $path, $kind );
	}

	/** @return string[] */
	private function wpml_config_files(): array {
		return \TarkvaAit\Compat\Wpml\WpmlConfig::config_files();
	}

	private function signature(): string {
		return md5(
			implode(
				'|',
				array(
					self::RULES,
					defined( 'ELEMENTOR_VERSION' ) ? ELEMENTOR_VERSION : '',
					defined( 'ELEMENTOR_PRO_VERSION' ) ? ELEMENTOR_PRO_VERSION : '',
					defined( 'TARKVA_AIT_VERSION' ) ? TARKVA_AIT_VERSION : '',
					md5( (string) wp_json_encode( array( get_option( 'active_plugins' ), is_multisite() ? get_site_option( 'active_sitewide_plugins' ) : null ) ) ),
					get_stylesheet(),
				)
			)
		);
	}
}
