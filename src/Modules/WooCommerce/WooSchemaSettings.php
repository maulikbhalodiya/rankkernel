<?php
/**
 * WooCommerce schema settings store.
 *
 * @package RankKernel
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace RankKernel\Modules\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Stores the WooCommerce schema enrichment settings.
 *
 * Small array, read once per request when the schema piece runs, so the
 * option uses autoload. Unknown keys are dropped on write; every value
 * is normalized through an explicit allowlist so no truthy string such
 * as "off" can ever enable boolean behavior and no invented identifier
 * source can ever feed the GTIN reader.
 *
 * Brand chain (payload always wins above this store): custom brand,
 * then the brand taxonomy term, then the adapter brand. Manufacturer
 * and retailer hold factual names only and are never inferred.
 */
final class WooSchemaSettings {
	/**
	 * Option name.
	 */
	public const OPTION = 'rankkernel_woo_schema_settings';

	/**
	 * Maximum brand, manufacturer, and retailer name length.
	 */
	public const MAX_NAME_LENGTH = 200;

	/**
	 * Maximum attribute keys kept in the allowlist.
	 */
	public const MAX_ALLOWLIST = 20;

	/**
	 * Maximum single attribute key length.
	 */
	public const MAX_KEY_LENGTH = 60;

	/**
	 * Meta keys allowed as a GTIN source.
	 *
	 * MPN keys are deliberately absent: an MPN must never validate as a
	 * GTIN, so no MPN shaped value can reach the GTIN reader through
	 * this setting. An empty string disables meta GTIN reads.
	 *
	 * @var string[]
	 */
	public const GTIN_KEYS = [
		'',
		'_global_unique_id',
		'_gtin',
		'_gtin8',
		'_gtin12',
		'_gtin13',
		'_gtin14',
		'_isbn',
		'gtin',
	];

	/**
	 * Fixed setting keys.
	 *
	 * @var string[]
	 */
	private const FIXED_KEYS = [
		'brand_taxonomy',
		'custom_brand',
		'manufacturer',
		'retailer',
		'gtin_meta_key',
		'isbn_to_book',
		'attribute_allowlist',
	];

	/**
	 * Cached merged settings.
	 *
	 * @var array<string, mixed>|null
	 */
	private ?array $cache = null;

