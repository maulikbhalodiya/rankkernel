<?php
/**
 * WooCommerce brand taxonomy and primary product category (WO-006).
 *
 * @package RankKernel
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace RankKernel\Modules\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Brand taxonomy detection plus the primary category default.
 *
 * Brand candidates are an explicit allowlist, never a substring scan, so a
 * brand-like attribute can never invent a brand here either: only a
 * registered taxonomy from the list below counts. The schema lane pin
 * (WooSchemaSettings brand_taxonomy) wins when it names a registered
 * taxonomy, so the token and the schema entity share one configuration;
 * otherwise the first registered candidate wins. The primary category for
 * products defaults to product_cat (WO-006) and stays overridable through
 * the existing primary_taxonomy_product mapping and PrimaryTerm
 * preferences.
 */
final class WooBrandTaxonomy {
	/**
	 * Brand taxonomy candidates in preference order.
	 *
	 * @var string[]
	 */
	public const CANDIDATES = [ 'product_brand', 'pa_brand', 'yith_product_brand' ];

	/**
	 * Memoized detected taxonomy, null until the first lookup.
	 *
	 * @var string|null
	 */
	private static ?string $memo = null;

	/**
	 * Settings store, injected in tests.
	 *
	 * @var WooSettings|null
	 */
	private static ?WooSettings $settings = null;

	/**
	 * No instances.
	 */
	private function __construct() {
	}

	/**
	 * Inject a settings store, used by tests.
	 *
	 * @param WooSettings|null $settings Settings store or null to reset.
	 */
	public static function setSettings( ?WooSettings $settings ): void {
		self::$settings = $settings;
		self::$memo     = null;
	}

	/**
	 * Resolved brand taxonomy slug, empty when none is registered.
	 *
	 * A pinned brand_taxonomy setting wins when it names a registered
	 * taxonomy, otherwise the first registered candidate wins.
	 *
	 * @return string Taxonomy slug or empty string.
	 */
	public static function brandTaxonomy(): string {
		if ( null !== self::$memo ) {
			return self::$memo;
		}

		self::$memo = self::detect();

		return self::$memo;
	}

	/**
	 * Brand name for a product, empty when none resolves.
	 *
	 * The adapter's explicit brand wins first. Otherwise the first term
	 * name in the resolved brand taxonomy wins. Attribute names are never
	 * scanned, so a brand-like attribute can never invent a brand.
	 *
	 * @param int                    $postId  Product id.
	 * @param WooProductAdapter|null $adapter Optional adapter, for tests.
	 * @return string Brand name or empty string.
	 */
	public static function brandFor( int $postId, ?WooProductAdapter $adapter = null ): string {
		if ( $postId <= 0 ) {
			return '';
		}

		if ( null !== $adapter ) {
			$brand = $adapter->getBrand();

			if ( null !== $brand && '' !== trim( $brand ) ) {
				return trim( $brand );
			}
		}

		$taxonomy = self::brandTaxonomy();

		if ( '' === $taxonomy || ! function_exists( 'wp_get_post_terms' ) ) {
			return '';
		}

		$terms = wp_get_post_terms( $postId, $taxonomy, [ 'fields' => 'names' ] );

		if ( ! is_array( $terms ) ) {
			return '';
		}

		foreach ( $terms as $term ) {
			$name = self::termName( $term );

			if ( '' !== $name ) {
				return $name;
			}
		}

		return '';
	}

	/**
	 * Display name for one term shape, empty when unreadable.
	 *
	 * @param mixed $term Term shape.
	 * @return string Name or empty string.
	 */
	private static function termName( mixed $term ): string {
		if ( is_string( $term ) ) {
			return trim( $term );
		}

		if ( is_object( $term ) ) {
			$vars = get_object_vars( $term );

			if ( isset( $vars['name'] ) && is_string( $vars['name'] ) ) {
				return trim( $vars['name'] );
			}
		}

		return '';
	}

	/**
	 * Default primary taxonomy for a post type, empty when none applies.
	 *
	 * Products default to the configured primary_category_taxonomy
	 * (product_cat out of the box) when that taxonomy is public, attached
	 * to the post type, and has terms on the post. Everything else returns
	 * empty so the caller's existing fallback applies unchanged.
	 *
	 * @param string $postType Post type slug.
	 * @param int    $postId   Post id.
	 * @return string Taxonomy slug or empty string.
	 */
	public static function defaultPrimaryTaxonomy( string $postType, int $postId ): string {
		if ( ! WooGate::active() || 'product' !== $postType || $postId <= 0 ) {
			return '';
		}

		$taxonomy = trim( (string) self::store()->get( 'primary_category_taxonomy', 'product_cat' ) );

		if ( '' === $taxonomy ) {
			return '';
		}

		if ( function_exists( 'get_object_taxonomies' ) ) {
			$attached = get_object_taxonomies( 'product' );

			if ( is_array( $attached ) && ! in_array( $taxonomy, $attached, true ) ) {
				return '';
			}
		}

		if ( function_exists( 'get_taxonomy' ) ) {
			$tax = get_taxonomy( $taxonomy );

			if ( ! is_object( $tax ) ) {
				return '';
			}

			$vars = get_object_vars( $tax );

			if ( empty( $vars['public'] ) ) {
				return '';
			}
		}

		if ( function_exists( 'get_the_terms' ) ) {
			$terms = get_the_terms( $postId, $taxonomy );

			if ( ! is_array( $terms ) || [] === $terms ) {
				return '';
			}
		}

		return $taxonomy;
	}

	/**
	 * Clear memoized state, used by tests.
	 */
	public static function resetCache(): void {
		self::$memo = null;
	}

	/**
	 * Detect the brand taxonomy once.
	 *
	 * The schema lane pin wins when it names a registered taxonomy, so
	 * the token and the schema entity share one configuration. Otherwise
	 * the first registered candidate wins. Unregistered values read as
	 * empty, never as a guess.
	 *
	 * @return string Taxonomy slug or empty string.
	 */
	private static function detect(): string {
		/**
		 * Taxonomy check name, widened so the guard pair stays analyzable.
		 *
		 * @var string
		 */
		$check = 'taxonomy_exists';

		if ( ! function_exists( $check ) || ! is_callable( $check ) ) {
			return '';
		}

		$pinned = trim( (string) ( new WooSchemaSettings() )->get( 'brand_taxonomy', '' ) );

		if ( '' !== $pinned && (bool) call_user_func( $check, $pinned ) ) {
			return $pinned;
		}

		foreach ( self::CANDIDATES as $candidate ) {
			if ( (bool) call_user_func( $check, $candidate ) ) {
				return $candidate;
			}
		}

		return '';
	}

	/**
	 * Settings store, lazily built.
	 *
	 * @return WooSettings The result.
	 */
	private static function store(): WooSettings {
		if ( null === self::$settings ) {
			self::$settings = new WooSettings();
		}

		return self::$settings;
	}
}
