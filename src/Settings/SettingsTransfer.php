<?php
/**
 * Portable settings transfer.
 *
 * @package RankKernel
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace RankKernel\Settings;

defined( 'ABSPATH' ) || exit;

use RankKernel\Modules\Breadcrumbs\BreadcrumbsSettings;
use RankKernel\Modules\Monitor\MonitorSettings;
use RankKernel\Modules\Redirects\RedirectsSettings;
use RankKernel\Modules\Sitemaps\SitemapSettings;
use RankKernel\Plugin;

/**
 * Explicit allowlist export/import of portable RankKernel configuration.
 *
 * One field map drives export, validation and apply. Site-specific media,
 * credentials, records, module state and destructive settings are excluded.
 */
final class SettingsTransfer {
	/**
	 * Stable document format identifier.
	 */
	public const FORMAT = 'rankkernel-settings';

	/**
	 * Independent document format version.
	 */
	public const FORMAT_VERSION = 1;

	/**
	 * Maximum accepted JSON document size in bytes.
	 */
	public const MAX_BYTES = 262144;

	/**
	 * Maximum JSON nesting depth accepted from the parser.
	 */
	public const MAX_DEPTH = 16;

	/**
	 * Portable field contract.
	 *
	 * Each field is [type, minimum, maximum]; strings use byte-length bounds.
	 * This is the single source of truth for export, validation and apply.
	 *
	 * @var array<string, array<string, array{0: string, 1?: int, 2?: int}>>
	 */
	private const FIELDS = [
		'general'     => [
			'title_template'        => [ 'string', 2, 5000 ],
			'description_template'  => [ 'string', 0, 5000 ],
			'separator'             => [ 'string', 1, 10 ],
			'website_search_action' => [ 'bool' ],
			'schema_breadcrumbs'    => [ 'bool' ],
			'schema_author'         => [ 'bool' ],
		],
		'breadcrumbs' => [
			'separator'          => [ 'string', 1, 10 ],
			'home_label'         => [ 'string', 1, 100 ],
			'show_home'          => [ 'bool' ],
			'show_current'       => [ 'bool' ],
			'hide_on_front_page' => [ 'bool' ],
			'show_blog_page'     => [ 'bool' ],
			'show_ancestors'     => [ 'bool' ],
		],
		'sitemaps'    => [
			'items_per_page'         => [ 'int', 1, 2000 ],
			'include_images'         => [ 'bool' ],
			'include_featured_image' => [ 'bool' ],
			'include_empty_terms'    => [ 'bool' ],
			'authors_sitemap'        => [ 'bool' ],
			'authors_include_empty'  => [ 'bool' ],
		],
		'monitor'     => [
			'flood_budget' => [ 'int', 1, 1000 ],
			'flood_window' => [ 'int', 60, 3600 ],
			'ignore_query' => [ 'bool' ],
		],
		'redirects'   => [
			'preserve_query'     => [ 'bool' ],
			'auto_slug_redirect' => [ 'bool' ],
			'rules_per_page'     => [ 'int', 1, 100 ],
		],
	];

	/**
	 * General settings store.
	 *
	 * @var SettingsStore
	 */
	private SettingsStore $general;

	/**
	 * Breadcrumbs settings store.
	 *
	 * @var BreadcrumbsSettings
	 */
	private BreadcrumbsSettings $breadcrumbs;

	/**
	 * Sitemaps settings store.
	 *
	 * @var SitemapSettings
	 */
	private SitemapSettings $sitemaps;

	/**
	 * Monitor settings store.
	 *
	 * @var MonitorSettings
	 */
	private MonitorSettings $monitor;

	/**
	 * Redirects settings store.
	 *
	 * @var RedirectsSettings
	 */
	private RedirectsSettings $redirects;

	/**
	 * Constructor.
	 *
	 * @param SettingsStore|null       $general     General settings.
	 * @param BreadcrumbsSettings|null $breadcrumbs Breadcrumbs settings.
	 * @param SitemapSettings|null     $sitemaps    Sitemaps settings.
	 * @param MonitorSettings|null     $monitor     Monitor settings.
	 * @param RedirectsSettings|null   $redirects   Redirects settings.
	 */
	public function __construct(
		?SettingsStore $general = null,
		?BreadcrumbsSettings $breadcrumbs = null,
		?SitemapSettings $sitemaps = null,
		?MonitorSettings $monitor = null,
		?RedirectsSettings $redirects = null
	) {
		$this->general     = $general ?? new SettingsStore();
		$this->breadcrumbs = $breadcrumbs ?? new BreadcrumbsSettings();
		$this->sitemaps    = $sitemaps ?? new SitemapSettings();
		$this->monitor     = $monitor ?? new MonitorSettings();
		$this->redirects   = $redirects ?? new RedirectsSettings();
	}

