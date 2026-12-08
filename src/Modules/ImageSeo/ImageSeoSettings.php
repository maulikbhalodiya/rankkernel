<?php
/**
 * Image SEO settings store.
 *
 * @package RankKernel
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace RankKernel\Modules\ImageSeo;

defined( 'ABSPATH' ) || exit;

/**
 * Stores the portable Image SEO automation settings.
 *
 * Small array, read once per request when the module boots, so the
 * option uses autoload. Unknown keys are dropped on write; every
 * toggle is normalized through an explicit allowlist so no truthy
 * string such as "off" can ever enable automation.
 */
final class ImageSeoSettings {
	/**
	 * Option name.
	 */
	public const OPTION = 'rankkernel_image_seo_settings';

	/**
	 * Maximum template length in characters.
	 */
	public const MAX_TEMPLATE_LENGTH = 200;

	/**
	 * Fixed setting keys.
	 *
	 * @var string[]
	 */
	private const FIXED_KEYS = [
		'runtime_alt',
		'alt_template',
		'runtime_title',
		'title_template',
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
	 * Automation is off by default: enabling the module alone must never
	 * change frontend output.
	 *
	 * @return array<string, mixed>
	 */
	public static function defaults(): array {
		return [
			'runtime_alt'    => false,
			'alt_template'   => '%%image_filename%%',
			'runtime_title'  => false,
			'title_template' => '%%image_title%%',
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
		// must never reach a call site as an array or an enabled-looking
		// string. Unknown keys are dropped.
		$this->cache = [
			'runtime_alt'    => true === self::normalizeBool( $merged['runtime_alt'] ?? null ),
			'alt_template'   => is_string( $merged['alt_template'] ?? null ) ? $merged['alt_template'] : '',
			'runtime_title'  => true === self::normalizeBool( $merged['runtime_title'] ?? null ),
			'title_template' => is_string( $merged['title_template'] ?? null ) ? $merged['title_template'] : '',
		];

		return $this->cache;
	}

	/**
	 * Whether frontend alt automation is effectively enabled.
	 *
	 * Both the toggle and a non-empty template are required; either one
	 * alone must never activate processing. Toggle values are normalized
	 * through the same allowlist as storage, so hand-edited options
	 * holding 1 or "1" behave identically to true.
	 *
	 * @return bool The result.
	 */
	public function isAltAutomationOn(): bool {
		$all = $this->all();

		return true === self::normalizeBool( $all['runtime_alt'] ?? null )
			&& '' !== trim( (string) ( $all['alt_template'] ?? '' ) );
	}

	/**
	 * Whether frontend title automation is effectively enabled.
	 *
	 * @return bool The result.
	 */
	public function isTitleAutomationOn(): bool {
		$all = $this->all();

		return true === self::normalizeBool( $all['runtime_title'] ?? null )
			&& '' !== trim( (string) ( $all['title_template'] ?? '' ) );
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
			return [ __( 'Image SEO settings must be an object.', 'rankkernel' ) ];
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
		if ( 'runtime_alt' === $key || 'runtime_title' === $key ) {
			if ( null === self::normalizeBool( $value ) ) {
				return sprintf(
					/* translators: %s: setting name. */
					__( 'Image SEO setting %s must be a boolean value.', 'rankkernel' ),
					$key
				);
			}

			return null;
		}

		if ( 'alt_template' === $key || 'title_template' === $key ) {
			if ( ! is_string( $value ) ) {
				return sprintf(
					/* translators: %s: setting name. */
					__( 'Image SEO setting %s must be a string.', 'rankkernel' ),
					$key
				);
			}

			if ( function_exists( 'mb_strlen' ) ? mb_strlen( $value ) > self::MAX_TEMPLATE_LENGTH : strlen( $value ) > self::MAX_TEMPLATE_LENGTH ) {
				return sprintf(
					/* translators: %s: setting name. */
					__( 'Image SEO setting %s is too long.', 'rankkernel' ),
					$key
				);
			}

			foreach ( ImageTokens::unknownTokens( $value ) as $unknown ) {
				return sprintf(
					/* translators: 1: setting name, 2: unknown token. */
					__( 'Image SEO setting %1$s uses an unknown token %2$s.', 'rankkernel' ),
					$key,
					$unknown
				);
			}

			return null;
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
		if ( 'runtime_alt' === $key || 'runtime_title' === $key ) {
			return self::normalizeBool( $value );
		}

		if ( 'alt_template' === $key || 'title_template' === $key ) {
			if ( ! is_string( $value ) ) {
				return null;
			}

			$clean = trim( function_exists( 'wp_strip_all_tags' ) ? wp_strip_all_tags( $value ) : strip_tags( $value ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- Fallback for contexts without WP loaded, where wp_strip_all_tags is unavailable.

			if ( function_exists( 'mb_substr' ) ) {
				$clean = mb_substr( $clean, 0, self::MAX_TEMPLATE_LENGTH );
			} else {
				$clean = substr( $clean, 0, self::MAX_TEMPLATE_LENGTH );
			}

			if ( [] !== ImageTokens::unknownTokens( $clean ) ) {
				return null;
			}

			return $clean;
		}

		return null;
	}

	/**
	 * Normalize an accepted boolean representation to bool, null otherwise.
	 *
	 * Strings such as "on", "off", "yes" or "" are deliberately rejected:
	 * only real booleans and unambiguous 0/1 forms may enable automation.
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
