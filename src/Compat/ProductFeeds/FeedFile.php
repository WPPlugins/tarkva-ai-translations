<?php

namespace TarkvaAit\Compat\ProductFeeds;

defined( 'ABSPATH' ) || exit;

final class FeedFile {
	private const FIXED_WORDS = '/(?:^|_)(?:id|itemid|productid|sku|mpn|model|gtin\d*|ean\d*|upc|isbn|price|pricing|cost|currency|vat|vatrate|tax|image|img|imgurl|imageurl|picture|photo|thumbnail|stock|stockstatus|status|availability|condition|language|lang|locale|weight|length|width|height|brand|manufacturer|date|shipping|identifier|quantity|qty)(?:_|$)/';

	private const TEXT_FIELD = '/_(?:text|alt|caption|title)$/';

	private const RECORD = '/^(?:item|entry|product|offer|shopitem|post|record|row)$/i';

	private const FIXED = array(
		'id', 'item_group_id', 'sku', 'mpn', 'gtin', 'ean', 'upc', 'isbn', 'identifier_exists', 'brand', 'manufacturer',
		'price', 'sale_price', 'regular_price', 'sale_price_effective_date', 'unit_pricing_measure', 'unit_pricing_base_measure', 'currency',
		'availability', 'availability_date', 'expiration_date', 'condition', 'adult', 'gender', 'age_group', 'size_type', 'size_system',
		'multipack', 'is_bundle', 'google_product_category', 'fb_product_category',
		'shipping', 'shipping_weight', 'shipping_length', 'shipping_width', 'shipping_height', 'shipping_label', 'shipping_country', 'shipping_region', 'shipping_service', 'shipping_price',
		'image', 'image_link', 'image_url', 'additional_image_link', 'lifestyle_image_link', 'thumbnail',
	);

	public static function name( string $field ): string {
		$field = trim( $field );
		$colon = strrpos( $field, ':' );
		$field = false === $colon ? $field : substr( $field, $colon + 1 );
		return strtolower( (string) preg_replace( array( '/([a-z])([A-Z])/', '/[\s-]+/' ), array( '$1_$2', '_' ), $field ) );
	}

	public static function is_fixed( string $field ): bool {
		$name = self::name( $field );
		return in_array( $name, self::FIXED, true ) || ( ! preg_match( self::TEXT_FIELD, $name ) && 1 === preg_match( self::FIXED_WORDS, $name ) );
	}

	public static function is_language( string $field ): bool {
		return in_array( self::name( $field ), array( 'language', 'lang', 'locale' ), true );
	}

	public static function is_category( string $field ): bool {
		return 1 === preg_match( '/categor|^product_type$|^type$/', self::name( $field ) );
	}

