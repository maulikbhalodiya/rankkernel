<?php
/**
 * WooCommerce product page detector.
 *
 * @package RankKernel
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace RankKernel\Modules\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Function-guarded wrapper around WooCommerce conditional tags.
 *
 * Every lookup guards on function availability first so the optional Woo
 * dependency stays invisible when Woo is absent, and the per-request memo
 * keeps repeated checks on one page load to a single guarded call.
 */
final class WooProductDetector {
	/**
	 * Memoized is_product verdict for this request.
	 *
	 * @var bool|null
	 */
	private static ?bool $productMemo = null;

	/**
	 * No instances.
	 */
	private function __construct() {
	}

	/**
	 * Whether WooCommerce itself is loaded.
	 *
	 * @return bool True only when the WooCommerce class is already loaded.
	 */
	public static function isWooAvailable(): bool {
		return class_exists( 'WooCommerce', false );
	}

	/**
	 * Whether the current request is a WooCommerce product page.
	 *
	 * Wraps is_product() behind function guards and memoizes the verdict
	 * for the rest of the request. Returns false when Woo is absent.
	 *
	 * @return bool True only when is_product() exists and reports true.
	 */
	public static function isProduct(): bool {
		if ( null !== self::$productMemo ) {
			return self::$productMemo;
		}

		/**
		 * Conditional tag name, widened so the guard pair stays analyzable.
		 *
		 * @var string
		 */
		$tag = 'is_product';

		if ( ! function_exists( $tag ) || ! is_callable( $tag ) ) {
			self::$productMemo = false;

			return false;
		}

		self::$productMemo = (bool) call_user_func( $tag );

		return self::$productMemo;
	}

	/**
	 * Clear the per-request memo, used by tests.
	 */
	public static function clearCache(): void {
		self::$productMemo = null;
	}
}
