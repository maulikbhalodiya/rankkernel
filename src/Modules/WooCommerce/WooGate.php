<?php
/**
 * WooCommerce gate, single availability check for every consumer bridge.
 *
 * @package RankKernel
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace RankKernel\Modules\WooCommerce;

defined( 'ABSPATH' ) || exit;

use RankKernel\Modules\ModuleEnableMap;

/**
 * Whether the WooCommerce bridges may run on this request.
 *
 * True only when the module is enabled and WooCommerce is active, mirroring
 * the WooCommerceModule boot guards. Memoized per request, so repeated
 * checks from tokens, templates, trails, sitemaps and head tags cost one
 * cached option read and no hooks, no assets and no queries beyond what
 * WordPress already loaded.
 */
final class WooGate {
	/**
	 * Memoized verdict, null until the first check.
	 *
	 * @var bool|null
	 */
	private static ?bool $memo = null;

	/**
	 * No instances.
	 */
	private function __construct() {
	}

	/**
	 * Whether the WooCommerce bridges are active.
	 *
	 * The presence check runs first: with no WooCommerce loaded there is no
	 * option read at all. The enable check reads the same modules map the
	 * module manager reads, normalized the same way, so the two can never
	 * disagree.
	 *
	 * @return bool True only when enabled and WooCommerce is present.
	 */
	public static function active(): bool {
		if ( null !== self::$memo ) {
			return self::$memo;
		}

		if ( ! WooCommerceModule::isWooCommerceActive() ) {
			self::$memo = false;

			return false;
		}

		if ( ! function_exists( 'get_option' ) ) {
			self::$memo = false;

			return false;
		}

		$map = get_option( 'rankkernel_modules', [] );

		if ( ! is_array( $map ) ) {
			self::$memo = false;

			return false;
		}

		self::$memo = in_array( 'woocommerce', ModuleEnableMap::normalizeList( $map ), true );

		return self::$memo;
	}

	/**
	 * Clear the memoized verdict, used by tests.
	 */
	public static function resetCache(): void {
		self::$memo = null;
	}
}
