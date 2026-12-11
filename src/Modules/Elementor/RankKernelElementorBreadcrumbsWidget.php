<?php
/**
 * Native Elementor breadcrumbs widget implementation.
 *
 * @package RankKernel
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace RankKernel\Modules\Elementor;

defined( 'ABSPATH' ) || exit;

/**
 * Native Elementor breadcrumbs widget.
 *
 * Loaded only through ElementorBreadcrumbsWidget::registerWidget(), which
 * verifies Elementor presence first, so this file never parses when
 * Elementor is absent. Renders through the shared breadcrumb template
 * tag, so frontend and editor preview share one canonical trail.
 *
 * Every Elementor API call below ignores static analysis: the parent
 * class and Controls_Manager exist only when Elementor is installed.
 */
final class RankKernelElementorBreadcrumbsWidget extends \Elementor\Widget_Base {
	/**
	 * Get the widget name.
	 *
	 * @return string The result.
	 */
	public function get_name(): string {
		return ElementorBreadcrumbsWidget::WIDGET_NAME;
	}

	/**
	 * Get the widget title.
	 *
	 * @return string The result.
	 */
	public function get_title(): string {
		return __( 'RankKernel Breadcrumbs', 'rankkernel' );
	}

	/**
	 * Get the widget icon.
	 *
	 * @return string The result.
	 */
	public function get_icon(): string {
		return 'eicon-product-breadcrumbs';
	}

	/**
	 * Get the widget categories.
	 *
	 * @return string[] The result.
	 */
	public function get_categories(): array {
		return [ 'general' ];
	}

	/**
	 * Get the widget keywords.
	 *
	 * @return string[] The result.
	 */
	public function get_keywords(): array {
		return [ 'rankkernel', 'breadcrumbs', 'trail' ];
	}

	/**
	 * Register the alignment and html_tag controls.
	 */
	protected function register_controls(): void {
		$this->start_controls_section(
			'rankkernel_breadcrumbs_section',
			[
				'label' => __( 'Breadcrumbs', 'rankkernel' ),
			]
		);

		$this->add_control(
			'alignment',
			[
				'label'     => __( 'Alignment', 'rankkernel' ),
				'type'      => \Elementor\Controls_Manager::CHOOSE,
				'default'   => 'left',
				'options'   => [
					'left'   => [
						'title' => __( 'Left', 'rankkernel' ),
						'icon'  => 'eicon-text-align-left',
					],
					'center' => [
						'title' => __( 'Center', 'rankkernel' ),
						'icon'  => 'eicon-text-align-center',
					],
					'right'  => [
						'title' => __( 'Right', 'rankkernel' ),
						'icon'  => 'eicon-text-align-right',
					],
				],
				'selectors' => [
					'{{WRAPPER}} .rk-breadcrumbs' => 'text-align: {{VALUE}};',
				],
			]
		);

		$this->add_control(
			'html_tag',
			[
				'label'   => __( 'HTML Tag', 'rankkernel' ),
				'type'    => \Elementor\Controls_Manager::SELECT,
				'default' => 'nav',
				'options' => [
					'nav' => 'nav',
					'div' => 'div',
				],
			]
		);

		$this->end_controls_section();
	}

	/**
	 * Render the widget, frontend and editor preview share this path.
	 */
	protected function render(): void {
		$settings = $this->get_settings_for_display();
		$settings = is_array( $settings ) ? $settings : [];

		$tag = isset( $settings['html_tag'] ) && 'div' === $settings['html_tag'] ? 'div' : 'nav';

		$args = [
			'wrap_before' => '<' . $tag . ' class="rk-elementor-breadcrumbs">',
			'wrap_after'  => '</' . $tag . '>',
		];

		if ( function_exists( 'RankKernel\Modules\Breadcrumbs\rankkernel_get_breadcrumbs' ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- template tag sanitizes its own HTML through sanitize_breadcrumb_html().
			echo \RankKernel\Modules\Breadcrumbs\rankkernel_get_breadcrumbs( $args );
		}
	}
}
