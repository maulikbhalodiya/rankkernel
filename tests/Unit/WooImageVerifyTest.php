<?php
/**
 * WO-036 verify-only: product images pass the image runtime through unchanged.
 *
 * @package RankKernel
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace RankKernel\Tests\Unit;

use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use RankKernel\Modules\ImageSeo\ImageRuntime;
use RankKernel\Modules\ImageSeo\ImageSeoSettings;
use RankKernel\Modules\WooCommerce\WooGate;

/**
 * WO-036 verify-only test.
 *
 * The image runtime owns no WooCommerce branch: product gallery markup
 * receives exactly the same treatment as any other image (missing alt
 * filled only when the site-wide automation is on, nothing invented when
 * it is off). This locks the verify-only disposition: no Woo-specific
 * image behavior exists to change.
 */
final class WooImageVerifyTest extends TestCase {
	/**
	 * Set up the test fixture.
	 */
	protected function setUp(): void {
		parent::setUp();
		\Brain\Monkey\setUp();

		WooGate::resetCache();

		Functions\when( 'wc_get_product' )->justReturn( false );
		Functions\when( 'get_option' )->alias(
			function ( string $key, mixed $fallback = false ): mixed {
				if ( 'rankkernel_modules' === $key ) {
					return [ 'woocommerce' ];
				}

				if ( 'rankkernel_image_seo_settings' === $key ) {
					return [];
				}

				return $fallback;
			}
		);
	}

	/**
	 * Tear down the test fixture.
	 */
	protected function tearDown(): void {
		WooGate::resetCache();
		\Brain\Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Product gallery HTML passes through byte-identical with automation off.
	 */
	public function test_product_gallery_untouched_when_automation_off(): void {
		$html = '<div class="woocommerce-product-gallery"><img src="https://example.com/uploads/a.jpg" class="wp-image-11" /><img src="https://example.com/uploads/b.jpg" /></div>';

		$runtime = new ImageRuntime( new ImageSeoSettings() );

		$this->assertFalse( ( new ImageSeoSettings() )->isAltAutomationOn() );
		$this->assertSame( $html, $runtime->filterHtml( $html, 'Widget' ) );
	}

	/**
	 * Images with an explicit alt are never refilled, product or not.
	 */
	public function test_explicit_alt_never_refilled(): void {
		$html = '<img src="https://example.com/uploads/a.jpg" alt="" /><img src="https://example.com/uploads/b.jpg" alt="Author description" />';

		$runtime = new ImageRuntime( new ImageSeoSettings() );

		$this->assertSame( $html, $runtime->filterHtml( $html, 'Widget' ) );
	}
}
