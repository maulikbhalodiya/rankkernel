<?php
/**
 * Fake Woo date object for adapter tests.
 *
 * @package RankKernel
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace RankKernel\Tests\Unit\Support;

/**
 * Fake Woo date object exposing the date() shape.
 */
final class WooAdapterFakeDate {
	/**
	 * Fixed date string returned for any format.
	 *
	 * @var string
	 */
	private readonly string $fixed;

	/**
	 * Constructor.
	 *
	 * @param string $fixed Fixed date string.
	 */
	public function __construct( string $fixed ) {
		$this->fixed = $fixed;
	}

	/**
	 * Format the date, mirroring WC_DateTime::date().
	 *
	 * @param string $format Ignored, the fixed string always returns.
	 * @return string Fixed date string.
	 */
	public function date( string $format ): string { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- mirrors WC_DateTime::date() signature.
		return $this->fixed;
	}
}
