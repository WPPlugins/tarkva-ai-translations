<?php

namespace TarkvaAit\Compat\Elementor;

use TarkvaAit\Store\Text;

defined( 'ABSPATH' ) || exit;

final class DataWalker {

	public const KIND_LINE    = 'line';
	public const KIND_AREA    = 'area';
	public const KIND_VISUAL  = 'visual';
	public const KIND_LINK    = 'link';
	public const KIND_OPTIONS = 'options';
	public const KIND_OPTION = 'option';

	public const KINDS = array( self::KIND_LINE, self::KIND_AREA, self::KIND_VISUAL, self::KIND_LINK, self::KIND_OPTIONS );

	private const DYNAMIC_TEXT_KEYS = array( 'before', 'after', 'fallback' );

	private const TAG_RE = '/\[elementor-tag id="([^"]*)" name="([^"]*)" settings="([^"]*)"\]/';

	/** @param array<string, array<string, string|array<string, string>>> $map */
	public function __construct( private readonly array $map ) {}

	/**
	 * @param array $elements
	 * @param callable(string, array<string, string>):?string $visit
	 */
	public function walk( array $elements, callable $visit, bool $links_only = false ): array {
		foreach ( $elements as $i => $element ) {
			if ( is_array( $element ) ) {
				$elements[ $i ] = $this->walk_element( $element, $visit, $links_only );
			}
		}
		return $elements;
	}

	/**
	 * @param array<string, string|array<string, string>> $fields
	 * @return array<string, string|array<string, string>>
	 */
	private static function links_of( array $fields ): array {
		$out = array();
		foreach ( $fields as $key => $kind ) {
			if ( is_array( $kind ) ) {
				$inner = self::links_of( $kind );
				if ( $inner ) {
					$out[ $key ] = $inner;
				}
			} elseif ( self::KIND_LINK === $kind ) {
				$out[ $key ] = $kind;
			}
		}
		return $out;
	}

	/** @return array<int, array{text: string, type: string, setting: string, kind: string, element: string}> */
	public function collect( array $elements ): array {
		$units = array();
		$this->walk(
			$elements,
			static function ( string $text, array $meta ) use ( &$units ): ?string {
				$units[] = array( 'text' => $text ) + $meta;
				return null;
			}
		);
		return $units;
	}

	public static function type_of( array $element ): string {
		$el = (string) ( $element['elType'] ?? '' );
		return 'widget' === $el ? (string) ( $element['widgetType'] ?? '' ) : $el;
	}

	public static function format_for( string $kind, string $text ): int {
		if ( self::KIND_VISUAL === $kind ) {
			return Text::FORMAT_HTML;
		}
		if ( self::KIND_OPTION === $kind || self::KIND_OPTIONS === $kind ) {
			return Text::FORMAT_PLAIN;
		}
		return preg_match( '#<(?:[a-z][a-z0-9-]*|/[a-z][a-z0-9-]*|!--)[\s>/]#i', $text ) ? Text::FORMAT_HTML : Text::FORMAT_PLAIN;
	}

	public static function is_skippable( string $text, string $kind = '' ): bool {
		$t = trim( $text );
		if ( '' === $t || ( self::KIND_OPTION !== $kind && preg_match( '/^[a-z0-9_.#-]+$/', $t ) ) ) {
			return true;
		}
		if ( preg_match( '#^(?:[a-z][a-z0-9+.-]*:|//|www\.)\S*$#i', $t ) ) {
			return true;
		}
		if ( preg_match( '/^[^\s@<>]+@[^\s@<>]+\.[a-z]{2,}$/i', $t ) ) {
			return true;
		}
		return (bool) preg_match( '/^(?:\[[^\[\]]+\]\s*)+$/', $t );
	}

	private function walk_element( array $element, callable $visit, bool $links_only = false ): array {
		$type = self::type_of( $element );
		$id   = (string) ( $element['id'] ?? '' );
		$classes = preg_split( '/\s+/', (string) ( $element['settings']['_css_classes'] ?? $element['settings']['css_classes'] ?? '' ) ) ?: array();
		if ( array_intersect( $classes, array_merge( array( 'notranslate' ), \TarkvaAit\Pipeline\Placeholders::kept_classes() ) ) ) {
			$links_only = true;
		}
		if ( LanguageVisibility::written_in_its_language( (array) ( $element['settings'] ?? array() ) ) ) {
			$links_only = true;
		}
		if ( '' !== $type && isset( $this->map[ $type ] ) && isset( $element['settings'] ) && is_array( $element['settings'] ) ) {
			$fields = $links_only ? self::links_of( $this->map[ $type ] ) : $this->map[ $type ];
			if ( $fields ) {
				$element['settings'] = $this->walk_settings( $element['settings'], $fields, $visit, $type, $id, '' );
			}
		}
		if ( isset( $element['elements'] ) && is_array( $element['elements'] ) ) {
			$element['elements'] = $this->walk( $element['elements'], $visit, $links_only );
		}
		return $element;
	}

