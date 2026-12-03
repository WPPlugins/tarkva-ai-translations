<?php

namespace TarkvaAit\Export;

use TarkvaAit\Store\Status;
use TarkvaAit\Store\Text;

defined( 'ABSPATH' ) || exit;

final class Unit {
	public const UNTRANSLATED = 'untranslated';

	public const STATUSES = array(
		'machine'      => Status::MACHINE,
		'human'        => Status::HUMAN,
		'locked'       => Status::LOCKED,
		'imported'     => Status::IMPORTED,
		'needs_review' => Status::REVIEW,
	);

	public const FORMATS = array(
		'plain'  => Text::FORMAT_PLAIN,
		'html'   => Text::FORMAT_HTML,
		'printf' => Text::FORMAT_PRINTF,
		'json'   => Text::FORMAT_JSON,
	);

	/**
	 * @param string $id
	 * @param int $form
	 * @param string $format
	 * @param string $status
	 * @param string $source
	 * @param string $translation
	 * @param string[] $context
	 * @param string $source_lang
	 * @param string $target_lang
	 */
	public function __construct(
		public readonly string $id,
		public readonly int $form,
		public readonly string $format,
		public readonly string $status,
		public readonly string $source,
		public readonly string $translation,
		public readonly array $context = array(),
		public readonly string $source_lang = '',
		public readonly string $target_lang = '',
	) {}

	public static function status_name( ?int $status ): string {
		if ( null === $status ) {
			return self::UNTRANSLATED;
		}
		$name = array_search( $status, self::STATUSES, true );
		return false === $name ? (string) $status : (string) $name;
	}

	public static function format_name( int $format ): string {
		$name = array_search( $format, self::FORMATS, true );
		return false === $name ? 'plain' : (string) $name;
	}

	public static function format_id( string $name ): int {
		return self::FORMATS[ strtolower( trim( $name ) ) ] ?? 0;
	}

	public static function normalize_status( string $name ): string {
		$name = str_replace( array( '-', ' ' ), '_', strtolower( trim( $name ) ) );
		return match ( $name ) {
			'review', 'needsreview' => 'needs_review',
			'new', 'none', 'empty'  => self::UNTRANSLATED,
			default                 => $name,
		};
	}

	public function key(): string {
		return $this->form > 0 ? $this->id . '.' . $this->form : $this->id;
	}

	/** @return array{0: string, 1: int} */
	public static function parse_key( string $key ): array {
		if ( preg_match( '/^([0-9a-f]{32})\.(\d{1,2})$/i', trim( $key ), $m ) ) {
			return array( strtolower( $m[1] ), (int) $m[2] );
		}
		return array( strtolower( trim( $key ) ), 0 );
	}

	public function with_translation( string $translation ): self {
		return new self( $this->id, $this->form, $this->format, $this->status, $this->source, $translation, $this->context, $this->source_lang, $this->target_lang );
	}
}
