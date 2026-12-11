<?php
/**
 * Fake Woo product with a brand accessor for adapter tests.
 *
 * @package RankKernel
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace RankKernel\Tests\Unit\Support;

/**
 * Fake Woo product with an explicit brand accessor.
 */
final class WooAdapterFakeBrandedProduct extends WooAdapterFakeProduct {
	/**
	 * Brand value.
	 *
	 * @var string
	 */
	public string $brand = '';

	/**
	 * Brand value.
	 *
	 * @return string Brand.
	 */
	public function get_brand(): string {
		return $this->brand;
	}
}
