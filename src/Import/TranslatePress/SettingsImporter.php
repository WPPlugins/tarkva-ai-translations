<?php

namespace TarkvaAit\Import\TranslatePress;

use TarkvaAit\Gettext\GettextLayer;
use TarkvaAit\Store\Exclusions;
use TarkvaAit\Import\ImportReport;
use TarkvaAit\Language\Catalog;
use TarkvaAit\Language\Language;
use TarkvaAit\Language\Registry;

defined( 'ABSPATH' ) || exit;

final class SettingsImporter {
	private const FOR_LATER = array( 'skip_dynamic_selectors', 'enable_hreflang_xdefault', 'hreflang_remove_locale', 'html_lang_remove_locale', 'custom_language', 'language_date_format', 'force_slash_at_end_of_links', 'enable_numerals_translation', 'disable_translation_for_gettext_strings', 'serve_similar_translation' );

	private bool $source_ok = true;

	public function __construct(
		private readonly TrpData $data,
		private readonly Registry $registry,
		private readonly ImportReport $report,
		private readonly bool $dry_run,
	) {}

	public function source_ok(): bool {
		return $this->source_ok;
	}

	/**
	 * @param bool $apply
	 * @return array<string, array{id:int, alphabet:string}>
	 */
	public function languages( bool $apply = true ): array {
		$default = $this->data->default_language();
		if ( '' === $default ) {
			$this->report->error( 'Its settings have no default language; nothing can be imported.' );
			$this->source_ok = false;
			return array();
		}
		$targets = $this->data->target_languages();
		$publish = $this->data->publish_languages();
		$slugs   = $this->data->url_slugs();
		$remove  = (string) ( $this->data->advanced()['hreflang_remove_locale'] ?? '' );
		$order = array_values( array_unique( array_merge( array_intersect( $publish, array_merge( array( $default ), $targets ) ), array( $default ), $targets ) ) );
		$hl    = TrpData::hreflang_map( $order, $remove );

		if ( 'yes' === ( $this->data->settings()['add-subdirectory-to-default-language'] ?? 'no' ) ) {
			$this->report->warn( sprintf( 'The default language is served under /%s/ there; this plugin serves the source language at the site root, so those URLs will change (D7). Add redirects or keep the old setup until decided.', $slugs[ $default ] ?? $default ) );
		}

		$source = $this->registry->source();
		$args   = $this->hreflang_args( $hl[ $default ] ?? null );
		if ( ! $source ) {
			$this->report->push( 'languages', array( 'locale' => $default, 'role' => 'source', 'action' => $apply ? 'add' : 'missing', 'hreflang' => implode( ',', array_merge( array( $args['hreflang'] ?? '' ), $args['hreflang_aliases'] ?? array() ) ) ) );
			if ( $apply && ! $this->dry_run ) {
				try {
					$this->registry->add( $default, Language::ROLE_SOURCE, $args );
				} catch ( \InvalidArgumentException $e ) {
					$this->report->error( "Source language $default: " . $e->getMessage() );
					$this->source_ok = false;
				}
			} elseif ( ! $apply ) {
				$this->source_ok = false;
			}
		} elseif ( $source->locale !== $default ) {
			$this->report->error( sprintf( 'This site\'s source language is %s but the import data was written in %s. Dictionary and slug data cannot be matched; change the source language first.', $source->locale, $default ) );
			$this->source_ok = false;
		} else {
			$this->report->push( 'languages', array( 'locale' => $default, 'role' => 'source', 'action' => 'exists' ) + $this->diff( $source, null, true, $args ) );
		}

		$out = array();
		foreach ( $targets as $locale ) {
			$alphabet = Catalog::get( $locale )['alphabet'];
			$slug     = $slugs[ $locale ] ?? null;
			$active   = in_array( $locale, $publish, true );
			$args     = $this->hreflang_args( $hl[ $locale ] ?? null ) + array( 'status' => $active ? Language::STATUS_ACTIVE : Language::STATUS_HIDDEN );
			if ( null !== $slug ) {
				$args['url_slug'] = $slug;
			} else {
				$this->report->warn( "No URL slug for $locale in its settings; the catalog default is used." );
			}
			$existing = $this->registry->by_locale( $locale );
			if ( $existing ) {
				$diff = $this->diff( $existing, $slug, $active, $args );
				$this->report->push( 'languages', array( 'locale' => $locale, 'role' => 'target', 'action' => $diff ? 'mismatch' : 'exists' ) + $diff );
				$out[ $locale ] = array( 'id' => $existing->id, 'alphabet' => $alphabet );
				continue;
			}
			$this->report->push(
				'languages',
				array(
					'locale'   => $locale,
					'role'     => 'target',
					'action'   => $apply ? 'add' : 'missing',
					'url_slug' => (string) $slug,
					'status'   => $active ? 'active' : 'hidden',
					'hreflang' => implode( ',', array_merge( array( $args['hreflang'] ?? '' ), $args['hreflang_aliases'] ?? array() ) ),
				)
			);
			if ( ! $apply ) {
				continue;
			}
			if ( $this->dry_run ) {
				$out[ $locale ] = array( 'id' => 0, 'alphabet' => $alphabet );
				continue;
			}
			try {
				$lang           = $this->registry->add( $locale, Language::ROLE_TARGET, $args );
				$out[ $locale ] = array( 'id' => $lang->id, 'alphabet' => $alphabet );
			} catch ( \InvalidArgumentException $e ) {
				$this->report->error( "Language $locale: " . $e->getMessage() );
			}
		}
		return $out;
	}