	/**
	 * Get default settings.
	 *
	 * Enrichment stays conservative by default: no custom brand, no
	 * factual names, the native Woo global unique id as the GTIN source,
	 * no ISBN to Book rewrite, and an empty attribute allowlist so no
	 * variesBy claim is made before the merchant opts in.
	 *
	 * @return array<string, mixed>
	 */
	public static function defaults(): array {
		return [
			'brand_taxonomy'      => 'product_brand',
			'custom_brand'        => '',
			'manufacturer'        => '',
			'retailer'            => '',
			'gtin_meta_key'       => '_global_unique_id',
			'isbn_to_book'        => false,
			'attribute_allowlist' => [],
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

		$defaults = self::defaults();
		$merged   = array_merge( $defaults, $stored );

		// Normalize on read as well as on write: a tampered or imported row
		// must never reach a call site as an array or an enabled looking
		// string. Unknown keys are dropped.
		$this->cache = [
			'brand_taxonomy'      => self::sanitizeTaxonomy( $merged['brand_taxonomy'] ?? null ) ?? $defaults['brand_taxonomy'],
			'custom_brand'        => self::sanitizeName( $merged['custom_brand'] ?? null ),
			'manufacturer'        => self::sanitizeName( $merged['manufacturer'] ?? null ),
			'retailer'            => self::sanitizeName( $merged['retailer'] ?? null ),
			'gtin_meta_key'       => self::sanitizeGtinKey( $merged['gtin_meta_key'] ?? null ) ?? $defaults['gtin_meta_key'],
			'isbn_to_book'        => true === self::normalizeBool( $merged['isbn_to_book'] ?? null ),
			'attribute_allowlist' => self::sanitizeAllowlist( $merged['attribute_allowlist'] ?? null ),
		];

		return $this->cache;
	}

	/**
	 * Validate a candidate settings array without writing anything.
	 *
	 * Returns a list of human-readable, translatable error strings, empty
	 * when the input is acceptable.
	 *
	 * @param mixed $input Candidate settings.
	 * @return string[] Error messages, empty when valid.
	 */
	public function validate( mixed $input ): array {
		if ( ! is_array( $input ) ) {
			return [ __( 'WooCommerce schema settings must be an object.', 'rankkernel' ) ];
		}

		$errors = [];

		foreach ( $input as $key => $value ) {
			if ( ! is_string( $key ) || ! in_array( $key, self::FIXED_KEYS, true ) ) {
				continue;
			}

			$message = $this->validateField( $key, $value );

			if ( null !== $message ) {
				$errors[] = $message;
			}
		}

		return $errors;
	}

	/**
	 * Update settings with a partial array.
	 *
	 * Unknown keys are dropped. Invalid values are dropped and reported
	 * through validate(); set() itself never throws. The partial is merged
	 * over the stored values.
	 *
	 * @param array<string, mixed> $partial Partial settings to merge.
	 * @return bool Whether anything was saved.
	 */
	public function set( array $partial ): bool {
		$sanitized = [];

		foreach ( $partial as $key => $value ) {
			if ( ! is_string( $key ) || ! in_array( $key, self::FIXED_KEYS, true ) ) {
				continue;
			}

			$clean = $this->sanitize( $key, $value );

			if ( null !== $clean ) {
				$sanitized[ $key ] = $clean;
			}
		}

		if ( [] === $sanitized ) {
			return false;
		}

		$merged = array_merge( $this->all(), $sanitized );

		if ( ! function_exists( 'update_option' ) ) {
			return false;
		}

		update_option( self::OPTION, $merged, true );

		$this->cache = $merged;

		return true;
	}

	/**
	 * Validate a single field, returning an error message or null.
	 *
	 * @param string $key   Field key.
	 * @param mixed  $value Candidate value.
	 * @return string|null Error message or null when acceptable.
	 */
	private function validateField( string $key, mixed $value ): ?string {
		if ( 'isbn_to_book' === $key ) {
			if ( null === self::normalizeBool( $value ) ) {
				return sprintf(
					/* translators: %s: setting name. */
					__( 'WooCommerce schema setting %s must be a boolean value.', 'rankkernel' ),
					$key
				);
			}

			return null;
		}

		if ( 'brand_taxonomy' === $key ) {
			if ( null === self::sanitizeTaxonomy( $value ) ) {
				return sprintf(
					/* translators: %s: setting name. */
					__( 'WooCommerce schema setting %s must be a taxonomy slug.', 'rankkernel' ),
					$key
				);
			}

			return null;
		}

		if ( 'gtin_meta_key' === $key ) {
			if ( null === self::sanitizeGtinKey( $value ) ) {
				return sprintf(
					/* translators: %s: setting name. */
					__( 'WooCommerce schema setting %s must be a known GTIN meta key.', 'rankkernel' ),
					$key
				);
			}

			return null;
		}

		if ( 'attribute_allowlist' === $key ) {
			if ( ! is_array( $value ) ) {
				return sprintf(
					/* translators: %s: setting name. */
					__( 'WooCommerce schema setting %s must be a list of attribute names.', 'rankkernel' ),
					$key
				);
			}

			return null;
		}

		if ( ! is_string( $value ) ) {
			return sprintf(
				/* translators: %s: setting name. */
				__( 'WooCommerce schema setting %s must be a string.', 'rankkernel' ),
				$key
			);
		}

		if ( function_exists( 'mb_strlen' ) ? mb_strlen( $value ) > self::MAX_NAME_LENGTH : strlen( $value ) > self::MAX_NAME_LENGTH ) {
			return sprintf(
				/* translators: %s: setting name. */
				__( 'WooCommerce schema setting %s is too long.', 'rankkernel' ),
				$key
			);
		}

		return null;
	}

	/**
	 * Sanitize a single value, or null to drop it.
	 *
	 * @param string $key   Field key.
	 * @param mixed  $value Candidate value.
	 * @return mixed Sanitized value or null to drop.
	 */
	private function sanitize( string $key, mixed $value ): mixed {
		if ( 'isbn_to_book' === $key ) {
			return self::normalizeBool( $value );
		}

		if ( 'brand_taxonomy' === $key ) {
			return self::sanitizeTaxonomy( $value );
		}

		if ( 'gtin_meta_key' === $key ) {
			return self::sanitizeGtinKey( $value );
		}

		if ( 'attribute_allowlist' === $key ) {
			return is_array( $value ) ? self::sanitizeAllowlist( $value ) : null;
		}

		if ( ! is_string( $value ) ) {
			return null;
		}

		return self::sanitizeName( $value );
	}

	/**
	 * Sanitize a taxonomy slug, null when not a valid slug.
	 *
	 * @param mixed $value Candidate value.
	 * @return string|null Sanitized slug or null.
	 */
	private static function sanitizeTaxonomy( mixed $value ): ?string {
		if ( ! is_string( $value ) ) {
			return null;
		}

		$slug = strtolower( trim( $value ) );

		if ( 1 !== preg_match( '/\A[a-z0-9_-]{1,32}\z/', $slug ) ) {
			return null;
		}

		return $slug;
	}

	/**
	 * Sanitize a factual name, empty string when missing.
	 *
	 * @param mixed $value Candidate value.
	 * @return string Sanitized name, possibly empty.
	 */
	private static function sanitizeName( mixed $value ): string {
		if ( ! is_string( $value ) ) {
			return '';
		}

		$clean = trim( function_exists( 'wp_strip_all_tags' ) ? wp_strip_all_tags( $value ) : strip_tags( $value ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- Fallback for contexts without WP loaded, where wp_strip_all_tags is unavailable.

		if ( function_exists( 'mb_substr' ) ) {
			$clean = mb_substr( $clean, 0, self::MAX_NAME_LENGTH );
		} else {
			$clean = substr( $clean, 0, self::MAX_NAME_LENGTH );
		}

		return trim( $clean );
	}

	/**
	 * Sanitize a GTIN meta key against the explicit allowlist.
	 *
	 * @param mixed $value Candidate value.
	 * @return string|null Allowed key or null.
	 */
	private static function sanitizeGtinKey( mixed $value ): ?string {
		if ( ! is_string( $value ) ) {
			return null;
		}

		$key = trim( $value );

		if ( ! in_array( $key, self::GTIN_KEYS, true ) ) {
			return null;
		}

		return $key;
	}

	/**
	 * Sanitize the attribute allowlist to exact keys, bounded.
	 *
	 * @param mixed $value Candidate value.
	 * @return string[] Exact attribute keys, possibly empty.
	 */
	private static function sanitizeAllowlist( mixed $value ): array {
		if ( ! is_array( $value ) ) {
			return [];
		}

		$out = [];

		foreach ( array_values( $value ) as $entry ) {
			if ( count( $out ) >= self::MAX_ALLOWLIST ) {
				break;
			}

			if ( ! is_string( $entry ) ) {
				continue;
			}

			$key = trim( $entry );

			if ( '' === $key || in_array( $key, $out, true ) ) {
				continue;
			}

			if ( function_exists( 'mb_strlen' ) ? mb_strlen( $key ) > self::MAX_KEY_LENGTH : strlen( $key ) > self::MAX_KEY_LENGTH ) {
				continue;
			}

			$out[] = $key;
		}

		return array_values( $out );
	}

	/**
	 * Normalize an accepted boolean representation to bool, null otherwise.
	 *
	 * Strings such as "on", "off", "yes" or "" are deliberately rejected:
	 * only real booleans and unambiguous 0/1 forms may enable behavior.
	 *
	 * @param mixed $value Candidate value.
	 * @return bool|null Normalized value or null when not acceptable.
	 */
	public static function normalizeBool( mixed $value ): ?bool {
		if ( is_bool( $value ) ) {
			return $value;
		}

		if ( 1 === $value || '1' === $value ) {
			return true;
		}

		if ( 0 === $value || '0' === $value ) {
			return false;
		}

		return null;
	}
}
