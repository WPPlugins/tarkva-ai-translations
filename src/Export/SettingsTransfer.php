<?php

namespace TarkvaAit\Export;

use TarkvaAit\Compat\PdfInvoices\PdfInvoicesModule;
use TarkvaAit\Compat\ProductFeeds\FeedCopies;
use TarkvaAit\Compat\ProductFeeds\ProductFeedsModule;
use TarkvaAit\Compat\WooCommerce\WooCommerceModule;
use TarkvaAit\Core\Speed;
use TarkvaAit\Frontend\SwitcherSettings;
use TarkvaAit\Gettext\GettextLayer;
use TarkvaAit\Gettext\Overrides;
use TarkvaAit\Language\Language;
use TarkvaAit\Pipeline\Brief;
use TarkvaAit\Pipeline\Budget;
use TarkvaAit\Plugin;
use TarkvaAit\Store\Exclusions;
use TarkvaAit\Store\FieldRegistry;

defined( 'ABSPATH' ) || exit;

final class SettingsTransfer {

	private const LISTS = array(
		'post_types'      => Exclusions::POST_TYPES,
		'taxonomies'      => Exclusions::TAXONOMIES,
		'texts'           => Exclusions::TEXTS,
		'elements'        => Exclusions::ELEMENTS,
		'elements_auto'   => Exclusions::ELEMENTS_AUTO,
		'paths'           => Exclusions::PATHS,
		'only_paths'      => Exclusions::ONLY_PATHS,
		'text_domains'    => GettextLayer::OPTION_EXCLUDED,
		'source_domains'  => GettextLayer::OPTION_SOURCE_DOMAINS,
		'feed_copies'     => FeedCopies::OPTION,
	);

	private const VALUES = array(
		'page_capture'       => \TarkvaAit\Html\PageCapture::OPTION,
		'translate_media'    => FieldRegistry::OPTION_MEDIA,
		'translate_emails'   => WooCommerceModule::OPTION_EMAILS,
		'translate_invoices' => PdfInvoicesModule::OPTION_TRANSLATE,
		'site_about'         => \TarkvaAit\Admin\Pages\EnginesPage::OPTION_ABOUT,
		'instructions'       => Brief::OPTION,
		'word_limits'        => Budget::OPTION,
		'switcher'           => SwitcherSettings::OPTION,
		'speed'              => Speed::OPTION,
	);

	public function __construct( private readonly Plugin $plugin ) {}

