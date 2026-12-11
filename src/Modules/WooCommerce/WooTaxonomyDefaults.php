<?php
/**
 * WooCommerce taxonomy snippet defaults for product catalogs.
 *
 * @package RankKernel
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace RankKernel\Modules\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Snippet defaults for product category and tag archives (WO-021, WO-037).
 *
 * Product catalog archives default to the term name in the title template
 * and the native term description for the description, both bounded and
 * never invented. The seller, category and page signals (WO-021) resolve
 * from already-loaded objects: no new queries, no invented organization
 * names. Brand taxonomy archives follow the sitemap toggle in WooSettings
 * (WO-022 minimal listing): disabling brand_sitemap drops the brand
 * taxonomy from the sitemap sets while leaving its head output untouched.
 */
final class WooTaxonomyDefaults {
	/**
	 * Product catalog taxonomies covered here.
	 *
	 * @var string[]
	 */
	public const PRODUCT_TAXONOMIES = [ 'product_cat', 'product_tag' ];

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
	}

	/**
	 * Whether a taxonomy is a product catalog taxonomy.
	 *
	 * @param string $taxonomy Taxonomy slug.
	 * @return bool The result.
	 */
	public static function isProductTaxonomy( string $taxonomy ): bool {
		return in_array( $taxonomy, self::PRODUCT_TAXONOMIES, true );
	}

	/**
	 * Title template for a term archive, empty unless overridden here.
	 *
	 * Product catalog archives use the category_title_template setting;
	 * every other taxonomy returns empty so the global title template
	 * applies unchanged.
	 *
	 * @param string $taxonomy Taxonomy slug.
	 * @return string Template or empty string.
	 */
	public static function titleTemplate( string $taxonomy ): string {
		if ( ! WooGate::active() || ! self::isProductTaxonomy( $taxonomy ) ) {
			return '';
		}

		return trim( (string) self::store()->get( 'category_title_template', '' ) );
	}

	/**
	 * Description template for a term archive, empty unless overridden here.
	 *
	 * Precedence on product catalog archives (WO-037): payload
	 * description wins first in HeadRenderer, then this template when
	 * set, then the global description template, then the native term
	 * description. An empty template keeps the global and native chain
	 * untouched. Product pages never reach this branch: the product
	 * description template owns that slot per WO-002 and WO-008.
	 *
	 * @param string $taxonomy Taxonomy slug.
	 * @return string Template or empty string.
	 */
	public static function descriptionTemplate( string $taxonomy ): string {
		if ( ! WooGate::active() || ! self::isProductTaxonomy( $taxonomy ) ) {
			return '';
		}

		return trim( (string) self::store()->get( 'category_description_template', '' ) );
	}

	/**
	 * Native term description, trimmed and bounded, never invented.
	 *
	 * @param int $termId Term id.
	 * @return string Description or empty string.
	 */
	public static function termDescription( int $termId ): string {
		if ( $termId <= 0 || ! function_exists( 'get_term_field' ) ) {
			return '';
		}

		$raw = get_term_field( 'description', $termId );

		if ( ! is_string( $raw ) || '' === trim( $raw ) ) {
			return '';
		}

		if ( function_exists( 'wp_strip_all_tags' ) ) {
			$clean = trim( (string) wp_strip_all_tags( $raw ) );
		} else {
			$clean = trim( strip_tags( $raw ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- fallback when WordPress is not loaded, matching the core excerpt path.
		}

		if ( function_exists( 'mb_strlen' ) && function_exists( 'mb_substr' ) && mb_strlen( $clean ) > 500 ) {
			$clean = trim( mb_substr( $clean, 0, 500 ) );
		}

		return $clean;
	}

	/**
	 * Filter sitemap taxonomy sets for the brand toggle.
	 *
	 * Drops the resolved brand taxonomy from the sets when brand_sitemap
	 * is off. Every other taxonomy passes through untouched, and a closed
	 * gate passes the sets through untouched.
	 *
	 * @param string[] $sets Taxonomy slugs.
	 * @return string[] Filtered slugs.
	 */
	public static function filterSitemapTaxonomies( array $sets ): array {
		if ( ! WooGate::active() ) {
			return $sets;
		}

		if ( true === self::store()->get( 'brand_sitemap', true ) ) {
			return $sets;
		}

		$brand = WooBrandTaxonomy::brandTaxonomy();

		if ( '' === $brand ) {
			return $sets;
		}

		return array_values(
			array_filter(
				$sets,
				static fn ( mixed $taxonomy ): bool => $taxonomy !== $brand
			)
		);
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
