<?php
/**
 * WooCommerce OG product block with Slack price and availability (WO-009, WO-010, WO-035).
 *
 * @package RankKernel
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace RankKernel\Modules\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Emits the product OG block on singular product pages.
 *
 * Slack's unfurler reads the same Open Graph tags every other consumer
 * reads, so WO-009 needs no Slack-specific tags: price, currency and
 * availability ride the product namespace (product:price:amount,
 * product:price:currency, product:availability) plus the SKU as
 * product:retailer_item_id. The block never duplicates og:type, og:title,
 * og:description, og:url or og:image; HeadRenderer owns those.
 *
 * Values come only from the adapter: the price reuses the token's current
 * price figure, availability maps known stock statuses only, and anything
 * unknown is omitted rather than invented. The gallery (WO-035) stays off
 * unless og_gallery is explicitly enabled, and then contributes at most
 * MAX_GALLERY_IMAGES extra og:image tags after the main image.
 */
final class WooOgProduct {
	/**
	 * Maximum extra gallery og:image tags.
	 */
	public const MAX_GALLERY_IMAGES = 4;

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
	 * Render the product block, no output unless the gate is open.
	 *
	 * @param mixed $ctx Request context.
	 */
	public static function render( mixed $ctx ): void {
		$adapter = self::adapterFor( $ctx );

		if ( null === $adapter ) {
			return;
		}

		if ( true !== self::store()->get( 'og_product', true ) ) {
			return;
		}

		$lines = self::lines( $adapter );

		foreach ( $lines as $line ) {
			echo $line . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- every line is escaped at build time in lines().
		}

		self::renderGallery( $adapter );
	}

	/**
	 * Availability label for a stock status, null when unknown.
	 *
	 * Only documented WooCommerce statuses map; anything else is omitted,
	 * never guessed.
	 *
	 * @param string|null $status Stock status.
	 * @return string|null Availability label or null.
	 */
	public static function availabilityFor( ?string $status ): ?string {
		switch ( $status ) {
			case 'instock':
				return 'in stock';
			case 'outofstock':
				return 'out of stock';
			case 'onbackorder':
				return 'available for order';
			default:
				return null;
		}
	}

	/**
	 * Adapter for the current product context, null when none applies.
	 *
	 * @param mixed $ctx Request context.
	 * @return WooProductAdapter|null Adapter or null.
	 */
	private static function adapterFor( mixed $ctx ): ?WooProductAdapter {
		if ( ! WooGate::active() ) {
			return null;
		}

		if ( ! is_object( $ctx ) || ! method_exists( $ctx, 'queriedType' ) || ! method_exists( $ctx, 'queriedId' ) ) {
			return null;
		}

		if ( 'post' !== $ctx->queriedType() ) {
			return null;
		}

		$postId = $ctx->queriedId();

		if ( $postId <= 0 ) {
			return null;
		}

		if ( function_exists( 'get_post_type' ) && 'product' !== get_post_type( $postId ) ) {
			return null;
		}

		return WooProductAdapter::from( $postId );
	}

	/**
	 * Build the escaped product meta lines.
	 *
	 * The price line needs both a figure and a valid currency; a missing
	 * or invalid currency drops the whole price rather than printing a
	 * unitless amount. Slack reads the same tags, so slack_price off drops
	 * the price and availability lines while keeping the SKU line.
	 *
	 * @param WooProductAdapter $adapter Product adapter.
	 * @return string[] Escaped meta lines.
	 */
	private static function lines( WooProductAdapter $adapter ): array {
		$lines          = [];
		$withPriceBlock = true === self::store()->get( 'slack_price', true );

		if ( $withPriceBlock ) {
			$price    = WooTokenResolver::currentPrice( $adapter );
			$currency = $adapter->getCurrency();

			if ( null !== $price ) {
				if ( function_exists( 'esc_attr' ) ) {
					$price = esc_attr( $price );
				}

				$lines[] = '<meta property="product:price:amount" content="' . $price . '" />';

				if ( null !== $currency ) {
					$currency = function_exists( 'esc_attr' ) ? esc_attr( $currency ) : $currency;

					$lines[] = '<meta property="product:price:currency" content="' . $currency . '" />';
				}
			}

			$availability = self::availabilityFor( $adapter->getStockStatus() );

			if ( null !== $availability ) {
				if ( function_exists( 'esc_attr' ) ) {
					$availability = esc_attr( $availability );
				}

				$lines[] = '<meta property="product:availability" content="' . $availability . '" />';
			}
		}

		$sku = $adapter->getSku();

		if ( null !== $sku && '' !== $sku ) {
			if ( function_exists( 'esc_attr' ) ) {
				$sku = esc_attr( $sku );
			}

			$lines[] = '<meta property="product:retailer_item_id" content="' . $sku . '" />';
		}

		return $lines;
	}

	/**
	 * Render gated gallery og:image tags, none unless explicitly enabled.
	 *
	 * The main image (first adapter id) is already emitted by HeadRenderer,
	 * so the gallery starts after it and contributes at most
	 * MAX_GALLERY_IMAGES further tags. Missing attachments resolve to no
	 * URL and are skipped.
	 *
	 * @param WooProductAdapter $adapter Product adapter.
	 */
	private static function renderGallery( WooProductAdapter $adapter ): void {
		if ( true !== self::store()->get( 'og_gallery', false ) ) {
			return;
		}

		if ( ! function_exists( 'wp_get_attachment_image_url' ) ) {
			return;
		}

		$count = 0;

		foreach ( array_slice( $adapter->getImageIds(), 1 ) as $attachmentId ) {
			if ( $count >= self::MAX_GALLERY_IMAGES ) {
				break;
			}

			$url = wp_get_attachment_image_url( $attachmentId, 'large' );

			if ( ! is_string( $url ) || '' === trim( $url ) ) {
				continue;
			}

			$escaped = function_exists( 'esc_url' ) ? esc_url( trim( $url ) ) : trim( $url );

			if ( '' === $escaped ) {
				continue;
			}

			echo '<meta property="og:image" content="' . $escaped . '" />' . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped by esc_url() above, matching the HeadRenderer pattern.
			++$count;
		}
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