	/**
	 * Build the portable export document.
	 *
	 * @return array<string, mixed>
	 */
	public function export(): array {
		$settings = [];

		foreach ( self::FIELDS as $section => $fields ) {
			$all = $this->store( $section )->all();
			$out = [];

			foreach ( $fields as $key => $contract ) {
				if ( array_key_exists( $key, $all ) ) {
					$out[ $key ] = $all[ $key ];
				}
			}

			if ( [] !== $out ) {
				$settings[ $section ] = $out;
			}
		}

		return [
			'format'         => self::FORMAT,
			'format_version' => self::FORMAT_VERSION,
			'plugin_version' => Plugin::version(),
			'settings'       => $settings,
		];
	}

	/**
	 * Fingerprint the current portable destination state.
	 *
	 * Stored alongside a validation preview so the apply step can detect
	 * material destination changes and require refreshed validation instead
	 * of silently applying a stale review.
	 *
	 * @return string SHA-256 hash of the current portable settings payload.
	 */
	public function destination_hash(): string {
		$payload = $this->export()['settings'];

		return hash( 'sha256', (string) wp_json_encode( $payload ) );
	}

	/**
	 * Decode and validate a JSON document without writing anything.
	 *
	 * @param string $json Raw JSON.
	 * @return array{valid: bool, errors: string[], settings: array<string, array<string, mixed>>, document: array<string, mixed>|null}
	 */
	public function validate_json( string $json ): array {
		if ( strlen( $json ) > self::MAX_BYTES ) {
			return $this->failure( __( 'The settings file is too large.', 'rankkernel' ) );
		}

		try {
			$document = json_decode( $json, true, self::MAX_DEPTH, JSON_THROW_ON_ERROR );
		} catch ( \JsonException $e ) {
			return $this->failure( __( 'The settings file is not valid JSON.', 'rankkernel' ) );
		}

		return $this->validate_document( $document );
	}

	/**
	 * Validate an already-decoded document.
	 *
	 * @param mixed $document Decoded document.
	 * @return array{valid: bool, errors: string[], settings: array<string, array<string, mixed>>, document: array<string, mixed>|null}
	 */
	public function validate_document( mixed $document ): array {
		if ( ! is_array( $document ) ) {
			return $this->failure( __( 'The settings document must be a JSON object.', 'rankkernel' ) );
		}

		$format = $document['format'] ?? null;

		if ( self::FORMAT !== $format ) {
			return $this->failure( __( 'This is not a RankKernel settings file.', 'rankkernel' ) );
		}

		$version = $document['format_version'] ?? null;

		if ( self::FORMAT_VERSION !== $version ) {
			return $this->failure( __( 'This settings file uses an unsupported format version.', 'rankkernel' ) );
		}

		$settings = $document['settings'] ?? null;

		if ( ! is_array( $settings ) ) {
			return $this->failure( __( 'The settings payload is missing or invalid.', 'rankkernel' ) );
		}

		if ( [] === $settings ) {
			return $this->failure( __( 'The settings payload is empty.', 'rankkernel' ) );
		}

		$errors   = [];
		$resolved = [];

		foreach ( $settings as $section => $fields ) {
			if ( ! is_string( $section ) || ! isset( self::FIELDS[ $section ] ) ) {
				$errors[] = sprintf(
					/* translators: %s: unsupported settings section */
					__( 'Unsupported settings section: %s', 'rankkernel' ),
					(string) $section
				);
				continue;
			}

			if ( ! is_array( $fields ) ) {
				$errors[] = sprintf(
					/* translators: %s: settings section */
					__( 'Settings section %s must be an object.', 'rankkernel' ),
					$section
				);
				continue;
			}

			foreach ( $fields as $key => $value ) {
				if ( ! is_string( $key ) || ! isset( self::FIELDS[ $section ][ $key ] ) ) {
					$errors[] = sprintf(
						/* translators: 1: section, 2: field */
						__( 'Unsupported field %1$s.%2$s', 'rankkernel' ),
						$section,
						(string) $key
					);
					continue;
				}

				$fieldError = $this->validate_field( self::FIELDS[ $section ][ $key ], $value );

				if ( null !== $fieldError ) {
					$errors[] = sprintf(
						/* translators: 1: section, 2: field, 3: reason */
						__( 'Invalid value for %1$s.%2$s: %3$s', 'rankkernel' ),
						$section,
						$key,
						$fieldError
					);
					continue;
				}

				$resolved[ $section ][ $key ] = $value;
			}
		}

		if ( [] !== $errors ) {
			return [
				'valid'    => false,
				'errors'   => $errors,
				'settings' => [],
				'document' => null,
			];
		}

		return [
			'valid'    => true,
			'errors'   => [],
			'settings' => $resolved,
			'document' => $document,
		];
	}

