<?php
/**
 * Elementor widgets manager double for widget unit tests.
 *
 * @package RankKernel
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace RankKernel\Tests\Unit;

/**
 * Records registered widget names.
 */
final class ElementorWidgetsManagerDouble {
	/**
	 * Registered widget names.
	 *
	 * @var array<int, string>
	 */
	public array $registered = [];

	/**
	 * Register a widget.
	 *
	 * @param object $widget Widget instance.
	 */
	public function register( object $widget ): void {
		$this->registered[] = method_exists( $widget, 'get_name' ) ? (string) $widget->get_name() : get_class( $widget );
	}
}