	public static function plain( string $text ): string {
		$text = html_entity_decode( (string) preg_replace( '/<[^>]*>/', ' ', $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		return trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
	}

	public static function key( string $text ): string {
		return (string) preg_replace( '/[^\p{L}\p{N}]+/u', '', mb_strtolower( self::plain( $text ) ) );
	}

	public static function shortened( string $value, string $original, string $translation ): ?string {
		$start = self::key( rtrim( $value, " .…" ) );
		if ( mb_strlen( $start ) < 20 || ! str_starts_with( self::key( $original ), $start ) ) {
			return null;
		}
		return trim( mb_substr( self::plain( $translation ), 0, mb_strlen( $value ) ) );
	}

	/** @param callable(list<array{0: string, 1: string}>): array<int, string> $item */
	public static function translate( string $text, callable $item ): string {
		return str_starts_with( ltrim( $text, "\xEF\xBB\xBF \t\r\n" ), '<' ) ? self::xml( $text, $item ) : self::table( $text, $item );
	}

	public static function record_tag( string $xml ): string {
		if ( preg_match( '/<html[\s>]|<!doctype\s+html/i', substr( $xml, 0, 1000 ) ) ) {
			return '';
		}
		$sample = (string) preg_replace( '#<!\[CDATA\[.*?\]\]>|<!--.*?-->|<\?.*?\?>#s', '', substr( $xml, 0, 2000000 ) );
		preg_match_all( '#<(/?)([\w:.-]+)(?:\s[^<>]*?)?(/?)>#', $sample, $tags, PREG_SET_ORDER );
		$depth = 0;
		$stack = array();
		$found = array();
		foreach ( $tags as [ , $close, $name, $single ] ) {
			if ( '/' === $close ) {
				$depth = max( 0, $depth - 1 );
				continue;
			}
			$found[ $depth ][ $name ]['n'] = ( $found[ $depth ][ $name ]['n'] ?? 0 ) + 1;
			if ( $depth > 0 ) {
				$found[ $depth - 1 ][ $stack[ $depth - 1 ] ]['parent'] = true;
			}
			if ( '/' !== $single ) {
				$stack[ $depth ] = $name;
				++$depth;
			}
		}
		ksort( $found );
		foreach ( $found as $names ) {
			foreach ( $names as $name => $tag ) {
				if ( ! empty( $tag['parent'] ) && preg_match( self::RECORD, (string) $name ) ) {
					return (string) $name;
				}
			}
			$groups = array_filter( $names, static fn( array $t ): bool => $t['n'] > 1 && ! empty( $t['parent'] ) );
			if ( $groups ) {
				arsort( $groups );
				return (string) array_key_first( $groups );
			}
		}
		return '';
	}

	/** @param callable(list<array{0: string, 1: string}>): array<int, string> $item */
	public static function xml( string $xml, callable $item ): string {
		$tag = preg_quote( self::record_tag( $xml ), '#' );
		if ( '' === $tag ) {
			return $xml;
		}
		$leaf = '#(<([\w:.-]+)(?:\s[^>]*)?>)(\s*)(?:<!\[CDATA\[(.*?)\]\]>|([^<]*?))(\s*)(</\2>)#s';
		return (string) preg_replace_callback(
			'#<' . $tag . '(?:\s[^>]*)?>.*?</' . $tag . '>#s',
			static function ( array $m ) use ( $leaf, $item ): string {
				if ( ! preg_match_all( $leaf, $m[0], $found, PREG_SET_ORDER ) ) {
					return $m[0];
				}
				$fields = array();
				foreach ( $found as $f ) {
					$cdata    = str_contains( $f[0], '<![CDATA[' );
					$fields[] = array( $f[2], $cdata ? $f[4] : html_entity_decode( $f[5], ENT_QUOTES | ENT_XML1, 'UTF-8' ) );
				}
				$new = $item( $fields );
				if ( ! $new ) {
					return $m[0];
				}
				$i = -1;
				return (string) preg_replace_callback(
					$leaf,
					static function ( array $f ) use ( &$i, $new ): string {
						++$i;
						if ( ! isset( $new[ $i ] ) ) {
							return $f[0];
						}
						$body = str_contains( $f[0], '<![CDATA[' ) ? '<![CDATA[' . str_replace( ']]>', ']]]]><![CDATA[>', $new[ $i ] ) . ']]>' : esc_xml( $new[ $i ] );
						return $f[1] . $f[3] . $body . $f[6] . $f[7];
					},
					$m[0]
				);
			},
			$xml
		);
	}

	/** @param callable(list<array{0: string, 1: string}>): array<int, string> $item */
	public static function table( string $text, callable $item ): string {
		$first     = strtok( $text, "\r\n" );
		$delimiter = ',';
		$most      = 0;
		foreach ( array( ',', "\t", ';', '|' ) as $candidate ) {
			$count = substr_count( (string) $first, $candidate );
			if ( $count > $most ) {
				$most      = $count;
				$delimiter = $candidate;
			}
		}
		// phpcs:disable WordPress.WP.AlternativeFunctions -- streams in memory, for PHP's CSV parser
		$in  = fopen( 'php://temp', 'r+' );
		$out = fopen( 'php://temp', 'r+' );
		if ( ! $in || ! $out ) {
			return $text;
		}
		fwrite( $in, $text );
		rewind( $in );
		$head = fgetcsv( $in, 0, $delimiter, '"', '\\' );
		if ( ! is_array( $head ) ) {
			return $text;
		}
		fputcsv( $out, $head, $delimiter, '"', '\\', "\n" );
		$names = array_map( static fn( mixed $h ): string => (string) preg_replace( '/^\xEF\xBB\xBF/', '', (string) $h ), $head );
		while ( false !== ( $row = fgetcsv( $in, 0, $delimiter, '"', '\\' ) ) ) {
			$fields = array();
			foreach ( $row as $i => $value ) {
				$fields[] = array( $names[ $i ] ?? '', (string) $value );
			}
			fputcsv( $out, array_replace( $row, $item( $fields ) ), $delimiter, '"', '\\', "\n" );
		}
		rewind( $out );
		$result = (string) stream_get_contents( $out );
		fclose( $in );
		fclose( $out );
		// phpcs:enable
		return $result;
	}
}
