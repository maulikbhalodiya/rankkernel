<?php
/**
 * WooCommerce sitemap rules: opt-in exclusions and capped gallery merge.
 *
 * @package RankKernel
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace RankKernel\Modules\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Product sitemap exclusions plus gallery image merge (WO-033, WO-034).
 *
 * Exclusions are opt-in and sitemap-only: hidden products
 * (exclude-from-catalog) and out-of-stock products leave the sitemap only
 * when their toggle is on, and exclusion never implies noindex. The
 * robots payload stays the single noindex authority, so the two decisions
 * can never contradict each other through this path (WO-033: sitemap vs
 * noindex distinct).
 *
 * Both toggles default off, so the default path returns false before any
 * product load: no extra queries unless an exclusion is explicitly asked
 * for. When asked, each product loads once through the memoized adapter.
 *
 * The gallery merge (WO-034) appends resolved gallery URLs after the
 * content images, deduplicated and capped, skipping missing attachments
 * without placeholders.
 */
final class WooSitemapRules {
	/**
	 * Maximum gallery URLs contributed per product.
	 */
	public const MAX_GALLERY_URLS = 10;

	/**
	 * Maximum image URLs per sitemap entry, matching the core provider cap.
	 */
	public const MAX_IMAGES = 100;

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
	 * Whether a product stays out of the sitemap.
	 *
	 * False unless the gate is open, the post is a product, and at least
	 * one opt-in exclusion matches. Never implies noindex.
	 *
	 * @param int $postId Post id.
	 * @return bool True when the product is excluded from the sitemap.
	 */
	public static function isProductExcluded( int $postId ): bool {
		if ( ! WooGate::active() || $postId <= 0 ) {
			return false;
		}

		$excludeHidden = true === self::store()->get( 'exclude_hidden', false );
		$excludeStock  = true === self::store()->get( 'exclude_outofstock', false );

		if ( ! $excludeHidden && ! $excludeStock ) {
			return false;
		}

		if ( function_exists( 'get_post_type' ) && 'product' !== get_post_type( $postId ) ) {
			return false;
		}

		$adapter = WooProductAdapter::from( $postId );

		if ( null === $adapter ) {
			return false;
		}

		if ( $excludeHidden && self::isHiddenFromCatalog( $postId ) ) {
			return true;
		}

		if ( $excludeStock && 'outofstock' === $adapter->getStockStatus() ) {
			return true;
		}

		return false;
	}

	/**
	 * Merge a product gallery into an entry image list, capped.
	 *
	 * Resolution is read-only: each adapter image id resolves through
	 * wp_get_attachment_url, data URIs and external hosts stay out, the
	 * gallery contributes at most MAX_GALLERY_URLS new URLs, and the entry
	 * keeps the provider cap of MAX_IMAGES. An empty result leaves the
	 * input list untouched.
	 *
	 * @param int      $postId   Product id.
	 * @param string[] $existing Entry image URLs so far.
	 * @return string[] Merged, deduplicated, capped image URLs.
	 */
	public static function mergeProductGallery( int $postId, array $existing ): array {
		$existing = array_values(
			array_filter(
				$existing,
				static fn ( mixed $url ): bool => is_string( $url ) && '' !== trim( $url )
			)
		);

		if ( ! WooGate::active() || $postId <= 0 ) {
			return $existing;
		}

		if ( function_exists( 'get_post_type' ) && 'product' !== get_post_type( $postId ) ) {
			return $existing;
		}

		$adapter = WooProductAdapter::from( $postId );

		if ( null === $adapter ) {
			return $existing;
		}

		if ( ! function_exists( 'wp_get_attachment_url' ) ) {
			return $existing;
		}

		$home = function_exists( 'home_url' ) ? (string) home_url( '/' ) : '';
		$host = '' !== $home && function_exists( 'wp_parse_url' )
			? strtolower( (string) wp_parse_url( $home, PHP_URL_HOST ) )
			: '';

		$gallery = [];

		foreach ( $adapter->getImageIds() as $attachmentId ) {
			if ( count( $gallery ) >= self::MAX_GALLERY_URLS ) {
				break;
			}

			$url = wp_get_attachment_url( $attachmentId );

			if ( ! is_string( $url ) || '' === trim( $url ) || str_starts_with( trim( $url ), 'data:' ) ) {
				continue;
			}

			$url = trim( $url );

			if ( '' !== $host && function_exists( 'wp_parse_url' ) ) {
				$srcHost = wp_parse_url( $url, PHP_URL_HOST );

				if ( ! is_string( $srcHost ) || strtolower( $srcHost ) !== $host ) {
					continue;
				}
			}

			$gallery[] = $url;
		}

		if ( [] === $gallery ) {
			return $existing;
		}

		return array_slice( array_values( array_unique( array_merge( $existing, $gallery ) ) ), 0, self::MAX_IMAGES );
	}

	/**
	 * Whether a product is hidden from the catalog.
	 *
	 * Reads the product_visibility taxonomy for the exclude-from-catalog
	 * term. An unavailable taxonomy lookup reads as visible, so the rule
	 * fails closed toward listed.
	 *
	 * @param int $postId Product id.
	 * @return bool True when hidden from the catalog.
	 */
	private static function isHiddenFromCatalog( int $postId ): bool {
		if ( ! function_exists( 'wp_get_post_terms' ) ) {
			return false;
		}

		$terms = wp_get_post_terms( $postId, 'product_visibility', [ 'fields' => 'slugs' ] );

		if ( ! is_array( $terms ) ) {
			return false;
		}

		foreach ( $terms as $term ) {
			if ( 'exclude-from-catalog' === self::visibilitySlug( $term ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Normalized visibility slug for one term shape.
	 *
	 * Accepts slug strings and term objects so the check stays correct
	 * whichever shape the lookup returns. Anything else reads as empty,
	 * never as hidden.
	 *
	 * @param mixed $term Term shape.
	 * @return string Lowercase slug or empty string.
	 */
	private static function visibilitySlug( mixed $term ): string {
		if ( is_string( $term ) ) {
			return strtolower( trim( $term ) );
		}

		if ( is_object( $term ) ) {
			$vars = get_object_vars( $term );

			if ( isset( $vars['slug'] ) && is_string( $vars['slug'] ) ) {
				return strtolower( trim( $vars['slug'] ) );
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
