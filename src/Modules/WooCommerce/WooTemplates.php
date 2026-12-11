<?php
/**
 * WooCommerce product and shop templates with short description fallback.
 *
 * @package RankKernel
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace RankKernel\Modules\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Product and shop template sources (WO-002, WO-005, WO-008).
 *
 * The product description template defaults to %%wc_shortdesc%%, and the
 * description fallback chain is payload description, then the template
 * resolution, then the short description, then the excerpt (WO-008). The
 * short description is the product post excerpt, read only and capped, so
 * a missing short description reads as empty and never invents text.
 */
final class WooTemplates {
	/**
	 * Maximum short description length in characters.
	 */
	public const MAX_SHORTDESC_LENGTH = 500;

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
	 * Product title template, empty unless the gate is open for a product.
	 *
	 * @param int $postId Queried post id.
	 * @return string Template or empty string.
	 */
	public static function titleTemplate( int $postId ): string {
		if ( ! WooGate::active() || ! self::isProduct( $postId ) ) {
			return '';
		}

		$template = (string) self::store()->get( 'product_title_template', '' );

		return trim( $template );
	}

	/**
	 * Product description template, empty unless the gate is open for a product.
	 *
	 * Precedence on product pages (WO-002, WO-008): payload description
	 * wins first in HeadRenderer, then this template when set, then the
	 * short description fallback, then the excerpt. Taxonomy archives
	 * never reach this branch: WooTaxonomyDefaults::descriptionTemplate()
	 * owns the term template per WO-037, then the global template, then
	 * the native term description.
	 *
	 * @param int $postId Queried post id.
	 * @return string Template or empty string.
	 */
	public static function descriptionTemplate( int $postId ): string {
		if ( ! WooGate::active() || ! self::isProduct( $postId ) ) {
			return '';
		}

		$template = (string) self::store()->get( 'product_description_template', '' );

		return trim( $template );
	}

	/**
	 * Shop page title template, empty unless the gate is open for the shop.
	 *
	 * @return string Template or empty string.
	 */
	public static function shopTitleTemplate(): string {
		if ( ! WooGate::active() || ! WooShopResolver::isShopPage() ) {
			return '';
		}

		return trim( (string) self::store()->get( 'shop_title_template', '' ) );
	}

	/**
	 * Shop page description template, empty unless the gate is open for the shop.
	 *
	 * @return string Template or empty string.
	 */
	public static function shopDescriptionTemplate(): string {
		if ( ! WooGate::active() || ! WooShopResolver::isShopPage() ) {
			return '';
		}

		return trim( (string) self::store()->get( 'shop_description_template', '' ) );
	}

	/**
	 * Short description for a product, empty when none resolves.
	 *
	 * Reads the product post excerpt only, strips tags, trims, and caps at
	 * MAX_SHORTDESC_LENGTH on a word boundary. A missing excerpt reads as
	 * empty, never as generated text.
	 *
	 * @param int $postId Product id.
	 * @return string Short description or empty string.
	 */
	public static function shortDescription( int $postId ): string {
		if ( $postId <= 0 || ! function_exists( 'get_post_field' ) ) {
			return '';
		}

		$raw = get_post_field( 'post_excerpt', $postId );

		if ( ! is_string( $raw ) || '' === trim( $raw ) ) {
			return '';
		}

		if ( function_exists( 'wp_strip_all_tags' ) ) {
			$clean = wp_strip_all_tags( $raw );
		} else {
			$clean = strip_tags( $raw ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- fallback when WordPress is not loaded, matching the core excerpt path.
		}

		$clean = trim( (string) preg_replace( '/\s+/', ' ', $clean ) );

		if ( '' === $clean ) {
			return '';
		}

		if ( function_exists( 'mb_strlen' ) && function_exists( 'mb_substr' ) ) {
			if ( mb_strlen( $clean ) <= self::MAX_SHORTDESC_LENGTH ) {
				return $clean;
			}

			$trimmed   = mb_substr( $clean, 0, self::MAX_SHORTDESC_LENGTH );
			$lastSpace = mb_strrpos( $trimmed, ' ' );

			if ( false !== $lastSpace && $lastSpace > 100 ) {
				$trimmed = mb_substr( $trimmed, 0, (int) $lastSpace );
			}

			return trim( $trimmed );
		}

		if ( strlen( $clean ) <= self::MAX_SHORTDESC_LENGTH ) {
			return $clean;
		}

		$trimmed   = substr( $clean, 0, self::MAX_SHORTDESC_LENGTH );
		$lastSpace = strrpos( $trimmed, ' ' );

		if ( false !== $lastSpace && $lastSpace > 100 ) {
			$trimmed = substr( $trimmed, 0, $lastSpace );
		}

		return trim( $trimmed );
	}

	/**
	 * Description fallback for a product: short description or empty.
	 *
	 * The caller (HeadRenderer) tries the payload and the template first;
	 * this supplies the short description step, and the caller's excerpt
	 * fallback stays the last resort (WO-008).
	 *
	 * @param int $postId Product id.
	 * @return string Short description or empty string.
	 */
	public static function fallbackDescription( int $postId ): string {
		if ( ! WooGate::active() || ! self::isProduct( $postId ) ) {
			return '';
		}

		return self::shortDescription( $postId );
	}

	/**
	 * Whether a post id is a product on a true product page.
	 *
	 * The post type check alone is not enough: on a term archive the
	 * queried id is a term id, and a colliding numeric product id would
	 * read as a product through get_post_type() alone. When the
	 * is_product() conditional tag exists the detector verdict is
	 * required as well, so archives never borrow product templates.
	 *
	 * @param int $postId Post id.
	 * @return bool True only for the product post type on a product page when the tag exists.
	 */
	private static function isProduct( int $postId ): bool {
		if ( $postId <= 0 || ! function_exists( 'get_post_type' ) ) {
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
