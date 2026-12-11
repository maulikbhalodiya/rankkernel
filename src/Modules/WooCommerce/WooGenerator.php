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
 * Emits a generator tag naming the WooCommerce version, only when asked.
 *
 * Off by default: no tag, no version disclosure, no output at all. When
 * the generator setting is on, the tag carries the running WooCommerce
 * version from the WC_VERSION constant (or the stored version option when
 * the constant is unavailable), so the tag can never print a stale or
 * invented number.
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
	 * Render the generator tag, no output unless opted in.
	 */
	public static function render(): void {
		$tag = self::tag();

		if ( '' === $tag ) {
			return;
		}

		echo $tag . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped at build time in tag().
	}

	/**
	 * Build the generator tag, empty unless opted in.
	 *
	 * @return string Tag or empty string.
	 */
	public static function tag(): string {
		if ( ! WooGate::active() ) {
			return '';
		}

		if ( true !== self::store()->get( 'generator', false ) ) {
			return '';
		}

		$version = '';

		if ( defined( 'WC_VERSION' ) && is_string( constant( 'WC_VERSION' ) ) ) {
			$version = trim( (string) constant( 'WC_VERSION' ) );
		} elseif ( function_exists( 'get_option' ) ) {
			$stored = get_option( 'woocommerce_version', '' );

			if ( is_string( $stored ) ) {
				$version = trim( $stored );
			}
		}

		$content = '' !== $version ? 'WooCommerce ' . $version : 'WooCommerce';

		if ( function_exists( 'esc_attr' ) ) {
			$content = esc_attr( $content );
		}

		return '<meta name="generator" content="' . $content . '" />';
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
