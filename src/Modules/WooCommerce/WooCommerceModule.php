<?php
/**
 * WooCommerce SEO module, registration and boot.
 *
 * @package RankKernel
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace RankKernel\Modules\WooCommerce;

defined( 'ABSPATH' ) || exit;

use RankKernel\Modules\Metadata\Context;
use RankKernel\Modules\Metadata\TagsReplacer;
use RankKernel\Modules\ModuleEnableMap;
use RankKernel\Modules\ModuleInterface;
use RankKernel\Modules\Schema\Pieces\BreadcrumbPiece;
use RankKernel\Modules\Schema\Pieces\ProductPiece;
use RankKernel\Settings\SettingsStore;
use WP_Query;

/**
 * WooCommerce SEO module, default off.
 *
 * Register wires nothing with hooks. Boot early returns unless the module
 * is enabled and WooCommerce is active, so a disabled module or a site
 * without WooCommerce adds zero hooks, zero assets and zero queries.
 * Consumer bridges for analysis, schema, sitemaps and related modules
 * land in later work items, each additionally gated on its consumer
 * module. Nothing here ever writes a WooCommerce option or post meta
 * key, adds a rewrite rule, or touches permalinks.
 */
final class WooCommerceModule implements ModuleInterface {
	/**
	 * Cached enabled check.
	 *
	 * @var bool|null
	 */
	private ?bool $enabledCache = null;

	/**
	 * Shared enable map.
	 *
	 * @var ModuleEnableMap|null
	 */
	private ?ModuleEnableMap $enableMap;

	/**
	 * Constructor.
	 *
	 * @param ModuleEnableMap|null $enableMap Optional shared enable map.
	 */
	public function __construct( ?ModuleEnableMap $enableMap = null ) {
		$this->enableMap = $enableMap;
	}

	/**
	 * Whether WooCommerce is active.
	 *
	 * The product lookup function is the primary signal, the main plugin
	 * class is the fallback for installs where the function is not yet
	 * loaded. Either signal counts as present, mirroring the Elementor
	 * module presence check.
	 *
	 * @return bool The result.
	 */
	public static function isWooCommerceActive(): bool {
		if ( function_exists( 'wc_get_product' ) ) {
			return true;
		}

		return class_exists( 'WooCommerce', false );
	}

	/**
	 * Get module id.
	 *
	 * @return string The result.
	 */
	public function getId(): string {
		return 'woocommerce';
	}

	/**
	 * Get human readable name.
	 *
	 * @return string The result.
	 */
	public function getName(): string {
		return __( 'WooCommerce SEO', 'rankkernel' );
	}

	/**
	 * Boot priority, after the content modules it will bridge into.
	 *
	 * @return int The result.
	 */
	public function getPriority(): int {
		return 66;
	}

	/**
	 * Dependencies, needs the metadata Context layer.
	 *
	 * @return string[] The result.
	 */
	public function dependsOn(): array {
		return [ 'metadata' ];
	}

	/**
	 * Whether the module is enabled (reads cached settings map).
	 *
	 * @return bool The result.
	 */
	public function isEnabled(): bool {
		if ( null !== $this->enabledCache ) {
			return $this->enabledCache;
		}

		if ( null !== $this->enableMap ) {
			$this->enabledCache = $this->enableMap->isEnabled( 'woocommerce' );

			return $this->enabledCache;
		}

		$map = function_exists( 'get_option' ) ? get_option( 'rankkernel_modules', [] ) : [];

		if ( ! is_array( $map ) ) {
			$map = [];
		}

		$this->enabledCache = in_array( 'woocommerce', $map, true );

		return $this->enabledCache;
	}

	/**
	 * Wire services with no hooks.
	 */
	public function register(): void {
		// WooCommerce integration registers nothing outside boot(): every
		// future hook is gated on the module, WooCommerce presence and
		// the consumer module that owns it.
	}

