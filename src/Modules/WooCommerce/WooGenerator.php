<?php
/**
 * WooCommerce generator tag, strictly opt-in (WO-032).
 *
 * @package RankKernel
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace RankKernel\Modules\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * WooCommerce generator cleanup, strictly opt-in (WO-032).
 *
 * Off by default: no output, native tags untouched. When the generator
 * setting is on with the WooCommerce module gate open, the native WooCommerce
 * generator output is removed with no replacement duplicate: WooCommerce
 * 9.4.5 appends its tag through wc_generator_tag() on the
 * get_the_generator_html and get_the_generator_xhtml filters
 * (see wc-template-hooks.php, do not modify WooCommerce), so removing that
 * callback leaves the WordPress core generator and every unrelated plugin
 * generator untouched while the WooCommerce line disappears.
 */
final class WooGenerator {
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
	 * Remove the native WooCommerce generator output, never emit a duplicate.
	 *
	 * Runs at wp_head priority 1 through HeadRenderer, before core
	 * wp_generator (priority 10) builds the tag, so removing the WooCommerce
	 * filter callback here prevents the native WooCommerce line without
	 * touching the WordPress core line or any unrelated plugin output.
	 * Module off or cleanup off leaves every native tag present.
	 */
	public static function render(): void {
		if ( ! WooGate::active() ) {
			return;
		}

		if ( true !== self::store()->get( 'generator', false ) ) {
			return;
		}

		if ( ! function_exists( 'remove_filter' ) ) {
			return;
		}

		remove_filter( 'get_the_generator_html', 'wc_generator_tag', 10 );
		remove_filter( 'get_the_generator_xhtml', 'wc_generator_tag', 10 );
	}

	/**
	 * Build the generator tag, always empty: cleanup removes, never replaces.
	 *
	 * Kept for backward compatibility; the cleanup mode emits no RankKernel
	 * duplicate tag, it only strips the native WooCommerce line.
	 *
	 * @return string Always an empty string.
	 */
	public static function tag(): string {
		return '';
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
