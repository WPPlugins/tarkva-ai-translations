<?php

namespace TarkvaAit\Html;

use TarkvaAit\Gettext\VisibleText;

defined( 'ABSPATH' ) || exit;

final class PageText {
	private const INLINE = array( 'a', 'abbr', 'b', 'bdi', 'bdo', 'big', 'cite', 'data', 'del', 'dfn', 'em', 'font', 'i', 'img', 'ins', 'mark', 'q', 's', 'small', 'span', 'strong', 'sub', 'sup', 'time', 'tt', 'u', 'wbr' );

	private const VOID = array( 'area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'param', 'source', 'track', 'wbr' );

	private const SKIP = array( 'head', 'script', 'style', 'noscript', 'template', 'textarea', 'svg', 'math', 'code', 'pre', 'kbd', 'samp', 'var', 'iframe', 'object', 'canvas', 'datalist', 'xmp', 'title', 'select' );

	public const SKIP_CLASSES = array( 'notranslate', 'material-icons', 'material-icons-outlined', 'material-icons-round', 'material-icons-sharp', 'material-symbols-outlined', 'material-symbols-rounded', 'material-symbols-sharp', 'comment-content', 'comment-author', 'comment-metadata', 'wp-block-comment-content', 'wp-block-comment-author-name', 'wp-block-comment-date' );

	public const SKIP_IDS = array( 'wpadminbar' );

	private const MAX_UNIT = 4000;

	private ?string $skip_class_re;

	private ?string $skip_id_re;

	private ?string $rule_re = null;

	/** @var array<string, true> */
	private array $rule_tags = array();

	/** @var list<array{0: string, 1: string}> */
	private array $open = array();

	/** @var list<array{0: int, 1: int}> */
	private array $regions = array();

	private bool $listed = false;

	/** @var array<string, true>|null */
	private static ?array $inline = null;

	/** @var array<string, true>|null */
	private static ?array $void = null;

	/** @var array<string, true>|null */
	private static ?array $skip_tags = null;

	/** @var list<array<string, mixed>> */
	private array $units = array();

	/** @var list<array{0: string, 1: string, 2: string, 3: int}> */
	private array $run = array();

	/**
	 * @param string[] $skip_classes
	 * @param string[] $skip_ids
	 * @param list<list<array<string, mixed>>> $rules
	 */
	private function __construct( private readonly string $html, array $skip_classes, array $skip_ids, private readonly bool $alt = true, private readonly array $rules = array() ) {
		self::$inline    ??= array_fill_keys( self::INLINE, true );
		self::$void      ??= array_fill_keys( self::VOID, true );
		self::$skip_tags ??= array_fill_keys( self::SKIP, true );
		$names               = static fn( array $list ): string => implode( '|', array_map( static fn( $c ) => preg_quote( strtolower( (string) $c ), '/' ), array_filter( $list ) ) );
		$this->skip_class_re = $skip_classes ? '/\sclass\s*=\s*(?:"[^"]*?|\'[^\']*?|)(?<![\w-])(?:' . $names( $skip_classes ) . ')(?![\w-])/i' : null;
		$this->skip_id_re    = $skip_ids ? '/\sid\s*=\s*["\']?(?:' . $names( $skip_ids ) . ')["\'\s>]/i' : null;
		$needles             = array();
		foreach ( $rules as $steps ) {
			$last   = $steps[ count( $steps ) - 1 ];
			$needle = '' !== $last['id'] ? $last['id'] : ( $last['classes'][0] ?? ( $last['attrs'][0][0] ?? '' ) );
			if ( '' === $needle ) {
				$this->rule_tags[ '' === $last['tag'] ? '*' : $last['tag'] ] = true;
			} else {
				$needles[] = preg_quote( (string) $needle, '/' );
			}
		}
		$this->rule_re = $needles ? '/' . implode( '|', $needles ) . '/i' : null;
	}

	/**
	 * @param string[] $skip_classes
	 * @param string[] $skip_ids
	 * @param bool $alt
	 * @return list<array<string, mixed>>
	 */
	public static function units( string $html, array $skip_classes = self::SKIP_CLASSES, array $skip_ids = self::SKIP_IDS, bool $alt = true, array $rules = array() ): array {
		$self = new self( $html, $skip_classes, $skip_ids, $alt, $rules );
		$self->scan();
		return $self->units;
	}

	/**
	 * @param string[] $classes
	 * @param string[] $ids
	 * @param list<list<array<string, mixed>>> $rules
	 * @return list<array{0: int, 1: int}>
	 */
	public static function regions( string $html, array $classes, array $ids, array $rules ): array {
		$self = new self( $html, $classes, $ids, true, $rules );
		$self->scan();
		return $self->regions;
	}

	/** @param list<array<int, mixed>> $nodes */
	public static function signature( array $nodes ): string {
		return implode( "\x1f", array_map( static fn( array $n ): string => (string) $n[3], $nodes ) );
	}

	/** @return array<string, string> */
	public static function originals( string $original, string $translation ): array {
		$source = self::units( $original, array(), array() );
		$target = self::units( $translation, array(), array() );
		if ( count( $source ) !== count( $target ) ) {
			return array();
		}
		$out = array();
		foreach ( $target as $i => $unit ) {
			$out[ self::signature( $unit['nodes'] ) ] = (string) $source[ $i ]['key'];
		}
		$inner = '#<([a-z][a-z0-9]*)\b[^>]*>([^<]+)</\1>#i';
		if ( preg_match_all( $inner, $original, $from, PREG_SET_ORDER ) && preg_match_all( $inner, $translation, $to, PREG_SET_ORDER ) && count( $from ) === count( $to ) ) {
			foreach ( $to as $i => $m ) {
				if ( 0 === strcasecmp( $m[1], $from[ $i ][1] ) ) {
					$out[ self::fold_key( $m[2] ) ] ??= html_entity_decode( $from[ $i ][2], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
				}
			}
		}
		return $out;
	}

	/** @return array<string, true> */
	public static function keys( string $html ): array {
		$out = array();
		foreach ( self::units( $html ) as $u ) {
			$out[ self::fold_key( (string) $u['key'] ) ] = true;
			foreach ( $u['nodes'] as $n ) {
				$out[ $n[3] ] = true;
			}
		}
		return $out;
	}

	public static function fold_key( string $key ): string {
		if ( ! preg_match( '/[^\x20-\x25\x27-\x7e]/', $key ) ) {
			return trim( (string) preg_replace( '/ {2,}/', ' ', $key ) );
		}
		return trim( (string) preg_replace( '/\s+/u', ' ', VisibleText::fold( $key ) ) );
	}

	/** @return string[] */
	public static function pieces( string $text ): array {
		$out = array();
		foreach ( preg_split( '/<[^>]*>|\n/', $text ) ?: array() as $p ) {
			$p = self::fold_key( $p );
			if ( '' !== $p && preg_match( '/\p{L}/u', $p ) ) {
				$out[] = $p;
			}
		}
		return $out;
	}

	/** @param list<array{0: string, 1: string, 2: int}> $tags */
	public static function restore( string $translation, array $tags ): ?string {
		$by_name = array();
		foreach ( $tags as [ $name, $raw ] ) {
			$by_name[ $name ][] = $raw;
		}
		$foreign = false;
		$out     = (string) preg_replace_callback(
			'#<(/?)([a-zA-Z][a-zA-Z0-9:-]*)[^>]*>#',
			static function ( array $m ) use ( &$by_name, &$foreign ): string {
				$name = strtolower( $m[2] );
				if ( ! isset( $by_name[ $name ] ) ) {
					$foreign = true;
					return '';
				}
				if ( '/' === $m[1] ) {
					return '</' . $name . '>';
				}
				return $by_name[ $name ] ? (string) array_shift( $by_name[ $name ] ) : '<' . $name . '>';
			},
			$translation
		);
		return $foreign ? null : $out;
	}

	private function scan(): void {
		$html = $this->html;
		$end  = strlen( $html );
		$pos  = 0;
		if ( preg_match( '/<body\b[^>]*+>/i', $html, $m, PREG_OFFSET_CAPTURE ) ) {
			$pos   = (int) $m[0][1] + strlen( $m[0][0] );
			$close = strripos( $html, '</body' );
			$end   = false !== $close && $close > $pos ? $close : $end;
			if ( $this->rules ) {
				$this->open[] = array( 'html', preg_match( '/<html\b([^>]*+)>/i', $html, $root ) ? $root[1] : '' );
				$body         = substr( $m[0][0], 5, -1 );
				if ( $this->kept_by_rule( 'body', $body ) ) {
					return;
				}
				$this->open[] = array( 'body', $body );
			}
		}
		$work = (string) preg_replace_callback(
			'#<!--(?:[^-]++|-(?!->))*+(?:-->)?|(<(script|style|textarea|xmp|title|noscript|template)\b[^>]*+>)((?:[^<]++|<(?!/\2\b))*+)#i',
			static fn( array $m ): string => isset( $m[3] ) ? $m[1] . str_repeat( ' ', strlen( $m[3] ) ) : str_repeat( ' ', strlen( $m[0] ) ),
			substr( $html, 0, $end )
		);
		$tags = preg_match_all( '/<\/?[a-zA-Z][^\s\/>]*+(?:[^>"\']++|"[^"]*+"|\'[^\']*+\')*+>/', $work, $all, PREG_OFFSET_CAPTURE, $pos ) ? $all[0] : array();
		$skip = null;
		$from_kept = -1;
		foreach ( $tags as [ $raw, $lt ] ) {
			if ( $lt > $pos && null === $skip ) {
				$this->add( 'text', '', substr( $work, $pos, $lt - $pos ), $pos );
			}
			$closing = '/' === $raw[1];
			$from    = $closing ? 2 : 1;
			$length  = strcspn( $raw, " \t\n\r\f/>", $from );
			$name    = strtolower( substr( $raw, $from, $length ) );
			$pos     = $lt + strlen( $raw );
			$void    = isset( self::$void[ $name ] ) || '/' === substr( rtrim( substr( $raw, 0, -1 ) ), -1 );
			if ( null !== $skip ) {
				if ( $name === $skip[0] && ! $void ) {
					$skip[1] += $closing ? -1 : 1;
					if ( 0 === $skip[1] ) {
						$skip = null;
						if ( $from_kept >= 0 ) {
							$this->regions[] = array( $from_kept, $pos );
							$from_kept       = -1;
						}
					}
				}
				continue;
			}
			if ( ! $closing ) {
				$this->listed = false;
				if ( isset( self::$skip_tags[ $name ] ) || $this->skipped( $name, $raw, substr( $raw, $from + $length, -1 ), $lt + $from + $length ) ) {
					$this->flush();
					if ( ! $void ) {
						$skip = array( $name, 1 );
					}
					$from_kept = $this->listed ? $lt : -1;
					if ( $this->listed && $void ) {
						$this->regions[] = array( $lt, $pos );
						$from_kept       = -1;
					}
					continue;
				}
			}
			if ( $this->rules && ! $void ) {
				$this->track( $name, $closing ? '' : substr( $raw, $from + $length, -1 ), $closing );
			}
			if ( isset( self::$inline[ $name ] ) ) {
				$this->add( $closing ? 'close' : ( $void ? 'void' : 'open' ), $name, $raw, $lt );
			} else {
				$this->flush();
			}
		}
		if ( $pos < $end && null === $skip ) {
			$this->add( 'text', '', substr( $work, $pos, $end - $pos ), $pos );
		}
		$this->flush();
	}

	/** @return array<string, array{0: string, 1: int, 2: int, 3: bool}> */
	public static function attributes( string $raw, int $offset ): array {
		if ( '' === trim( $raw ) || ! preg_match_all( '/([^\s=\/>"\']++)(?:\s*+=\s*+(?:"([^"]*+)"|\'([^\']*+)\'|([^\s>"\']++)))?/', $raw, $all, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
			return array();
		}
		$attrs = array();
		foreach ( $all as $a ) {
			$name = strtolower( (string) $a[1][0] );
			if ( isset( $attrs[ $name ] ) ) {
				continue;
			}
			$value = array( '', -1, 0, false );
			foreach ( array( 2 => true, 3 => true, 4 => false ) as $i => $quoted ) {
				if ( isset( $a[ $i ] ) && -1 !== $a[ $i ][1] ) {
					$value = array( html_entity_decode( (string) $a[ $i ][0], ENT_QUOTES | ENT_HTML5, 'UTF-8' ), $offset + (int) $a[ $i ][1], strlen( (string) $a[ $i ][0] ), $quoted );
					break;
				}
			}
			$attrs[ $name ] = $value;
		}
		return $attrs;
	}

	private function skipped( string $name, string $raw, string $attr_raw, int $attr_offset ): bool {
		if ( ( null !== $this->skip_class_re && preg_match( $this->skip_class_re, $raw ) ) || ( null !== $this->skip_id_re && preg_match( $this->skip_id_re, $raw ) ) ) {
			$this->listed = true;
			return true;
		}
		if ( $this->rules && $this->kept_by_rule( $name, $attr_raw ) ) {
			$this->listed = true;
			return true;
		}
		if ( 'option' !== $name && ! preg_match( '/\s(?:alt|title|placeholder|aria-label|aria-description|hidden|translate|data-no-translation|contenteditable|style)\b|\stype\s*=\s*["\']?(?:submit|button|reset)/i', $raw ) ) {
			return false;
		}
		$attrs = self::attributes( $attr_raw, $attr_offset );
		if ( isset( $attrs['hidden'] ) || isset( $attrs['data-no-translation'] ) || isset( $attrs['contenteditable'] ) ) {
			return true;
		}
		if ( 'no' === strtolower( trim( $attrs['translate'][0] ?? '' ) ) ) {
			return true;
		}
		if ( 'option' === $name && ! isset( $attrs['value'] ) ) {
			return true;
		}
		if ( isset( $attrs['style'] ) && preg_match( '/(?:^|;)\s*(?:display\s*:\s*none|visibility\s*:\s*hidden)/i', $attrs['style'][0] ) ) {
			return true;
		}
		$this->attribute_units( $name, $attrs );
		return false;
	}

	private function kept_by_rule( string $name, string $attr_raw ): bool {
		if ( ! isset( $this->rule_tags['*'] ) && ! isset( $this->rule_tags[ $name ] ) && ( null === $this->rule_re || ! preg_match( $this->rule_re, $attr_raw ) ) ) {
			return false;
		}
		$chain = array();
		foreach ( $this->open as [ $open, $raw ] ) {
			$chain[] = array( $open, self::attributes( $raw, 0 ) );
		}
		$chain[] = array( $name, self::attributes( $attr_raw, 0 ) );
		foreach ( $this->rules as $steps ) {
			if ( Selector::matches( $steps, $chain ) ) {
				return true;
			}
		}
		return false;
	}

	private function track( string $name, string $attr_raw, bool $closing ): void {
		if ( ! $closing ) {
			$this->open[] = array( $name, $attr_raw );
			return;
		}
		for ( $i = count( $this->open ) - 1; $i >= 0; $i-- ) {
			if ( $this->open[ $i ][0] === $name ) {
				array_splice( $this->open, $i );
				return;
			}
		}
	}

	/** @param array<string, array{0: string, 1: int, 2: int, 3: bool}> $attrs */
	private function attribute_units( string $name, array $attrs ): void {
		$read = $this->alt ? array( 'alt', 'title', 'placeholder', 'aria-label', 'aria-description' ) : array( 'title', 'placeholder', 'aria-label', 'aria-description' );
		if ( 'input' === $name && ! isset( $attrs['name'] ) && in_array( strtolower( $attrs['type'][0] ?? '' ), array( 'submit', 'button', 'reset' ), true ) ) {
			$read[] = 'value';
		}
		foreach ( $read as $attr ) {
			if ( ! isset( $attrs[ $attr ] ) || ! $attrs[ $attr ][3] ) {
				continue;
			}
			[ $value, $start, $length ] = $attrs[ $attr ];
			$key = trim( (string) preg_replace( '/\s+/u', ' ', $value ) );
			if ( '' === $key || mb_strlen( $key ) > self::MAX_UNIT || ! preg_match( '/\p{L}/u', $key ) ) {
				continue;
			}
			$this->units[] = array(
				'kind'  => 'attr',
				'start' => $start,
				'end'   => $start + $length,
				'key'   => $key,
				'nodes' => array( array( $start, $start + $length, $key, self::fold_key( $key ) ) ),
			);
		}
	}

	private function add( string $type, string $name, string $raw, int $offset ): void {
		$this->run[] = array( $type, $name, $raw, $offset );
	}

	private function flush(): void {
		$tokens    = $this->run;
		$this->run = array();
		$i         = 0;
		$j         = count( $tokens ) - 1;
		while ( $i <= $j ) {
			[ $ti, $tj ] = array( $tokens[ $i ], $tokens[ $j ] );
			if ( 'text' === $ti[0] && '' === trim( $ti[2] ) ) {
				++$i;
			} elseif ( 'text' === $tj[0] && '' === trim( $tj[2] ) ) {
				--$j;
			} elseif ( 'void' === $ti[0] || 'close' === $ti[0] || ( 'open' === $ti[0] && $this->match( $tokens, $i, $j ) < 0 ) ) {
				++$i;
			} elseif ( 'void' === $tj[0] || 'open' === $tj[0] || ( 'close' === $tj[0] && $this->match_back( $tokens, $i, $j ) < 0 ) ) {
				--$j;
			} elseif ( 'open' === $ti[0] && $this->match( $tokens, $i, $j ) === $j ) {
				++$i;
				--$j;
			} elseif ( 'open' === $ti[0] && ! $this->has_words( $tokens, $i, $this->match( $tokens, $i, $j ) ) ) {
				$i = $this->match( $tokens, $i, $j ) + 1;
			} elseif ( 'close' === $tj[0] && ! $this->has_words( $tokens, $this->match_back( $tokens, $i, $j ), $j ) ) {
				$j = $this->match_back( $tokens, $i, $j ) - 1;
			} else {
				break;
			}
		}
		if ( $i > $j ) {
			return;
		}
		$start = $tokens[ $i ][3];
		$end   = $tokens[ $j ][3] + strlen( $tokens[ $j ][2] );
		if ( 'text' === $tokens[ $i ][0] ) {
			$start += strlen( $tokens[ $i ][2] ) - strlen( ltrim( $tokens[ $i ][2] ) );
		}
		if ( 'text' === $tokens[ $j ][0] ) {
			$end -= strlen( $tokens[ $j ][2] ) - strlen( rtrim( $tokens[ $j ][2] ) );
		}
		if ( $end - $start > self::MAX_UNIT ) {
			return;
		}
		$key   = '';
		$tags  = array();
		$nodes = array();
		$words = false;
		for ( $k = $i; $k <= $j; $k++ ) {
			[ $type, $name, $raw, $offset ] = $tokens[ $k ];
			if ( 'text' === $type ) {
				$key   .= $raw;
				$folded = self::fold_key( $raw );
				if ( '' !== $folded && preg_match( '/\p{L}/u', $folded ) ) {
					$words = true;
					$lead  = strlen( $raw ) - strlen( ltrim( $raw ) );
					$nodes[] = array( $offset + $lead, $offset + strlen( rtrim( $raw ) ), trim( $raw ), $folded );
				}
				continue;
			}
			$key   .= 'close' === $type ? '</' . $name . '>' : '<' . $name . '>';
			if ( 'close' !== $type ) {
				$tags[] = array( $name, $raw, $offset );
			}
		}
		if ( ! $words ) {
			return;
		}
		$key = trim( (string) preg_replace( '/\s+/u', ' ', $key ) );
		if ( ! $tags ) {
			$key = html_entity_decode( $key, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		}
		$this->units[] = array(
			'kind'  => 'text',
			'start' => $start,
			'end'   => $end,
			'key'   => $key,
			'tags'  => $tags,
			'nodes' => $nodes,
		);
	}

	/** @param list<array{0: string, 1: string, 2: string, 3: int}> $tokens */
	private function has_words( array $tokens, int $a, int $b ): bool {
		for ( $k = $a; $k <= $b; $k++ ) {
			if ( 'text' === $tokens[ $k ][0] && preg_match( '/\p{L}/u', html_entity_decode( $tokens[ $k ][2], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) ) {
				return true;
			}
		}
		return false;
	}

	/** @param list<array{0: string, 1: string, 2: string, 3: int}> $tokens */
	private function match( array $tokens, int $i, int $j ): int {
		$depth = 0;
		for ( $k = $i; $k <= $j; $k++ ) {
			if ( $tokens[ $k ][1] !== $tokens[ $i ][1] ) {
				continue;
			}
			$depth += 'open' === $tokens[ $k ][0] ? 1 : ( 'close' === $tokens[ $k ][0] ? -1 : 0 );
			if ( 0 === $depth ) {
				return $k;
			}
		}
		return -1;
	}

	/** @param list<array{0: string, 1: string, 2: string, 3: int}> $tokens */
	private function match_back( array $tokens, int $i, int $j ): int {
		$depth = 0;
		for ( $k = $j; $k >= $i; $k-- ) {
			if ( $tokens[ $k ][1] !== $tokens[ $j ][1] ) {
				continue;
			}
			$depth += 'close' === $tokens[ $k ][0] ? 1 : ( 'open' === $tokens[ $k ][0] ? -1 : 0 );
			if ( 0 === $depth ) {
				return $k;
			}
		}
		return -1;
	}
}
