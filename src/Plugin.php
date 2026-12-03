<?php

namespace TarkvaAit;

use TarkvaAit\Language\Context;
use TarkvaAit\Language\Registry;
use TarkvaAit\Store\Schema;

defined( 'ABSPATH' ) || exit;

final class Plugin {

	private static ?self $instance = null;

	/** @var array<string, object> */
	private array $services = array();

	/** @var array<string, callable(self):object> */
	private array $factories = array();

	private bool $booted = false;

	public static function instance(): self {
		return self::$instance ??= new self();
	}

	public function boot(): void {
		if ( $this->booted ) {
			return;
		}
		$this->booted = true;
		$this->register_services();

		if ( (int) get_option( Schema::OPTION, 0 ) > 0 ) {
			Schema::maybe_upgrade();
		}
		add_action( 'admin_init', array( Schema::class, 'maybe_upgrade' ) );

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			Cli\Commands::register( $this );
		}

		add_action(
			'switch_blog',
			function (): void {
				$this->registry()->reset_runtime();
				if ( isset( $this->services['preloader'] ) ) {
					$this->services['preloader']->reset();
				}
			}
		);

		foreach ( $this->modules() as $module ) {
			$module->register( $this );
		}

		do_action( 'tarkva_ait_booted', $this );
	}

	public function registry(): Registry {
		return $this->get( 'registry' );
	}

	public function context(): Context {
		return $this->get( 'context' );
	}

	public function get( string $id ): object {
		if ( ! isset( $this->services[ $id ] ) ) {
			if ( ! isset( $this->factories[ $id ] ) ) {
				throw new \LogicException( esc_html( "Unknown service: $id" ) );
			}
			$this->services[ $id ] = ( $this->factories[ $id ] )( $this );
		}
		return $this->services[ $id ];
	}

	public function set( string $id, callable $factory ): void {
		$this->factories[ $id ] = $factory;
		unset( $this->services[ $id ] );
	}

	private function register_services(): void {
		$this->set( 'registry', static fn() => new Registry() );
		$this->set( 'context', static fn( self $p ) => new Context( $p->registry() ) );
		$this->set( 'slugs', static fn() => new Slug\SlugStore() );
		$this->set( 'route_patterns', static fn() => new Routing\RoutePatterns() );
		$this->set( 'path_translator', static fn( self $p ) => new Routing\PathTranslator( $p->get( 'slugs' ), $p->get( 'route_patterns' ) ) );
		$this->set( 'links', static fn( self $p ) => new Routing\LinkGenerator( $p->context(), $p->get( 'slugs' ) ) );
		$this->set( 'link_translator', static fn( self $p ) => new Routing\LinkTranslator( $p->registry(), $p->get( 'links' ) ) );
		$this->set( 'alternates', static fn( self $p ) => new Routing\Alternates( $p ) );
		$this->set( 'url_resolver', static fn( self $p ) => new Routing\UrlResolver( $p->registry(), $p->get( 'path_translator' ) ) );
		$this->set( 'router', static fn() => new Routing\Router() );
		$this->set( 'fields', static fn() => new Store\FieldRegistry() );
		$this->set( 'text_store', static fn() => new Store\TextStore() );
		$this->set( 'switcher', static fn() => new Frontend\Switcher() );
		$this->set( 'html_fallback', static fn() => new Html\HtmlFallback() );
		$this->set( 'queue', static fn() => new Queue\QueueStore() );
		$this->set( 'change_detector', static fn( self $p ) => new Data\ChangeDetector( $p->registry(), $p->get( 'fields' ), $p->get( 'text_store' ), $p->get( 'queue' ) ) );
		$this->set( 'preloader', static fn( self $p ) => new Data\Preloader( $p->get( 'text_store' ), $p->get( 'fields' ) ) );
		$this->set( 'read_filters', static fn( self $p ) => new Data\ReadFilters( $p->context(), $p->get( 'preloader' ) ) );
		$this->set( 'gettext', static fn() => new Gettext\GettextLayer() );
		$this->set( 'engines', static fn() => new Pipeline\Engine\EngineRegistry() );
		$this->set( 'glossary', static fn() => new Pipeline\Glossary() );
		$this->set( 'budget', static fn() => new Pipeline\Budget() );
		$this->set( 'worker', static fn( self $p ) => new Pipeline\Worker( $p->registry(), $p->get( 'queue' ), $p->get( 'text_store' ), $p->get( 'engines' ), $p->get( 'glossary' ), $p->get( 'budget' ) ) );
		$this->set( 'import', static fn( self $p ) => new Import\ImportManager( $p ) );
		$this->set( 'slug_generator', static fn( self $p ) => new Slug\SlugGenerator( $p->registry(), $p->get( 'slugs' ), $p->get( 'fields' ), $p->get( 'queue' ) ) );
	}

	/** @return Core\Module[] */
	private function modules(): array {
		$core = array( $this->get( 'router' ), new Routing\LinksModule(), new Compat\Wpml\WpmlConfig(), new Data\DataModule(), new Data\OptionsLayer(), new Compat\AiEngine\AiEngineModule(), new Compat\Acf\AcfModule(), new Compat\Consent\ConsentModule(), new Frontend\VisualEditor(), new Routing\Redirects(), new Data\Search(), new Data\SyncJob(), new Data\Maintenance(), new Import\Linked\Copies(), new Store\Cache(), $this->get( 'gettext' ), new Queue\QueueModule(), $this->get( 'html_fallback' ), new Html\PageCapture(), new Seo\Hreflang(), new Seo\Sitemaps(), $this->get( 'switcher' ), new Compat\WooCommerce\WooCommerceModule(), new Compat\Wpml\WpmlApi(), new Compat\Elementor\ElementorModule(), new Compat\Aioseo\AioseoModule(), new Compat\Yoast\YoastModule(), new Compat\RankMath\RankMathModule(), new Compat\Cache\CachePurgeModule(), new Compat\Forms\FormsModule(), new Compat\Blocks\BlockAttributesModule(), new Compat\PageBuilders\BeaverBuilderModule(), new Compat\Links\OutputLinksModule(), new Compat\Search\RelevanssiModule(), new Compat\PdfInvoices\PdfInvoicesModule(), new Compat\ProductFeeds\ProductFeedsModule(), new Compat\ProductFeeds\CtxFeedModule(), new Compat\ProductFeeds\FeedCopies(), new Compat\ProductFeeds\ProductFeedProModule(), new Compat\MultiCurrency\MultiCurrencyModule(), new Compat\ProductFilter\ProductFilterModule(), new Compat\Loyalty\LoyaltyModule(), new Compat\Retainful\RetainfulModule() );
		if ( is_admin() ) {
			$core[] = new Admin\AdminModule();
		}
		$kept = Store\Exclusions::names( array_merge( Store\Exclusions::list( Store\Exclusions::ELEMENTS ), Store\Exclusions::list( Store\Exclusions::ELEMENTS_AUTO ) ) );
		Pipeline\Placeholders::keep( $kept['classes'], $kept['ids'] );
		add_filter( 'tarkva_ait_queue_text', array( Store\Exclusions::class, 'queue' ), 5, 3 );
		add_action(
			Pipeline\Glossary::KEEP_HOOK,
			function ( mixed $term ): void {
				$source = $this->registry()->source();
				if ( $source ) {
					$this->get( 'glossary' )->keep_everywhere( (string) $term, (int) $source->id );
				}
			}
		);
		add_action(
			Pipeline\Glossary::KEEP_ALL_HOOK,
			function (): void {
				$source = $this->registry()->source();
				if ( $source ) {
					$this->get( 'glossary' )->keep_all( (int) $source->id );
				}
			}
		);
		add_action(
			'tarkva_ait_import_finished',
			static function (): void {
				if ( ! wp_next_scheduled( Pipeline\Glossary::KEEP_ALL_HOOK ) ) {
					wp_schedule_single_event( time(), Pipeline\Glossary::KEEP_ALL_HOOK );
				}
			}
		);
		add_action(
			Admin\Pages\ImportPage::EXPORT_HOOK,
			function (): void {
				( new Admin\Pages\ImportPage( $this ) )->export_background();
			}
		);
		add_action(
			Admin\Pages\ImportPage::EXPORT_HOOK . '_end',
			function (): void {
				( new Admin\Pages\ImportPage( $this ) )->export_end();
			}
		);
		add_action(
			Admin\Pages\ImportPage::PACKAGE_HOOK,
			function ( mixed ...$args ): void {
				( new Admin\Pages\ImportPage( $this ) )->package_background( ...$args );
			},
			10,
			3
		);
		add_action(
			Admin\Pages\ImportPage::HOOK,
			function ( mixed ...$args ): void {
				( new Admin\Pages\ImportPage( $this ) )->background( ...$args );
			},
			10,
			3
		);

		return apply_filters( 'tarkva_ait_modules', $core );
	}
}
