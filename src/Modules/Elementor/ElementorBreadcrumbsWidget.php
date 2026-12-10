<?php
/**
 * Elementor breadcrumbs widget, native Elementor widget wrapper.
 *
 * @package RankKernel
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace RankKernel\Modules\Elementor;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the native RankKernel breadcrumbs Elementor widget.
 *
 * The widget renders through the existing TrailBuilder and Renderer via
 * the shared rankkernel_get_breadcrumbs() template tag, so the editor
 * preview and the frontend share one canonical trail. Controls are
 * alignment and html_tag only. When the breadcrumbs module is off or
 * Elementor is absent, nothing registers and nothing can fatal.
 */
final class ElementorBreadcrumbsWidget {
	/**
	 * Widget name.
	 */
	public const WIDGET_NAME = 'rankkernel-breadcrumbs';

	/**
	 * Register the widgets hook, gated on Elementor presence.
	 */
	public function register(): void {
		if ( ! ElementorModule::isElementorActive() ) {
			return;
		}

		if ( ! class_exists( '\Elementor\Widget_Base' ) ) {
			return;
		}

		add_action( 'elementor/widgets/register', [ $this, 'registerWidget' ] );
	}

	/**
	 * Register the widget with the Elementor widgets manager.
	 *
	 * The implementation file loads here, after the presence check, so
	 * the Widget_Base parent is guaranteed to exist at parse time.
	 *
	 * @param mixed $widgets_manager Elementor widgets manager.
	 */
	public function registerWidget( mixed $widgets_manager ): void {
		if ( ! is_object( $widgets_manager ) || ! method_exists( $widgets_manager, 'register' ) ) {
			return;
		}

		if ( ! class_exists( '\Elementor\Widget_Base' ) ) {
			return;
		}

		if ( ! class_exists( RankKernelElementorBreadcrumbsWidget::class, false ) ) {
			require_once __DIR__ . '/RankKernelElementorBreadcrumbsWidget.php';
		}

		$widgets_manager->register( new RankKernelElementorBreadcrumbsWidget() );
	}
}
