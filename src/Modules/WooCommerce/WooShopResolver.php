<?php
/**
 * WooCommerce shop page resolver, the shop paper source (WO-005).
 *
 * @package RankKernel
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace RankKernel\Modules\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Resolves the WooCommerce shop page without touching options or rewrites.
 *
 * The shop page id comes from wc_get_page_id('shop') only, falling back to
 * the wc_shop_page_id option read when the function is unavailable (for
 * example in unit contexts). Nothing here writes, nothing registers
 * rewrite rules, and a missing shop page reads as zero everywhere.
 */
final class WooShopResolver {
	/**
	 * Memoized shop page id, null until the first lookup.
	 *
	 * @var int|null
	 */
	private static ?int $memo = null;

	/**
	 * No instances.
	 */
	private function __construct() {
	}

	/**
	 * Shop page id, zero when WooCommerce names none.
	 *
	 * @return int Shop page id or zero.
	 */
	public static function shopPageId(): int {
		if ( null !== self::$memo ) {
			return self::$memo;
		}

		self::$memo = self::lookup();

		return self::$memo;
	}

	/**
	 * Whether the current request is the shop page.
	 *
	 * Prefers is_shop() when available, falls back to comparing the
	 * queried id against the shop page id. False when WooCommerce is
	 * absent.
	 *
	 * @return bool The result.
	 */
	public static function isShopPage(): bool {
		/**
		 * Conditional tag name, widened so the guard pair stays analyzable.
		 *
		 * @var string
		 */
		$tag = 'is_shop';

		if ( function_exists( $tag ) && is_callable( $tag ) ) {
			return (bool) call_user_func( $tag );
		}

		$shopId = self::shopPageId();

		if ( 0 >= $shopId || ! function_exists( 'get_queried_object_id' ) ) {
			return false;
		}

		return (int) get_queried_object_id() === $shopId;
	}

	/**
	 * Shop crumb for a singular trail, null when none applies.
	 *
	 * Returns a label and URL pair for the caller to wrap; the resolver
	 * never depends on the breadcrumbs module. Null when the gate is
	 * closed, the post is not a product, or the shop page is missing or is
	 * the product itself.
	 *
	 * @param array{id?: int, type?: string, title?: string, parent?: int} $post Post shape.
	 * @return array{label: string, url: string}|null Crumb or null.
	 */
	public static function shopCrumb( array $post ): ?array {
		if ( ! WooGate::active() ) {
			return null;
		}

		if ( ( $post['type'] ?? '' ) !== 'product' ) {
			return null;
		}

		$shopId = self::shopPageId();

		if ( 0 >= $shopId || (int) ( $post['id'] ?? 0 ) === $shopId ) {
			return null;
		}

		$label = '';
		$url   = '';

		if ( function_exists( 'get_the_title' ) ) {
			$title = get_the_title( $shopId );

			if ( is_string( $title ) && '' !== trim( $title ) ) {
				$label = trim( $title );
			}
		}

		if ( '' === $label ) {
			$label = 'Shop';
		}

		if ( function_exists( 'get_permalink' ) ) {
			$link = get_permalink( $shopId );

			if ( is_string( $link ) && '' !== $link ) {
				$url = $link;
			}
		}

		return [
			'label' => $label,
			'url'   => $url,
		];
	}

	/**
	 * Clear the memoized shop page id, used by tests.
	 */
	public static function resetCache(): void {
		self::$memo = null;
	}

	/**
	 * Look up the shop page id once.
	 *
	 * @return int Shop page id or zero.
	 */
	private static function lookup(): int {
		/**
		 * Page lookup name, widened so the guard pair stays analyzable.
		 *
		 * @var string
		 */
		$lookup = 'wc_get_page_id';

		if ( function_exists( $lookup ) && is_callable( $lookup ) ) {
			$id = call_user_func( $lookup, 'shop' );

			return is_numeric( $id ) && (int) $id > 0 ? (int) $id : 0;
		}

		if ( function_exists( 'get_option' ) ) {
			$id = get_option( 'woocommerce_shop_page_id', 0 );

			return is_numeric( $id ) && (int) $id > 0 ? (int) $id : 0;
		}

		return 0;
	}
}