	/**
	 * Apply validated settings through each existing store.
	 *
	 * The operation is a field-level merge per section. Only allowlisted
	 * fields are passed to the stores, so unvalidated input can neither
	 * inject unknown settings nor bypass validation. Writes stop at the
	 * first section failure; later sections are reported as not attempted.
	 * Every write is verified against a fresh storage read, so a failed
	 * persistence layer cannot be misreported as applied.
	 *
	 * @param array<string, mixed> $settings Validated settings payload.
	 * @return array{applied: string[], unchanged: string[], failed: string[], not_attempted: string[]}
	 */
	public function apply( array $settings ): array {
		$result = [
			'applied'       => [],
			'unchanged'     => [],
			'failed'        => [],
			'not_attempted' => [],
		];

		foreach ( array_keys( self::FIELDS ) as $section ) {
			if ( ! isset( $settings[ $section ] ) || ! is_array( $settings[ $section ] ) ) {
				continue;
			}

			$rejected = array_diff_key( $settings[ $section ], self::FIELDS[ $section ] );

			foreach ( array_keys( $rejected ) as $key ) {
				$result['failed'][] = $section . '.' . (string) $key;
			}

			$partial = array_intersect_key( $settings[ $section ], self::FIELDS[ $section ] );

			if ( [] === $partial ) {
				if ( [] !== $rejected ) {
					foreach ( array_slice( array_keys( self::FIELDS ), array_search( $section, array_keys( self::FIELDS ), true ) + 1 ) as $remaining ) {
						if ( isset( $settings[ $remaining ] ) ) {
							$result['not_attempted'][] = $remaining;
						}
					}

					break;
				}

				continue;
			}

			$store  = $this->store( $section );
			$before = $store->all();
			$ok     = $store->set( $partial );
			$after  = $this->freshStore( $section )->all();

			foreach ( $partial as $key => $value ) {
				if ( array_key_exists( $key, $after ) && $after[ $key ] === $value ) {
					$result[ array_key_exists( $key, $before ) && $before[ $key ] === $value ? 'unchanged' : 'applied' ][] = $section . '.' . $key;
				} else {
					$result['failed'][] = $section . '.' . $key;
				}
			}

			if ( ! $ok && [] === $result['failed'] ) {
				$result['failed'][] = $section;
			}

			if ( [] !== $result['failed'] ) {
				foreach ( array_slice( array_keys( self::FIELDS ), array_search( $section, array_keys( self::FIELDS ), true ) + 1 ) as $remaining ) {
					if ( isset( $settings[ $remaining ] ) ) {
						$result['not_attempted'][] = $remaining;
					}
				}
				break;
			}
		}

		return $result;
	}

	/**
	 * Build a store instance with no cached state for readback verification.
	 *
	 * @param string $section Section id.
	 * @return SettingsStore|BreadcrumbsSettings|SitemapSettings|MonitorSettings|RedirectsSettings The result.
	 */
	private function freshStore( string $section ) {
		$store = $this->store( $section );

		return new ( get_class( $store ) )();
	}

	/**
	 * Get a section store.
	 *
	 * @param string $section Section id.
	 * @return SettingsStore|BreadcrumbsSettings|SitemapSettings|MonitorSettings|RedirectsSettings
	 */
	private function store( string $section ) {
		return match ( $section ) {
			'general' => $this->general,
			'breadcrumbs' => $this->breadcrumbs,
			'sitemaps' => $this->sitemaps,
			'monitor' => $this->monitor,
			'redirects' => $this->redirects,
			default => $this->general,
		};
	}

	/**
	 * Validate one field against its contract.
	 *
	 * @param array{0: string, 1?: int, 2?: int} $contract Field contract.
	 * @param mixed                              $value    Candidate value.
	 * @return string|null Error text or null when valid.
	 */
	private function validate_field( array $contract, mixed $value ): ?string {
		$type = $contract[0];

		if ( 'string' === $type ) {
			if ( ! is_string( $value ) ) {
				return __( 'expected a string', 'rankkernel' );
			}

			$length = strlen( $value );

			if ( $length < ( $contract[1] ?? 0 ) ) {
				return __( 'value is too short', 'rankkernel' );
			}

			if ( $length > ( $contract[2] ?? PHP_INT_MAX ) ) {
				return __( 'value is too long', 'rankkernel' );
			}

			return null;
		}

		if ( 'bool' === $type ) {
			return is_bool( $value ) ? null : __( 'expected true or false', 'rankkernel' );
		}

		if ( 'int' === $type ) {
			if ( ! is_int( $value ) ) {
				return __( 'expected an integer', 'rankkernel' );
			}

			if ( $value < ( $contract[1] ?? PHP_INT_MIN ) || $value > ( $contract[2] ?? PHP_INT_MAX ) ) {
				return __( 'value is outside the supported range', 'rankkernel' );
			}

			return null;
		}

		return __( 'unsupported field type', 'rankkernel' );
	}

	/**
	 * Build a validation failure response.
	 *
	 * @param string $error Error text.
	 * @return array{valid: bool, errors: string[], settings: array<string, array<string, mixed>>, document: array<string, mixed>|null}
	 */
	private function failure( string $error ): array {
		return [
			'valid'    => false,
			'errors'   => [ $error ],
			'settings' => [],
			'document' => null,
		];
	}
}
