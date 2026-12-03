<?php

namespace TarkvaAit\Frontend;

use TarkvaAit\Language\Language;

defined( 'ABSPATH' ) || exit;

final class Flags {
	public const SETTING = 'flag';

	private const BY_LANGUAGE = array(
		'af' => 'za', 'am' => 'et', 'ar' => 'arab', 'arg' => 'es', 'arq' => 'dz', 'ary' => 'ma', 'as' => 'in',
		'ast' => 'es', 'az' => 'az', 'azb' => 'ir', 'ba' => 'ru', 'bal' => 'pk', 'bcc' => 'ir', 'bel' => 'by',
		'bho' => 'in', 'bo' => 'cn', 'bre' => 'fr', 'brx' => 'in', 'ca' => 'es-ct', 'ceb' => 'ph', 'ckb' => 'iq',
		'co' => 'fr', 'cor' => 'gb', 'cy' => 'gb-wls', 'dsb' => 'de', 'dv' => 'mv', 'dzo' => 'bt', 'el' => 'gr',
		'et' => 'ee', 'eu' => 'es-pv', 'ewe' => 'gh', 'fi' => 'fi', 'fo' => 'fo', 'fon' => 'bj', 'frp' => 'fr',
		'fuc' => 'sn', 'fur' => 'it', 'fy' => 'nl', 'ga' => 'ie', 'gax' => 'et', 'gd' => 'gb-sct', 'gl' => 'es-ga',
		'gu' => 'in', 'hat' => 'ht', 'hau' => 'ng', 'haz' => 'af', 'hr' => 'hr', 'hsb' => 'de', 'hy' => 'am',
		'ibo' => 'ng', 'ja' => 'jp', 'kaa' => 'uz', 'kab' => 'dz', 'kal' => 'gl', 'kin' => 'rw', 'kir' => 'kg',
		'kk' => 'kz', 'km' => 'kh', 'kn' => 'in', 'li' => 'nl', 'lij' => 'it', 'lin' => 'cd', 'lmo' => 'it',
		'lo' => 'la', 'lug' => 'ug', 'lv' => 'lv', 'mai' => 'in', 'mfe' => 'mu', 'mlt' => 'mt', 'mn' => 'mn',
		'mr' => 'in', 'mri' => 'nz', 'nqo' => 'gn', 'oci' => 'fr', 'ory' => 'in', 'pcd' => 'fr', 'pcm' => 'ng',
		'ps' => 'af', 'rhg' => 'mm', 'roh' => 'ch', 'sah' => 'ru', 'scn' => 'it', 'skr' => 'pk', 'sna' => 'zw',
		'snd' => 'pk', 'sq' => 'al', 'srd' => 'it', 'ssw' => 'sz', 'sw' => 'ke', 'syr' => 'sy', 'szl' => 'pl',
		'tah' => 'pf', 'te' => 'in', 'tg' => 'tj', 'th' => 'th', 'tir' => 'er', 'tl' => 'ph', 'tuk' => 'tm',
		'twd' => 'nl', 'tzm' => 'ma', 'uk' => 'ua', 'ur' => 'pk', 'vec' => 'it', 'vi' => 'vn', 'wol' => 'sn',
		'xho' => 'za', 'yor' => 'ng', 'zgh' => 'ma', 'zul' => 'za',
	);

	private const BY_LOCALE = array(
		'gl_ES' => 'es-ga',
		'ca_valencia' => 'es-ct',
	);

	public static function code( Language $lang ): ?string {
		$own = strtolower( trim( (string) $lang->setting( self::SETTING, '' ) ) );
		if ( '' !== $own ) {
			return 'none' === $own ? null : (string) preg_replace( '/[^a-z0-9-]/', '', $own );
		}
		if ( isset( self::BY_LOCALE[ $lang->locale ] ) ) {
			return self::BY_LOCALE[ $lang->locale ];
		}
		$parts = explode( '_', $lang->locale );
		if ( isset( $parts[1] ) && preg_match( '/^[A-Z]{2}$/', $parts[1] ) ) {
			return strtolower( $parts[1] );
		}
		return self::BY_LANGUAGE[ strtolower( $parts[0] ) ] ?? null;
	}

	public const UPLOADS = 'tarkva-ai-translations/flags';

	/** @var array<string, string> */
	private static array $urls = array();

	public static function url( Language $lang, string $shape = 'rect' ): ?string {
		$code = self::code( $lang );
		if ( null === $code || '' === $code ) {
			return null;
		}
		$dir = 'rect' === $shape ? '4x3' : '1x1';
		self::$urls[ "$dir/$code" ] ??= self::find( $dir, $code );
		return '' === self::$urls[ "$dir/$code" ] ? null : self::$urls[ "$dir/$code" ];
	}

	private static function find( string $dir, string $code ): string {
		$up   = wp_upload_dir( null, false );
		$file = $up['basedir'] . '/' . self::UPLOADS . "/$dir/$code.svg";
		$url  = $up['baseurl'] . '/' . self::UPLOADS . "/$dir/$code.svg";
		if ( file_exists( $file ) ) {
			return $url;
		}
		$svg = self::svg( $dir, $code );
		if ( null === $svg ) {
			return '';
		}
		if ( self::write( $file, $svg ) ) {
			return $url;
		}
		return 'data:image/svg+xml;base64,' . base64_encode( $svg ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- an image data URL (uploads not writable), not obfuscation
	}

	public static function svg( string $dir, string $code ): ?string {
		$path = TARKVA_AIT_DIR . "assets/flags/$dir.txt";
		if ( ! in_array( $dir, array( '4x3', '1x1' ), true ) || ! is_readable( $path ) ) {
			return null;
		}
		$prefix = $code . "\t";
		foreach ( file( $path, FILE_IGNORE_NEW_LINES ) ?: array() as $line ) {
			if ( str_starts_with( $line, $prefix ) ) {
				return substr( $line, strlen( $prefix ) );
			}
		}
		return null;
	}

	private static function write( string $file, string $svg ): bool {
		if ( ! wp_mkdir_p( dirname( $file ) ) ) {
			return false;
		}
		global $wp_filesystem;
		if ( ! $wp_filesystem ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
			if ( 'direct' !== get_filesystem_method( array(), dirname( $file ) ) || ! WP_Filesystem() ) {
				return false;
			}
		}
		return (bool) $wp_filesystem->put_contents( $file, $svg, FS_CHMOD_FILE );
	}
}