	/**
	 * Register hooks, only when enabled and WooCommerce is active.
	 *
	 * Registers the native structured-data suppression filter (WO-012):
	 * WooCommerce 9.4.5 emits frontend Product and BreadcrumbList nodes
	 * through WC_Structured_Data::output_structured_data() at wp_footer,
	 * fed by generate_product_data() on woocommerce_single_product_summary
	 * and generate_breadcrumblist_data() on woocommerce_breadcrumb. The
	 * filter below removes only those two frontend types, only when our
	 * replacement entity is valid for the same page, so email output and
	 * unrelated schema (website, order, review) always survive, and an
	 * invalid ours keeps the native output in place.
	 */
	public function boot(): void {
		if ( ! $this->isEnabled() ) {
			return;
		}

		if ( ! self::isWooCommerceActive() ) {
			return;
		}

		add_filter( 'woocommerce_structured_data_type_for_page', [ self::class, 'filterNativeTypes' ] );
	}

	/**
	 * Strip native frontend Product and BreadcrumbList types when replaced.
	 *
	 * Each type is suppressed only when our matching node is valid for
	 * the current page and its printing module is enabled: the Product
	 * family (Product, ProductGroup, or Book) through ProductPiece only
	 * when the schema module is on, the BreadcrumbList through
	 * BreadcrumbPiece only when the breadcrumbs module is on. Anything
	 * else, including a closed module gate, a disabled printing module,
	 * email rendering, or an invalid ours, returns the types untouched,
	 * so native output always survives when we print nothing ourselves.
	 *
	 * @param mixed $types Requested WooCommerce structured-data types.
	 * @return mixed Filtered types, untouched when no suppression applies.
	 */
	public static function filterNativeTypes( mixed $types ): mixed {
		if ( ! is_array( $types ) ) {
			return $types;
		}

		if ( ! WooGate::active() ) {
			return $types;
		}

		$schemaOn = self::printingModuleEnabled( 'schema' );
		$crumbsOn = self::printingModuleEnabled( 'breadcrumbs' );

		if ( ! $schemaOn && ! $crumbsOn ) {
			return $types;
		}

		if ( function_exists( 'doing_action' ) && is_callable( 'doing_action' ) ) {
			try {
				if ( (bool) call_user_func( 'doing_action', 'woocommerce_email_order_details' ) ) {
					return $types;
				}
			} catch ( \Throwable $ignored ) {
				unset( $ignored );
			}
		}

		try {
			$ctx = self::suppressionContext();
		} catch ( \Throwable $ignored ) {
			unset( $ignored );

			return $types;
		}

		try {
			$suppressProduct = $schemaOn && ( new ProductPiece() )->shouldSuppressNative( $ctx );
		} catch ( \Throwable $ignored ) {
			unset( $ignored );

			$suppressProduct = false;
		}

		try {
			$crumb         = new BreadcrumbPiece();
			$suppressCrumb = $crumbsOn && $crumb->isNeeded( $ctx ) && [] !== $crumb->build( $ctx );
		} catch ( \Throwable $ignored ) {
			unset( $ignored );

			$suppressCrumb = false;
		}

		if ( ! $suppressProduct && ! $suppressCrumb ) {
			return $types;
		}

		$out = [];

		foreach ( $types as $type ) {
			$key = strtolower( trim( (string) $type ) );

			if ( $suppressProduct && 'product' === $key ) {
				continue;
			}

			if ( $suppressCrumb && 'breadcrumblist' === $key ) {
				continue;
			}

			$out[] = $type;
		}

		return array_values( $out );
	}

	/**
	 * Whether a printing module is enabled in the shared modules map.
	 *
	 * Reads the same option the module manager normalizes, so the
	 * suppression verdict can never disagree with whether our
	 * replacement output actually prints.
	 *
	 * @param string $id Module id.
	 * @return bool True when the module is enabled.
	 */
	private static function printingModuleEnabled( string $id ): bool {
		if ( ! function_exists( 'get_option' ) ) {
			return false;
		}

		$map = get_option( 'rankkernel_modules', [] );

		if ( ! is_array( $map ) ) {
			return false;
		}

		return in_array( $id, ModuleEnableMap::normalizeList( $map ), true );
	}

	/**
	 * Build a request context for the suppression check.
	 *
	 * Reuses the global query like the schema renderer, so the verdict
	 * answers for the same page WooCommerce is about to print.
	 *
	 * @return Context Request context for the current page.
	 */
	private static function suppressionContext(): Context {
		global $wp_query;

		$query = ( isset( $wp_query ) && $wp_query instanceof WP_Query ) ? $wp_query : new WP_Query();

		return new Context( $query, new SettingsStore(), new TagsReplacer() );
	}
}
