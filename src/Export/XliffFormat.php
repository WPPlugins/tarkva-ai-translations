<?php

namespace TarkvaAit\Export;

use TarkvaAit\Pipeline\Placeholders;
use TarkvaAit\Store\Text;

defined( 'ABSPATH' ) || exit;

final class XliffFormat implements ExportFormat {

	public const NS_20 = 'urn:oasis:names:tc:xliff:document:2.0';

	private const STATES = array(
		Unit::UNTRANSLATED => 'initial',
		'machine'          => 'translated',
		'imported'         => 'translated',
		'needs_review'     => 'translated',
		'human'            => 'reviewed',
		'locked'           => 'final',
	);

	public function id(): string {
		return 'xliff';
	}

	public function label(): string {
		return 'XLIFF 2.0';
	}

	public function extension(): string {
		return 'xlf';
	}

	public function mime(): string {
		return 'application/xliff+xml';
	}

	public function begin( callable $out, array $meta ): void {
		$src   = (string) ( $meta['source_hreflang'] ?? $meta['source_language'] ?? '' );
		$trg   = (string) ( $meta['target_hreflang'] ?? $meta['target_language'] ?? '' );
		$notes = '';
		foreach ( array( 'generator', 'exported_at', 'source_language', 'target_language' ) as $k ) {
			if ( isset( $meta[ $k ] ) && is_scalar( $meta[ $k ] ) ) {
				$notes .= '<note category="tarkva-ait-' . str_replace( '_', '-', $k ) . '">' . self::esc( (string) $meta[ $k ] ) . '</note>';
			}
		}
		if ( isset( $meta['filters'] ) && is_array( $meta['filters'] ) ) {
			$notes .= '<note category="tarkva-ait-filters">' . self::esc( (string) wp_json_encode( $meta['filters'] ) ) . '</note>';
		}
		$out(
			'<?xml version="1.0" encoding="UTF-8"?>' . "\n"
			. '<xliff xmlns="' . self::NS_20 . '" version="2.0" srcLang="' . self::esc( self::bcp47( $src ) ) . '" trgLang="' . self::esc( self::bcp47( $trg ) ) . '">' . "\n"
			. ' <file id="f1" original="' . self::esc( (string) ( $meta['site'] ?? '' ) ) . '">' . "\n"
			. ( '' !== $notes ? '  <notes>' . $notes . "</notes>\n" : '' )
		);
	}

	public function unit( callable $out, Unit $unit ): void {
		$format = Unit::format_id( $unit->format ) ?: \TarkvaAit\Store\Text::FORMAT_PLAIN;
		$data   = array();
		if ( '' !== $unit->translation ) {
			$a      = InlineCodes::align( $unit->source, $unit->translation, $format, false );
			$source = self::inline( $a['source'], $a['source_map'], $a['source_map'], $data );
			$target = self::inline( $a['translation'], $a['translation_map'], $a['source_map'], $data );
		} else {
			$p      = Placeholders::protect( $unit->source, $format );
			$source = self::inline( Placeholders::normalize( $p['text'] ), $p['map'], $p['map'], $data );
			$target = null;
		}

		$notes = '<note category="tarkva-ait-format">' . self::esc( $unit->format ) . '</note><note category="tarkva-ait-status">' . self::esc( $unit->status ) . '</note>';
		if ( $unit->form > 0 ) {
			$notes .= '<note category="tarkva-ait-form">' . $unit->form . '</note>';
		}
		foreach ( $unit->context as $c ) {
			$notes .= '<note category="location">' . self::esc( $c ) . '</note>';
		}
		$orig = '';
		foreach ( $data as $id => $markup ) {
			$orig .= '<data id="' . self::esc( $id ) . '">' . self::esc( $markup ) . '</data>';
		}
		$state = self::STATES[ $unit->status ] ?? ( null === $target ? 'initial' : 'translated' );
		$sub   = isset( self::STATES[ $unit->status ] ) ? ' subState="tarkva-ait:' . self::esc( $unit->status ) . '"' : '';

		$out(
			'  <unit id="' . self::esc( $unit->key() ) . '">'
			. '<notes>' . $notes . '</notes>'
			. ( '' !== $orig ? '<originalData>' . $orig . '</originalData>' : '' )
			. '<segment state="' . $state . '"' . $sub . '>'
			. '<source>' . $source . '</source>'
			. ( null !== $target ? '<target>' . $target . '</target>' : '' )
			. "</segment></unit>\n"
		);
	}

	public function end( callable $out ): void {
		$out( " </file>\n</xliff>\n" );
	}

	public function accepts( string $extension, string $head ): bool {
		if ( in_array( $extension, array( 'xlf', 'xliff', 'xlif' ), true ) ) {
			return true;
		}
		return in_array( $extension, array( 'xml', '' ), true ) && str_contains( $head, '<xliff' );
	}