	/** @param array<string, string|array<string, string>> $fields */
	private function walk_settings( array $settings, array $fields, callable $visit, string $type, string $id, string $prefix ): array {
		foreach ( $fields as $key => $kind ) {
			if ( ! array_key_exists( $key, $settings ) ) {
				continue;
			}
			if ( is_array( $kind ) ) {
				if ( ! is_array( $settings[ $key ] ) ) {
					continue;
				}
				foreach ( $settings[ $key ] as $n => $item ) {
					if ( is_array( $item ) ) {
						$settings[ $key ][ $n ] = $this->walk_settings( $item, $kind, $visit, $type, $id, $prefix . $key . '.' . $n . '.' );
					}
				}
				continue;
			}
			$settings[ $key ] = $this->walk_value( $settings[ $key ], (string) $kind, $visit, array( 'type' => $type, 'setting' => $prefix . $key, 'kind' => (string) $kind, 'element' => $id ) );
		}

		if ( isset( $settings['__dynamic__'] ) && is_array( $settings['__dynamic__'] ) ) {
			foreach ( $settings['__dynamic__'] as $key => $tag ) {
				$kind = $fields[ $key ] ?? null;
				if ( ! is_string( $tag ) || ! is_string( $kind ) || self::KIND_LINK === $kind ) {
					continue;
				}
				$settings['__dynamic__'][ $key ] = $this->walk_dynamic( $tag, $visit, array( 'type' => $type, 'setting' => $prefix . $key, 'kind' => self::KIND_LINE, 'element' => $id ) );
			}
		}
		return $settings;
	}

	/** @param array<string, string> $meta */
	private function walk_value( mixed $value, string $kind, callable $visit, array $meta ): mixed {
		if ( is_array( $value ) && isset( $value['$$type'] ) ) {
			return $this->walk_typed( $value, $kind, $visit, $meta );
		}

		if ( self::KIND_LINK === $kind ) {
			if ( is_array( $value ) && isset( $value['url'] ) && is_string( $value['url'] ) && '' !== $value['url'] ) {
				$new = $visit( $value['url'], $meta );
				if ( null !== $new ) {
					$value['url'] = $new;
				}
			}
			return $value;
		}

		if ( ! is_string( $value ) || '' === trim( $value ) ) {
			return $value;
		}

		if ( self::KIND_OPTIONS === $kind ) {
			$changed = false;
			$new     = FormOptions::translate(
				$value,
				static function ( string $label ) use ( $visit, $meta, &$changed ): ?string {
					$t = $visit( $label, array( 'kind' => self::KIND_OPTION ) + $meta );
					if ( null !== $t && $t !== $label ) {
						$changed = true;
						return $t;
					}
					return null;
				}
			);
			return $changed ? $new : $value;
		}

		$new = $visit( $value, $meta );
		return null === $new ? $value : $new;
	}

	/** @param array<string, string> $meta */
	private function walk_typed( array $value, string $kind, callable $visit, array $meta ): array {
		$t = (string) $value['$$type'];
		if ( self::KIND_LINK === $kind ) {
			$dest = $value['value']['destination'] ?? null;
			if ( 'link' === $t && is_array( $dest ) && 'url' === ( $dest['$$type'] ?? '' ) && is_string( $dest['value'] ?? null ) && '' !== $dest['value'] ) {
				$new = $visit( $dest['value'], $meta );
				if ( null !== $new ) {
					$value['value']['destination']['value'] = $new;
				}
			}
			return $value;
		}
		if ( in_array( $t, array( 'html', 'escaped-html', 'string' ), true ) && is_string( $value['value'] ?? null ) && '' !== trim( $value['value'] ) ) {
			$new = $visit( $value['value'], $meta );
			if ( null !== $new ) {
				$value['value'] = $new;
			}
			return $value;
		}
		if ( in_array( $t, array( 'html-v2', 'html-v3' ), true ) && is_array( $value['value'] ?? null ) && empty( $value['value']['children'] ) ) {
			$content = $value['value']['content'] ?? null;
			if ( is_string( $content ) && '' !== trim( $content ) ) {
				$new = $visit( $content, $meta );
				if ( null !== $new ) {
					$value['value']['content'] = $new;
				}
			} elseif ( is_array( $content ) && 'string' === ( $content['$$type'] ?? '' ) && is_string( $content['value'] ?? null ) && '' !== trim( $content['value'] ) ) {
				$new = $visit( $content['value'], $meta );
				if ( null !== $new ) {
					$value['value']['content']['value'] = $new;
				}
			}
		}
		return $value;
	}

	/** @param array<string, string> $meta */
	private function walk_dynamic( string $tag, callable $visit, array $meta ): string {
		$out = preg_replace_callback(
			self::TAG_RE,
			static function ( array $m ) use ( $visit, $meta ): string {
				$settings = json_decode( urldecode( $m[3] ), true );
				if ( ! is_array( $settings ) ) {
					return $m[0];
				}
				$changed = false;
				foreach ( self::DYNAMIC_TEXT_KEYS as $k ) {
					if ( isset( $settings[ $k ] ) && is_string( $settings[ $k ] ) && '' !== trim( $settings[ $k ] ) ) {
						$new = $visit( $settings[ $k ], array( 'setting' => $meta['setting'] . '.' . $k ) + $meta );
						if ( null !== $new && $new !== $settings[ $k ] ) {
							$settings[ $k ] = $new;
							$changed        = true;
						}
					}
				}
				if ( ! $changed ) {
					return $m[0];
				}
				$json = json_encode( $settings, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
				return false === $json ? $m[0] : sprintf( '[elementor-tag id="%s" name="%s" settings="%s"]', $m[1], $m[2], urlencode( $json ) );
			},
			$tag
		);
		return null === $out ? $tag : $out;
	}
}
