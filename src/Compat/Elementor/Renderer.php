<?php

namespace TarkvaAit\Compat\Elementor;

use TarkvaAit\Language\Language;
use TarkvaAit\Language\Registry;
use TarkvaAit\Store\Text;
use TarkvaAit\Store\TextStore;
use TarkvaAit\Routing\LinkTranslator;
use TarkvaAit\Routing\UrlRules;

defined( 'ABSPATH' ) || exit;

final class Renderer {

	public function __construct(
		private readonly Registry $registry,
		private readonly TextStore $store,
		private readonly FieldMap $fields,
		private readonly LinkTranslator $links,
	) {}

	public function translate( array $data, Language $lang ): array {
		$source = $this->registry->source();
		if ( ! $source || $lang->is_source() || ! $data ) {
			return $data;
		}
		$walker = new DataWalker( $this->fields->get() );

		$texts = array();
		$walker->walk(
			$data,
			static function ( string $text, array $meta ) use ( &$texts ): ?string {
				if ( DataWalker::KIND_LINK !== $meta['kind'] && ! DataWalker::is_skippable( $text, $meta['kind'] ) ) {
					$texts[ DataWalker::format_for( $meta['kind'], $text ) ][] = $text;
				}
				return null;
			}
		);
		$found = array();
		foreach ( $texts as $format => $list ) {
			$found[ $format ] = $this->store->translations_by_text( array_values( array_unique( $list ) ), (int) $format, $source->id, $lang->id, true );
		}

		return $walker->walk(
			$data,
			function ( string $text, array $meta ) use ( $found, $lang ): ?string {
				if ( DataWalker::KIND_LINK === $meta['kind'] ) {
					$link = $this->links->translate( $text, $lang );
					return null === $link ? null : esc_url_raw( $link );
				}
				$format     = DataWalker::format_for( $meta['kind'], $text );
				$translated = DataWalker::is_skippable( $text, $meta['kind'] ) ? null : ( $found[ $format ][ Text::normalize( $text, $format ) ] ?? null );
				$out        = null === $translated ? $text : self::keep_whitespace( $text, \TarkvaAit\Store\Kses::html( $translated, $text ) );
				if ( Text::FORMAT_HTML === $format ) {
					$out = UrlRules::rewrite_hrefs( $out, fn( string $url ): ?string => $this->links->translate( $url, $lang ) );
				}
				return $out === $text ? null : $out;
			}
		);
	}

	private static function keep_whitespace( string $source, string $translated ): string {
		preg_match( '/^\s*/u', $source, $lead );
		preg_match( '/\s*$/u', $source, $trail );
		return ( $lead[0] ?? '' ) . trim( $translated ) . ( $trail[0] ?? '' );
	}
}
