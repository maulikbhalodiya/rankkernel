<?php
/**
 * WooCommerce product token values (wc_price, wc_sku, wc_shortdesc, wc_brand).
 *
 * @package RankKernel
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace RankKernel\Modules\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Resolves the wc_* tokens TagsReplacer delegates to.
 *
 * Current price semantics (WO-004): the sale price wins when the product
 * reports its current price as the sale price (an active sale), otherwise
 * the current price wins, otherwise the regular price. Zero is a valid
 * price, missing reads as empty, never zero.
 *
 * DOCUMENTED CHOICE for variable products: a single token cannot carry a
 * range, so wc_price resolves to the minimum available variant price. The
 * range display belongs to the theme template, not to a metadata token.
 * When no variant carries a price, the parent current price applies, then
 * nothing. Availability and variant detail are never invented here.
 */
final class WooTokenResolver {
	/**
	 * Tokens this resolver answers, without the surrounding %%.
	 *
	 * @var string[]
	 */
	public const TOKENS = [ 'wc_price', 'wc_sku', 'wc_shortdesc', 'wc_brand' ];

	/**
	 * No instances.
	 */
	private function __construct() {
	}

	/**
	 * Whether a token name belongs to this resolver.
	 *
	 * @param string $token Token name without %%.
	 * @return bool True for wc_* tokens answered here.
	 */
	public static function handles( string $token ): bool {
		return in_array( $token, self::TOKENS, true );
	}

	/**
	 * Resolve one wc_* token for a post id.
	 *
	 * Returns an empty string whenever the gate is closed, the post is not
	 * a product, or the value is missing, so a token never leaks an
	 * unrelated post's data and never prints a placeholder.
	 *
	 * @param string $token  Token name without %%.
	 * @param int    $postId Product id.
	 * @return string Resolved value or empty string.
	 */
	public static function resolve( string $token, int $postId ): string {
		if ( ! self::handles( $token ) || $postId <= 0 || ! WooGate::active() ) {
			return '';
		}

		if ( ! self::isProduct( $postId ) ) {
			return '';
		}

		$adapter = WooProductAdapter::from( $postId );

		if ( null === $adapter ) {
			return '';
		}

		switch ( $token ) {
			case 'wc_price':
				return self::currentPrice( $adapter ) ?? '';
			case 'wc_sku':
				return $adapter->getSku() ?? '';
			case 'wc_shortdesc':
				return WooTemplates::shortDescription( $postId );
			case 'wc_brand':
				return WooBrandTaxonomy::brandFor( $postId, $adapter );
		}

		return '';
	}

	/**
	 * Current price for an adapter: sale when active, else current, else regular.
	 *
	 * Variable products resolve to the minimum available variant price (see
	 * the class docblock for the documented choice). Public so the OG and
	 * Slack product block reuses the exact same figure the token prints.
	 *
	 * @param WooProductAdapter $adapter Product adapter.
	 * @return string|null Numeric price string or null when missing.
	 */
	public static function currentPrice( WooProductAdapter $adapter ): ?string {
		if ( 'variable' === $adapter->getType() ) {
			$minimum = self::minimumVariantPrice( $adapter );

			if ( null !== $minimum ) {
				return $minimum;
			}
		}

		$current = $adapter->getPrice();
		$sale    = $adapter->getSalePrice();
		$regular = $adapter->getRegularPrice();

		if ( null !== $sale && ( $current === $sale || null === $regular ) ) {
			return $sale;
		}

		if ( null !== $current ) {
			return $current;
		}

		return $regular;
	}

	/**
	 * Minimum numeric price across resolved variants, null when none prices.
	 *
	 * Variants resolve through the adapter's bounded, memoized accessor, so
	 * no bulk load happens here beyond what the adapter already bounds.
	 *
	 * @param WooProductAdapter $adapter Product adapter.
	 * @return string|null Minimum price or null.
	 */
	private static function minimumVariantPrice( WooProductAdapter $adapter ): ?string {
		$minimum = null;

		foreach ( $adapter->getVariants() as $variant ) {
			$price = isset( $variant['price'] ) ? $variant['price'] : null;

			if ( ! is_string( $price ) || '' === $price || ! is_numeric( $price ) ) {
				continue;
			}

			if ( null === $minimum || (float) $price < (float) $minimum ) {
				$minimum = $price;
			}
		}

		return $minimum;
	}

	/**
	 * Whether a post id is a product on a true product page.
	 *
	 * The post type check alone is not enough: on a term archive the
	 * queried id is a term id, and a colliding numeric product id would
	 * read as a product through get_post_type() alone. When the
	 * is_product() conditional tag exists the detector verdict is
	 * required as well, so archives never resolve wc_* tokens for a
	 * colliding term id.
	 *
	 * @param int $postId Post id.
	 * @return bool True only for the product post type on a product page when the tag exists.
	 */
	private static function isProduct( int $postId ): bool {
		if ( ! function_exists( 'get_post_type' ) ) {
			return false;
		}

		if ( 'product' !== get_post_type( $postId ) ) {
			return false;
		}

		/**
		 * Conditional tag name, widened so the guard pair stays analyzable.
		 *
		 * @var string
		 */
		$tag = 'is_product';

		if ( function_exists( $tag ) && is_callable( $tag ) ) {
			return WooProductDetector::isProduct();
		}

		return true;
	}
}