	public function advanced(): void {
		$adv      = $this->data->advanced();
		$excluded = self::excluded_gettext( $adv );
		$whole    = $excluded['domains'];
		$single   = $excluded['strings'];
		$current  = array_values( array_map( 'strval', (array) get_option( GettextLayer::OPTION_EXCLUDED, array() ) ) );
		$merged  = array_values( array_unique( array_merge( $current, $whole ) ) );
		$added   = array_values( array_diff( $merged, $current ) );
		if ( $added && ! $this->dry_run ) {
			update_option( GettextLayer::OPTION_EXCLUDED, $merged );
		}

		$this->exclusions( $adv, $single );

		$later = array();
		foreach ( self::FOR_LATER as $k ) {
			if ( isset( $adv[ $k ] ) && ! in_array( $adv[ $k ], array( '', 'no', 'disabled', array() ), true ) ) {
				$later[ $k ] = $adv[ $k ];
			}
		}
		$this->report->set(
			'settings',
			array(
				'excluded_gettext_domains'       => $whole,
				'excluded_gettext_domains_added' => $added,
				'excluded_gettext_strings'       => $single,
				'for_later_modules'              => $later,
			)
		);
	}

	/**
	 * @param array<string, mixed> $adv
	 * @param array<int, array{string:string, domain:string}> $single
	 */
	private function exclusions( array $adv, array $single ): void {
		$sorted  = Exclusions::sort_selectors( array_map( 'strval', (array) ( $adv['exclude_translate_selectors']['selector'] ?? array() ) ) );
		$auto    = Exclusions::sort_selectors( array_map( 'strval', (array) ( $adv['exclude_selectors_from_automatic_translation']['selector'] ?? array() ) ) );
		$content = is_array( $adv['translateable_content'] ?? null ) ? $adv['translateable_content'] : array();
		$paths   = self::paths( (string) ( $content['paths'] ?? '' ) );
		$mode    = (string) ( $content['option'] ?? '' );
		$words = array_values( array_filter( array_map( static fn( $w ) => trim( (string) $w ), (array) ( $adv['exclude_words_from_auto_translate']['words'] ?? array() ) ), static fn( string $w ): bool => '' !== $w ) );
		$kept  = array();
		foreach ( $this->plugin_glossary_terms() as $term ) {
			$kept[ mb_strtolower( $term ) ] = true;
		}
		$new_words = array_values( array_filter( $words, static fn( string $w ): bool => ! isset( $kept[ mb_strtolower( $w ) ] ) ) );
		$source    = $this->registry->source();
		if ( ! $this->dry_run && $source ) {
			foreach ( $new_words as $word ) {
				\TarkvaAit\Plugin::instance()->get( 'glossary' )->add( $source->id, $word, true );
			}
		}
		$this->report->set(
			'exclusions',
			array(
				'texts'          => Exclusions::add( Exclusions::TEXTS, array_map( static fn( array $s ): string => ( '' === $s['domain'] ? '' : '[' . $s['domain'] . '] ' ) . $s['string'], $single ), $this->dry_run ),
				'elements'       => Exclusions::add( Exclusions::ELEMENTS, $sorted['usable'], $this->dry_run ),
				'elements_auto'  => Exclusions::add( Exclusions::ELEMENTS_AUTO, $auto['usable'], $this->dry_run ),
				'elements_other' => array_merge( $sorted['other'], $auto['other'] ),
				'paths'          => 'exclude' === $mode ? Exclusions::add( Exclusions::PATHS, $paths, $this->dry_run ) : array(),
				'only_paths'     => 'include' === $mode ? Exclusions::add( Exclusions::ONLY_PATHS, $paths, $this->dry_run ) : array(),
				'words'          => $new_words,
			)
		);
		$this->report->set( 'feeds', \TarkvaAit\Compat\ProductFeeds\FeedLanguage::overview( $this->registry->all() ) );
	}

