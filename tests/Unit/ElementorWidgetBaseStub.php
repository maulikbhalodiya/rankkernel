<?php
/**
 * Elementor Widget_Base stub for isolated widget unit tests.
 *
 * @package RankKernel
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace RankKernel\Tests\Unit;

/**
 * Minimal Widget_Base surface the breadcrumbs widget uses.
 */
class ElementorWidgetBaseStub {
	/**
	 * Get settings for display.
	 *
	 * @return array<string, mixed> The result.
	 */
	public function get_settings_for_display(): array {
		return [ 'html_tag' => 'nav' ];
	}

	/**
	 * Start a controls section.
	 *
	 * @param mixed $id   Section id.
	 * @param mixed $args Section args.
	 */
	public function start_controls_section( mixed $id = null, mixed $args = null ): void {
		unset( $id, $args );
	}

	/**
	 * Add a control.
	 *
	 * @param mixed $id   Control id.
	 * @param mixed $args Control args.
	 */
	public function add_control( mixed $id = null, mixed $args = null ): void {
		unset( $id, $args );
	}

	/**
	 * End a controls section.
	 */
	public function end_controls_section(): void {
	}
}
