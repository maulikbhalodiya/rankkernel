<?php
/**
 * WooCommerce SEO settings, own option with autoload enabled.
 *
 * @package RankKernel
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace RankKernel\Modules\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Manages the rankkernel_woocommerce option.
 *
 * Small array, read only when the WooCommerce bridges are active (see
 * WooGate), so a disabled module or a site without WooCommerce never pays
 * for it. Follows the SitemapSettings shape: defaults, get, all, set with
 * a fixed whitelist plus clamping, so an oversized or hostile write stays
 * bounded.
 */
final class WooSettings {
	/**
	 * Option name.
	 */
	public const OPTION = 'rankkernel_woocommerce';

	/**
	 * Maximum template length in characters.
	 *
	 * Matches the editor template bounds used elsewhere: templates are
	 * short strings, never documents.
	 */
	public const MAX_TEMPLATE_LENGTH = 500;

	/**
	 * Cached merged settings (defaults plus stored).
	 *
	 * @var array<string, mixed>|null
	 */
	private ?array $cache = null;

	/**
	 * Get default settings.
	 *
	 * Product templates fall back to the short description (WO-002): the
	 * description template resolves the short description first, then the
	 * excerpt, then nothing. Category archives default to the term name
	 * plus the native term description (WO-021, WO-037). Transactional
	 * pages noindex by default (WO-007), empty product archives noindex by
	 * default (WO-022), hidden and out-of-stock products stay listed
	 * unless explicitly opted out (WO-033), the generator tag stays off
	 * unless opted in (WO-032), and the OG gallery stays off unless
	 * explicitly enabled (WO-035). Brand taxonomy itself stays configured
	 * in the schema lane (WooSchemaSettings); the non-graph lane reads
	 * that same value so the token and the schema entity can never name
	 * different brands.
	 *
	 * @return array<string, mixed>
	 */
	public static function defaults(): array {
		return [
			'product_title_template'        => '%%title%% %%sep%% %%sitename%%',
			'product_description_template'  => '%%wc_shortdesc%%',
			'shop_title_template'           => '%%title%% %%sep%% %%sitename%%',
			'shop_description_template'     => '',
			'category_title_template'       => '%%title%% %%sep%% %%sitename%%',
			'category_description_template' => '',
			'primary_category_taxonomy'     => 'product_cat',
			'transactional_noindex'         => true,
			'archive_empty_noindex'         => true,
			'exclude_hidden'                => false,
			'exclude_outofstock'            => false,
			'brand_sitemap'                 => true,
			'generator'                     => false,
			'og_product'                    => true,
			'og_gallery'                    => false,
			'slack_price'                   => true,
		];
	}

	/**
	 * Get a setting value.
	 *
	 * @param string $key      Setting key.
	 * @param mixed  $fallback Fallback if not set.
	 * @return mixed The result.
	 */
	public function get( string $key, mixed $fallback = null ): mixed {
		$all = $this->all();

		if ( array_key_exists( $key, $all ) ) {
			return $all[ $key ];
		}

		return $fallback;
	}

	/**
	 * Get all merged settings.
	 *
	 * @return array<string, mixed>
	 */
	public function all(): array {
		if ( null !== $this->cache ) {
			return $this->cache;
		}

		$stored = function_exists( 'get_option' ) ? get_option( self::OPTION, [] ) : [];

		if ( ! is_array( $stored ) ) {
			$stored = [];
		}

		$this->cache = array_merge( self::defaults(), $stored );

		return $this->cache;
	}

	/**
	 * Update settings with a partial array (whitelisted keys only).
	 *
	 * @param array<string, mixed> $partial Partial settings to merge.
	 * @return bool Whether the update succeeded.
	 */
	public function set( array $partial ): bool {
		$defaults  = self::defaults();
		$sanitized = [];

		foreach ( $partial as $key => $value ) {
			if ( ! array_key_exists( $key, $defaults ) ) {
				continue;
			}

			$sanitized[ $key ] = self::sanitize( $key, $value );
		}

		if ( [] === $sanitized ) {
			return false;
		}

		if ( ! function_exists( 'update_option' ) ) {
			return false;
		}

		$merged = array_merge( $this->all(), $sanitized );

		if ( $merged === $this->all() ) {
			return true;
		}

		if ( ! update_option( self::OPTION, $merged ) ) {
			return false;
		}

		$this->cache = $merged;

		return true;
	}

	/**
	 * Sanitize a single value by key.
	 *
	 * Templates keep their token placeholders intact and cap at
	 * MAX_TEMPLATE_LENGTH. Taxonomy slugs go through sanitize_key. Flags
	 * accept only documented boolean shapes, anything else keeps the
	 * default rather than coercing.
	 *
	 * @param string $key   Setting key.
	 * @param mixed  $value Raw value.
	 * @return mixed Sanitized value.
	 */
	private static function sanitize( string $key, mixed $value ): mixed {
		$defaults = self::defaults();

		if ( is_bool( $defaults[ $key ] ) ) {
			if ( is_bool( $value ) ) {
				return $value;
			}

			if ( is_int( $value ) && ( 0 === $value || 1 === $value ) ) {
				return 1 === $value;
			}

			if ( is_string( $value ) ) {
				$normalized = strtolower( trim( $value ) );

				if ( in_array( $normalized, [ '1', 'true', 'yes', 'on' ], true ) ) {
					return true;
				}

				if ( in_array( $normalized, [ '0', 'false', 'no', 'off', '' ], true ) ) {
					return false;
				}
			}

			return $defaults[ $key ];
		}

		if ( 'primary_category_taxonomy' === $key ) {
			if ( ! is_string( $value ) || '' === trim( $value ) ) {
				return $defaults[ $key ];
			}

			$slug = function_exists( 'sanitize_key' ) ? sanitize_key( $value ) : strtolower( trim( (string) preg_replace( '/[^a-z0-9_\-]/i', '', $value ) ) );

			return '' !== $slug ? $slug : $defaults[ $key ];
		}

		$text = is_scalar( $value ) ? trim( (string) $value ) : '';

		if ( function_exists( 'sanitize_text_field' ) ) {
			$text = sanitize_text_field( $text );
		}

		if ( function_exists( 'mb_strlen' ) && function_exists( 'mb_substr' ) ) {
			if ( mb_strlen( $text ) > self::MAX_TEMPLATE_LENGTH ) {
				$text = trim( mb_substr( $text, 0, self::MAX_TEMPLATE_LENGTH ) );
			}
		} elseif ( strlen( $text ) > self::MAX_TEMPLATE_LENGTH ) {
			$text = trim( substr( $text, 0, self::MAX_TEMPLATE_LENGTH ) );
		}

		return $text;
	}
}
