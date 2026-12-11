<?php
/**
 * WooCommerce analysis input, short description plus content without double count.
 *
 * @package RankKernel
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace RankKernel\Modules\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Builds the analyzer HTML for products (WO-003).
 *
 * The short description carries the commercial summary while post_content
 * carries the long description, so analysis reads both. The merge feeds a
 * single HTML string, never two counted inputs, and skips the prepend when
 * the content already contains the short description verbatim, so no word
 * is ever counted twice.
 *
 * An explicit HTML override (for example the Elementor save bridge, WO-040)
 * always wins untouched: an outside content store stays the source of truth
 * for its own documents and WooCommerce never appends to it.
 */
final class WooAnalysisInput {
	/**
	 * No instances.
	 */
	private function __construct() {
	}

	/**
	 * HTML source for the analysis run of a post.
	 *
	 * @param int         $postId      Post id.
	 * @param string      $rowContent  Saved post_content.
	 * @param string|null $htmlOverride Explicit HTML source, forwarded as is.
	 * @return string Analysis HTML.
	 */
	public static function htmlFor( int $postId, string $rowContent, ?string $htmlOverride = null ): string {
		if ( null !== $htmlOverride ) {
			return $htmlOverride;
		}

		if ( ! WooGate::active() || $postId <= 0 ) {
			return $rowContent;
		}

		if ( ! self::isProduct( $postId ) ) {
			return $rowContent;
		}

		$short = WooTemplates::shortDescription( $postId );

		if ( '' === $short ) {
			return $rowContent;
		}

		if ( '' !== $rowContent && str_contains( $rowContent, $short ) ) {
			return $rowContent;
		}

		if ( '' === $rowContent ) {
			return $short;
		}

		return $short . "\n\n" . $rowContent;
	}

	/**
	 * Whether a post id is a product.
	 *
	 * @param int $postId Post id.
	 * @return bool True only for the product post type.
	 */
	private static function isProduct( int $postId ): bool {
		if ( ! function_exists( 'get_post_type' ) ) {
			return false;
		}

		return 'product' === get_post_type( $postId );
	}
}