	/** @return array<string, mixed> */
	public function data(): array {
		$reg      = $this->plugin->registry();
		$source   = $reg->source();
		$locales  = array();
		$data     = array(
			'site'      => (string) get_option( 'home' ),
			'languages' => array(),
			'lists'     => array(),
			'values'    => array(),
			'glossary'  => array(),
			'overrides' => array(),
			'feeds'     => array(),
		);
		foreach ( $reg->all() as $lang ) {
			$locales[ $lang->id ] = $lang->locale;
			$data['languages'][]  = array( 'locale' => $lang->locale, 'source' => $lang->is_source(), 'url_slug' => $lang->url_slug, 'status' => $lang->status );
		}
		foreach ( self::LISTS as $key => $option ) {
			$data['lists'][ $key ] = array_map( 'strval', (array) get_option( $option, array() ) );
		}
		foreach ( self::VALUES as $key => $option ) {
			$value = get_option( $option, null );
			if ( null !== $value ) {
				$data['values'][ $key ] = $value;
			}
		}
		foreach ( $source ? $this->plugin->get( 'glossary' )->all( $source->id ) : array() as $row ) {
			$data['glossary'][] = array( 'term' => (string) $row->term, 'dnt' => (bool) $row->dnt, 'targets' => $row->targets, 'note' => (string) $row->note );
		}
		foreach ( ( new Overrides( $this->plugin ) )->all() as $row ) {
			$data['overrides'][] = array( 'locale' => $locales[ (int) $row->lang_id ] ?? '', 'domain' => (string) $row->domain, 'msgid' => (string) $row->msgid, 'text' => (string) $row->text );
		}
		foreach ( get_posts( array( 'post_type' => array( 'product-feed', 'adt_product_feed' ), 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids' ) ) as $id ) {
			$locale = (string) get_post_meta( (int) $id, ProductFeedsModule::META, true );
			if ( '' !== $locale ) {
				$data['feeds'][] = array( 'title' => (string) get_the_title( (int) $id ), 'locale' => $locale );
			}
		}
		return (array) apply_filters( 'tarkva_ait_settings_export', $data );
	}

	/**
	 * @param array<string, mixed> $data
	 * @return array<string, string[]>
	 */
	public function import( array $data, bool $dry ): array {
		$found = array(
			'languages' => $this->languages( (array) ( $data['languages'] ?? array() ), $dry ),
			'glossary'  => $this->glossary( (array) ( $data['glossary'] ?? array() ), $dry ),
			'overrides' => $this->overrides( (array) ( $data['overrides'] ?? array() ), $dry ),
			'feeds'     => $this->feeds( (array) ( $data['feeds'] ?? array() ), $dry ),
		);
		foreach ( self::LISTS as $key => $option ) {
			$found[ $key ] = Exclusions::add( $option, array_map( 'sanitize_text_field', array_map( 'strval', array_filter( (array) ( $data['lists'][ $key ] ?? array() ), 'is_scalar' ) ) ), $dry );
		}
		$values = array();
		foreach ( self::VALUES as $key => $option ) {
			if ( array_key_exists( $key, (array) ( $data['values'] ?? array() ) ) && get_option( $option, null ) !== $data['values'][ $key ] ) {
				$values[] = $key;
				if ( ! $dry ) {
					update_option( $option, map_deep( $data['values'][ $key ], static fn( mixed $v ): mixed => is_string( $v ) ? sanitize_textarea_field( $v ) : $v ) );
				}
			}
		}
		$found['values'] = $values;
		if ( ! $dry ) {
			\TarkvaAit\Store\Cache::bump();
		}
		return array_filter( (array) apply_filters( 'tarkva_ait_settings_import', $found, $data, $dry ) );
	}

	/**
	 * @param array<int, mixed> $rows
	 * @return string[]
	 */
	private function languages( array $rows, bool $dry ): array {
		$reg = $this->plugin->registry();
		$out = array();
		foreach ( $rows as $row ) {
			$locale = is_array( $row ) && is_string( $row['locale'] ?? null ) ? sanitize_text_field( $row['locale'] ) : '';
			$source = ! empty( $row['source'] );
			if ( ! preg_match( '/^[A-Za-z]{2,3}(?:[_-][A-Za-z0-9]{1,12})*$/', $locale ) || $reg->by_locale( $locale ) || ( $source && $reg->source() ) ) {
				continue;
			}
			$out[] = $locale;
			if ( ! $dry ) {
				$lang = $reg->add( $locale, $source ? Language::ROLE_SOURCE : Language::ROLE_TARGET, $source ? array() : array_filter( array( 'url_slug' => is_string( $row['url_slug'] ?? null ) ? sanitize_text_field( $row['url_slug'] ) : null ) ) );
				if ( isset( $row['status'] ) ) {
					$reg->update( $lang->id, array( 'status' => (int) $row['status'] ) );
				}
			}
		}
		return $out;
	}

	/**
	 * @param array<int, mixed> $rows
	 * @return string[]
	 */
	private function glossary( array $rows, bool $dry ): array {
		$source = $this->plugin->registry()->source();
		if ( ! $source ) {
			return array();
		}
		$store = $this->plugin->get( 'glossary' );
		$known = array();
		foreach ( $store->all( $source->id ) as $row ) {
			$known[ mb_strtolower( (string) $row->term ) ] = true;
		}
		$out = array();
		foreach ( $rows as $row ) {
			$term = is_array( $row ) && is_string( $row['term'] ?? null ) ? sanitize_text_field( $row['term'] ) : '';
			if ( '' === $term || isset( $known[ mb_strtolower( $term ) ] ) ) {
				continue;
			}
			$out[] = $term;
			if ( ! $dry ) {
				$store->add( $source->id, $term, ! empty( $row['dnt'] ), (array) map_deep( (array) ( $row['targets'] ?? array() ), 'sanitize_text_field' ), is_string( $row['note'] ?? null ) ? sanitize_text_field( $row['note'] ) : '' );
			}
		}
		return $out;
	}

	/**
	 * @param array<int, mixed> $rows
	 * @return string[]
	 */
	private function overrides( array $rows, bool $dry ): array {
		$overrides = new Overrides( $this->plugin );
		$known     = array();
		foreach ( $overrides->all() as $row ) {
			$known[ $row->lang_id . "\0" . $row->domain . "\0" . $row->msgid ] = (string) $row->text;
		}
		$out = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || ! is_string( $row['locale'] ?? null ) || ! is_string( $row['msgid'] ?? null ) || ! is_string( $row['text'] ?? null ) ) {
				continue;
			}
			$lang   = $this->plugin->registry()->by_locale( sanitize_text_field( $row['locale'] ) );
			$msgid  = $row['msgid'];
			$domain = is_string( $row['domain'] ?? null ) ? sanitize_text_field( $row['domain'] ) : '';
			$text   = \TarkvaAit\Store\Kses::filter( $row['text'], $msgid );
			$key    = $lang ? $lang->id . "\0" . $domain . "\0" . $msgid : '';
			if ( ! $lang || '' === $text || $text === ( $known[ $key ] ?? null ) ) {
				continue;
			}
			$out[] = $msgid;
			if ( ! $dry ) {
				$overrides->set( $lang, $msgid, $text, $domain );
			}
		}
		return $out;
	}

	/**
	 * @param array<int, mixed> $rows
	 * @return string[]
	 */
	private function feeds( array $rows, bool $dry ): array {
		$out = array();
		foreach ( $rows as $row ) {
			$title  = is_array( $row ) && is_string( $row['title'] ?? null ) ? sanitize_text_field( $row['title'] ) : '';
			$locale = is_array( $row ) && is_string( $row['locale'] ?? null ) ? sanitize_text_field( $row['locale'] ) : '';
			$found = '' === $title ? array() : get_posts( array( 'post_type' => array( 'product-feed', 'adt_product_feed' ), 'post_status' => 'any', 'title' => $title, 'numberposts' => 1, 'fields' => 'ids' ) );
			if ( ! $found || ! $this->plugin->registry()->by_locale( $locale ) || $locale === (string) get_post_meta( (int) $found[0], ProductFeedsModule::META, true ) ) {
				continue;
			}
			$out[] = $title;
			if ( ! $dry ) {
				update_post_meta( (int) $found[0], ProductFeedsModule::META, $locale );
			}
		}
		return $out;
	}
}