	public function read( string $path ): \Generator {
		if ( ! class_exists( \XMLReader::class ) || ! class_exists( \DOMDocument::class ) ) {
			throw new \RuntimeException( 'Reading XLIFF needs the PHP xmlreader and dom extensions.' );
		}
		$r = new \XMLReader();
		if ( ! $r->open( $path, 'UTF-8', LIBXML_NONET | LIBXML_COMPACT ) ) {
			throw new \RuntimeException( 'Cannot open the XLIFF file.' );
		}
		$version  = '';
		$src      = '';
		$trg      = '';
		$internal = libxml_use_internal_errors( true );
		libxml_clear_errors();
		try {
			while ( $r->read() ) {
				if ( \XMLReader::ELEMENT !== $r->nodeType ) {
					continue;
				}
				$name = $r->localName;
				if ( 'xliff' === $name ) {
					$version = (string) $r->getAttribute( 'version' );
					$version = '' !== $version ? $version : ( self::NS_20 === $r->namespaceURI ? '2.0' : '1.2' );
					$src     = (string) $r->getAttribute( 'srcLang' );
					$trg     = (string) $r->getAttribute( 'trgLang' );
					continue;
				}
				if ( '' === $version ) {
					throw new \RuntimeException( 'Not an XLIFF file (root element is not <xliff>).' );
				}
				if ( 'file' === $name && str_starts_with( $version, '1.' ) ) {
					$src = (string) $r->getAttribute( 'source-language' ) ?: $src;
					$trg = (string) $r->getAttribute( 'target-language' ) ?: $trg;
					continue;
				}
				$is_v2 = 'unit' === $name && ! str_starts_with( $version, '1.' );
				$is_v1 = 'trans-unit' === $name && str_starts_with( $version, '1.' );
				if ( ! $is_v2 && ! $is_v1 ) {
					continue;
				}
				$node = @$r->expand(); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a truncated unit warns here; libxml's error list below turns it into an exception
				if ( $node instanceof \DOMElement ) {
					yield $is_v2 ? self::unit_v2( $node, $src, $trg ) : self::unit_v1( $node, $src, $trg );
				}
			}
			foreach ( libxml_get_errors() as $err ) {
				if ( $err->level >= LIBXML_ERR_ERROR ) {
					throw new \RuntimeException( esc_html( sprintf( 'XLIFF parse error on line %d: %s', $err->line, trim( $err->message ) ) ) );
				}
			}
			if ( '' === $version ) {
				throw new \RuntimeException( 'Not an XLIFF file.' );
			}
		} finally {
			$r->close();
			libxml_clear_errors();
			libxml_use_internal_errors( $internal );
		}
	}

	private static function unit_v2( \DOMElement $u, string $src, string $trg ): Unit {
		[ $id, $form ] = Unit::parse_key( (string) $u->getAttribute( 'id' ) );
		$data          = array();
		$notes         = array();
		$source        = '';
		$target        = '';
		$complete      = true;
		foreach ( self::children( $u ) as $child ) {
			if ( 'originalData' === $child->localName ) {
				foreach ( self::children( $child, 'data' ) as $d ) {
					$data[ (string) $d->getAttribute( 'id' ) ] = self::render_v2( $d, array() );
				}
			}
		}
		foreach ( self::children( $u ) as $child ) {
			if ( 'notes' === $child->localName ) {
				foreach ( self::children( $child, 'note' ) as $n ) {
					$notes[] = array( (string) $n->getAttribute( 'category' ), (string) $n->textContent );
				}
				continue;
			}
			if ( 'segment' !== $child->localName && 'ignorable' !== $child->localName ) {
				continue;
			}
			$s = self::children( $child, 'source' );
			$t = self::children( $child, 'target' );
			$s_text  = $s ? self::render_v2( $s[0], $data ) : '';
			$source .= $s_text;
			if ( $t ) {
				$target .= self::render_v2( $t[0], $data );
			} elseif ( 'ignorable' === $child->localName ) {
				$target .= $s_text;
			} else {
				$complete = false;
			}
		}
		$meta = self::notes_meta( $notes );
		return new Unit(
			$id,
			$meta['form'] ?? $form,
			$meta['format'] ?? '',
			$complete && '' !== trim( $target ) ? 'human' : Unit::UNTRANSLATED,
			$source,
			$complete ? $target : '',
			$meta['location'] ?? array(),
			$src,
			$trg
		);
	}

	private static function unit_v1( \DOMElement $u, string $src, string $trg ): Unit {
		[ $id, $form ] = Unit::parse_key( (string) $u->getAttribute( 'id' ) );
		$source        = '';
		$target        = '';
		$notes         = array();
		foreach ( self::children( $u ) as $child ) {
			switch ( $child->localName ) {
				case 'source':
					$source = self::render_v1( $child );
					break;
				case 'target':
					$target = self::render_v1( $child );
					break;
				case 'note':
					$notes[] = array( (string) $child->getAttribute( 'from' ), (string) $child->textContent );
					break;
			}
		}
		$meta = self::notes_meta( $notes );
		return new Unit(
			$id,
			$meta['form'] ?? $form,
			$meta['format'] ?? '',
			'' !== trim( $target ) ? 'human' : Unit::UNTRANSLATED,
			$source,
			$target,
			$meta['location'] ?? array(),
			$src,
			$trg
		);
	}

