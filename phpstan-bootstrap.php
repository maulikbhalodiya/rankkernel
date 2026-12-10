<?php
/**
 * PHPStan bootstrap, stubs WordPress globals for static analysis.
 *
 * @package RankKernel
 * @license GPL-2.0-or-later
 */

// phpcs:ignoreFile

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', '/tmp/' );
}

/*
 * Minimal Elementor API surface for static analysis only. This bootstrap
 * runs inside PHPStan, never in production, so defining these doubles here
 * cannot flip the Elementor presence gates. It models the smallest
 * surface the RankKernel breadcrumbs widget touches, letting PHPStan
 * analyse the widget without Elementor installed. The register() gates in
 * ElementorBreadcrumbsWidget guarantee the real classes exist whenever the
 * widget implementation file parses at runtime.
 */
if ( ! class_exists( 'Elementor\\Widget_Base' ) ) {
	/**
	 * Minimal Elementor widget base class double, analysis only.
	 */
	abstract class Elementor_Widget_Base_Double {
		/**
		 * Get display settings.
		 *
		 * @param mixed $setting_key Optional setting key.
		 * @return mixed Settings array or single value.
		 */
		public function get_settings_for_display( $setting_key = null ) {
			unset( $setting_key );

			return [];
		}

		/**
		 * Start a controls section.
		 *
		 * @param mixed $section_id Section id.
		 * @param mixed $args       Section args.
		 */
		public function start_controls_section( $section_id, $args = [] ): void {
			unset( $section_id, $args );
		}

		/**
		 * Add a control.
		 *
		 * @param mixed $id   Control id.
		 * @param mixed $args Control args.
		 */
		public function add_control( $id, $args = [] ): void {
			unset( $id, $args );
		}

		/**
		 * End a controls section.
		 */
		public function end_controls_section(): void {
		}
	}

	class_alias( 'Elementor_Widget_Base_Double', 'Elementor\\Widget_Base' );
}

if ( ! class_exists( 'Elementor\\Controls_Manager' ) ) {
	/**
	 * Minimal Elementor controls manager double, analysis only.
	 */
	final class Elementor_Controls_Manager_Double {
		/**
		 * Choose control type.
		 *
		 * @var string
		 */
		public const CHOOSE = 'choose';

		/**
		 * Select control type.
		 *
		 * @var string
		 */
		public const SELECT = 'select';

		/**
		 * Switcher control type.
		 *
		 * @var string
		 */
		public const SWITCHER = 'switcher';
	}

	class_alias( 'Elementor_Controls_Manager_Double', 'Elementor\\Controls_Manager' );
}