	/** @return string[] */
	private static function paths( string $list ): array {
		$home = untrailingslashit( home_url() );
		$out  = array();
		foreach ( preg_split( '/\R/', $list ) ?: array() as $path ) {
			$path = trim( str_replace( '{{home}}', '/', $path ) );
			if ( str_starts_with( $path, $home ) ) {
				$path = '/' . ltrim( substr( $path, strlen( $home ) ), '/' );
			}
			if ( '' !== $path ) {
				$out[] = $path;
			}
		}
		return $out;
	}

	/** @return string[] */
	private function plugin_glossary_terms(): array {
		$source = $this->registry->source();
		return $source ? array_column( \TarkvaAit\Plugin::instance()->get( 'glossary' )->all( $source->id ), 'term' ) : array();
	}

	/**
	 * @param array<string, mixed> $adv
	 * @return array{domains: string[], strings: array<int, array{string:string, domain:string}>}
	 */
	public static function excluded_gettext( array $adv ): array {
		$egs     = is_array( $adv['exclude_gettext_strings'] ?? null ) ? $adv['exclude_gettext_strings'] : array();
		$strings = array_values( (array) ( $egs['string'] ?? array() ) );
		$domains = array_values( (array) ( $egs['domain'] ?? array() ) );
		$out     = array(
			'domains' => array(),
			'strings' => array(),
		);
		foreach ( $strings as $i => $s ) {
			$s = trim( (string) $s );
			$d = trim( (string) ( $domains[ $i ] ?? '' ) );
			if ( '' === $s && '' !== $d ) {
				$out['domains'][] = $d;
			} elseif ( '' !== $s ) {
				$out['strings'][] = array(
					'string' => $s,
					'domain' => $d,
				);
			}
		}
		$out['domains'] = array_values( array_unique( $out['domains'] ) );
		return $out;
	}

	/**
	 * @param array{hreflang:string, aliases:string[]}|null $hl
	 * @return array{hreflang?:string, hreflang_aliases?:string[]}
	 */
	private function hreflang_args( ?array $hl ): array {
		return null === $hl ? array() : array(
			'hreflang'         => $hl['hreflang'],
			'hreflang_aliases' => $hl['aliases'],
		);
	}

	/**
	 * @param array<string, mixed> $args
	 * @return array<string, string>
	 */
	private function diff( Language $lang, ?string $slug, bool $active, array $args ): array {
		$out = array();
		if ( ! $lang->is_source() && null !== $slug && $lang->url_slug !== $slug ) {
			$out['url_slug'] = sprintf( 'ours %s, theirs %s', (string) $lang->url_slug, $slug );
		}
		if ( ! $lang->is_source() && $lang->is_active() !== $active ) {
			$out['status'] = sprintf( 'ours %s, theirs %s', $lang->is_active() ? 'active' : 'hidden', $active ? 'published' : 'not published' );
		}
		if ( isset( $args['hreflang'] ) ) {
			$theirs = array_merge( array( $args['hreflang'] ), $args['hreflang_aliases'] ?? array() );
			if ( array_map( 'strtolower', $lang->hreflang_codes() ) !== array_map( 'strtolower', $theirs ) ) {
				$out['hreflang'] = sprintf( 'ours %s, theirs %s', implode( ',', $lang->hreflang_codes() ), implode( ',', $theirs ) );
			}
		}
		return $out;
	}
}