	/**
	 * @param array<int, array{0: string, 1: string}> $notes
	 * @return array{format?: string, form?: int, location?: string[]}
	 */
	private static function notes_meta( array $notes ): array {
		$meta = array();
		foreach ( $notes as [ $cat, $text ] ) {
			if ( 'tarkva-ait-format' === $cat ) {
				$meta['format'] = strtolower( trim( $text ) );
			} elseif ( 'tarkva-ait-form' === $cat ) {
				$meta['form'] = (int) $text;
			} elseif ( 'location' === $cat ) {
				$meta['location'][] = $text;
			}
		}
		return $meta;
	}

	/** @param array<string, string> $data */
	private static function render_v2( \DOMNode $el, array $data ): string {
		$out = '';
		foreach ( $el->childNodes as $n ) {
			if ( XML_TEXT_NODE === $n->nodeType || XML_CDATA_SECTION_NODE === $n->nodeType ) {
				$out .= (string) $n->nodeValue;
				continue;
			}
			if ( ! $n instanceof \DOMElement ) {
				continue;
			}
			$out .= match ( $n->localName ) {
				'pc'        => ( $data[ $n->getAttribute( 'dataRefStart' ) ] ?? '' ) . self::render_v2( $n, $data ) . ( $data[ $n->getAttribute( 'dataRefEnd' ) ] ?? '' ),
				'ph', 'sc', 'ec' => $data[ $n->getAttribute( 'dataRef' ) ] ?? '',
				'cp'        => Text::chr( (int) hexdec( $n->getAttribute( 'hex' ) ) ),
				default     => self::render_v2( $n, $data ),
			};
		}
		return $out;
	}

	private static function render_v1( \DOMNode $el ): string {
		$out = '';
		foreach ( $el->childNodes as $n ) {
			if ( XML_TEXT_NODE === $n->nodeType || XML_CDATA_SECTION_NODE === $n->nodeType ) {
				$out .= (string) $n->nodeValue;
				continue;
			}
			if ( ! $n instanceof \DOMElement ) {
				continue;
			}
			$out .= match ( $n->localName ) {
				'bpt', 'ept', 'ph', 'it' => (string) $n->textContent,
				'x', 'bx', 'ex'          => '',
				default                  => self::render_v1( $n ),
			};
		}
		return $out;
	}

	/** @return \DOMElement[] */
	private static function children( \DOMNode $el, ?string $name = null ): array {
		$out = array();
		foreach ( $el->childNodes as $n ) {
			if ( $n instanceof \DOMElement && ( null === $name || $n->localName === $name ) ) {
				$out[] = $n;
			}
		}
		return $out;
	}

	/**
	 * @param array<string, string> $map
	 * @param array<string, string> $source_map
	 * @param array<string, string> $data
	 */
	private static function inline( string $protected, array $map, array $source_map, array &$data ): string {
		$ref   = static function ( string $token, string $id ) use ( $map, $source_map, &$data ): string {
			$markup = $map[ $token ] ?? '';
			$key    = ( isset( $source_map[ $token ] ) && $source_map[ $token ] === $markup ? 'd' : 't' ) . $id;
			$data[ $key ] = $markup;
			return $key;
		};
		$parts = preg_split( '~(</?g\d+>|<x\d+/>)~', $protected, -1, PREG_SPLIT_DELIM_CAPTURE ) ?: array();
		$out   = '';
		foreach ( $parts as $i => $part ) {
			if ( 0 === $i % 2 ) {
				$out .= self::esc( $part );
				continue;
			}
			preg_match( '~^<(/?)([gx])(\d+)/?>$~', $part, $m );
			$n = $m[3];
			if ( 'x' === $m[2] ) {
				$out .= '<ph id="' . $n . '" dataRef="' . $ref( $part, $n ) . '"/>';
			} elseif ( '' === $m[1] ) {
				$out .= '<pc id="' . $n . '" dataRefStart="' . $ref( $part, $n ) . '" dataRefEnd="' . $ref( '</g' . $n . '>', $n . 'e' ) . '">';
			} else {
				$out .= '</pc>';
			}
		}
		return $out;
	}

	private static function esc( string $s ): string {
		$s = (string) preg_replace( '/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $s );
		return htmlspecialchars( $s, ENT_QUOTES | ENT_XML1 | ENT_SUBSTITUTE, 'UTF-8' );
	}

	public static function bcp47( string $code ): string {
		return str_replace( '_', '-', $code );
	}
}
