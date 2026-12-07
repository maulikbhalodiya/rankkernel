<?php
/**
 * Portable settings transfer tests.
 *
 * @package RankKernel
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace RankKernel\Tests\Unit;

use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use RankKernel\Modules\Redirects\RedirectsSettings;
use RankKernel\Settings\SettingsTransfer;

/**
 * Portable settings transfer contract tests.
 */
final class SettingsTransferTest extends TestCase {
	/**
	 * Stored options keyed by option name.
	 *
	 * @var array<string, mixed>
	 */
	private array $options = [];

	/**
	 * Recorded option writes.
	 *
	 * @var array<int, string>
	 */
	private array $writes = [];

	/**
	 * Next update_option results, consumed in order.
	 *
	 * @var array<int, bool>
	 */
	private array $updateResults = [];

	/**
	 * Set up the test fixture.
	 */
	protected function setUp(): void {
		parent::setUp();
		\Brain\Monkey\setUp();
		RedirectsSettings::resetCache();

		if ( ! defined( 'RANKKERNEL_FILE' ) ) {
			define( 'RANKKERNEL_FILE', '/tmp/rankkernel.php' );
		}

		if ( ! defined( 'MINUTE_IN_SECONDS' ) ) {
			define( 'MINUTE_IN_SECONDS', 60 );
		}

		Functions\when( 'get_option' )->alias(
			function ( string $key, mixed $fallback = false ): mixed {
				return $this->options[ $key ] ?? $fallback;
			}
		);
		Functions\when( 'update_option' )->alias(
			function ( string $key, mixed $value ): bool {
				$ok = true;

				if ( [] !== $this->updateResults ) {
					$ok = (bool) array_shift( $this->updateResults );
				}

				// A failed persistence layer leaves storage untouched, exactly
				// like a real failing update_option call.
				if ( $ok ) {
					$this->options[ $key ] = $value;
					$this->writes[]        = $key;
				}

				return $ok;
			}
		);
		Functions\when( 'get_current_blog_id' )->justReturn( 1 );
		Functions\when( '__' )->alias( static fn ( string $v ): string => $v );
		Functions\when( 'sanitize_text_field' )->alias( static fn ( string $v ): string => trim( strip_tags( $v ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- test stub mirrors WordPress behavior, core is not loaded in unit tests.
		Functions\when( 'sanitize_key' )->alias(
			static function ( string $key ): string {
				return strtolower( (string) preg_replace( '/[^a-z0-9_\-]/i', '', $key ) );
			}
		);
		Functions\when( 'absint' )->alias( static fn ( mixed $value ): int => is_numeric( $value ) ? abs( (int) $value ) : 0 );
		Functions\when( 'esc_url_raw' )->alias(
			static function ( string $url ): string {
				$url = trim( $url );

				return preg_match( '/^https?:\/\//i', $url ) ? $url : '';
			}
		);
		Functions\when( 'wp_json_encode' )->alias(
			static function ( mixed $data, int $options = 0 ): string {
				$encoded = json_encode( $data, $options ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- test stub, WordPress is not loaded in unit tests.

				return is_string( $encoded ) ? $encoded : '';
			}
		);

		$this->options       = [];
		$this->writes        = [];
		$this->updateResults = [];
	}

	/**
	 * Tear down the test fixture.
	 */
	protected function tearDown(): void {
		RedirectsSettings::resetCache();
		\Brain\Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Seed every settings option with portable values plus secrets.
	 */
	private function seedSource(): void {
		$this->options['rankkernel_settings']             = [
			'title_template'          => 'Source %title%',
			'description_template'    => 'Source %excerpt%',
			'separator'               => '|',
			'website_search_action'   => false,
			'schema_breadcrumbs'      => false,
			'schema_author'           => false,
			'webmaster_google'        => 'SECRET-WEBMASTER',
			'social_default_image'    => 'https://source.example/secret.png',
			'social_default_image_id' => 4242,
			'social_facebook'         => 'https://facebook.example/secret',
			'twitter_site'            => '@sourcesecret',
			'org_name'                => 'Secret Org',
			'org_logo'                => 'https://source.example/secret-logo.png',
			'org_sameas'              => [ 'https://source.example/secret-profile' ],
			'purge_on_uninstall'      => true,
		];
		$this->options['rankkernel_breadcrumbs_settings'] = [
			'separator'          => '>',
			'home_label'         => 'Source Home',
			'show_home'          => false,
			'show_current'       => false,
			'hide_on_front_page' => true,
			'show_blog_page'     => false,
			'show_ancestors'     => false,
		];
		$this->options['rankkernel_sitemap_settings']     = [
			'items_per_page'         => 500,
			'include_images'         => false,
			'include_featured_image' => false,
			'include_empty_terms'    => true,
			'authors_sitemap'        => false,
			'authors_include_empty'  => true,
			'exclude_posts'          => [ 7, 8 ],
		];
		$this->options['rankkernel_404_settings']         = [
			'flood_budget'    => 9,
			'flood_window'    => 120,
			'ignore_query'    => true,
			'retention_days'  => 99,
			'max_rows'        => 9999,
			'advanced_fields' => true,
		];
		$this->options['rankkernel_redirects_settings']   = [
			'preserve_query'     => false,
			'auto_slug_redirect' => false,
			'rules_per_page'     => 42,
			'schema_ok'          => true,
		];
	}

	/**
	 * Export uses the versioned format with only allowlisted fields.
	 */
	public function test_export_uses_versioned_format_with_allowlisted_fields(): void {
		$this->seedSource();

		$document = ( new SettingsTransfer() )->export();

		$this->assertSame( 'rankkernel-settings', $document['format'] );
		$this->assertSame( 1, $document['format_version'] );
		$this->assertArrayHasKey( 'plugin_version', $document );
		$this->assertSame( 'Source %title%', $document['settings']['general']['title_template'] );
		$this->assertSame( '>', $document['settings']['breadcrumbs']['separator'] );
		$this->assertSame( 500, $document['settings']['sitemaps']['items_per_page'] );
		$this->assertSame( 9, $document['settings']['monitor']['flood_budget'] );
		$this->assertSame( 42, $document['settings']['redirects']['rules_per_page'] );
	}

	/**
	 * Secrets, media IDs, verification values and module state are excluded.
	 */
	public function test_export_excludes_secrets_and_site_specific_values(): void {
		$this->seedSource();

		$json = (string) wp_json_encode( ( new SettingsTransfer() )->export() );

		foreach ( [ 'SECRET-WEBMASTER', 'secret.png', 'facebook.example/secret', '@sourcesecret', 'Secret Org', 'secret-logo.png', 'secret-profile', 'exclude_posts', 'retention_days', 'max_rows', 'advanced_fields', 'schema_ok', 'purge_on_uninstall' ] as $needle ) {
			$this->assertStringNotContainsString( $needle, $json, 'export must not leak excluded values' );
		}

		$document = ( new SettingsTransfer() )->export();
		$this->assertArrayNotHasKey( 'purge_on_uninstall', $document['settings']['general'] );
		$this->assertArrayNotHasKey( 'webmaster_google', $document['settings']['general'] );
		$this->assertArrayNotHasKey( 'exclude_posts', $document['settings']['sitemaps'] );
		$this->assertArrayNotHasKey( 'schema_ok', $document['settings']['redirects'] );
	}

	/**
	 * A valid subset validates without writes.
	 */
	public function test_validate_subset_passes_without_writes(): void {
		$result = ( new SettingsTransfer() )->validate_json( '{"format":"rankkernel-settings","format_version":1,"settings":{"general":{"title_template":"Subset title"}}}' );

		$this->assertTrue( $result['valid'] );
		$this->assertSame( [], $result['errors'] );
		$this->assertSame( 'Subset title', $result['settings']['general']['title_template'] );
		$this->assertSame( [], $this->writes );
	}

	/**
	 * Malformed and hostile documents are rejected with errors.
	 */
	public function test_validate_rejects_malformed_documents(): void {
		$transfer = new SettingsTransfer();

		foreach (
			[
				'',
				'not json',
				'[]',
				'{"format":"other","format_version":1,"settings":{}}',
				'{"format":"rankkernel-settings","format_version":99,"settings":{}}',
				'{"format":"rankkernel-settings","format_version":1}',
				'{"format":"rankkernel-settings","format_version":1,"settings":[]}',
			] as $raw
		) {
			$result = $transfer->validate_json( $raw );

			$this->assertFalse( $result['valid'], 'document should be invalid: ' . $raw );
			$this->assertNotEmpty( $result['errors'] );
		}

		$this->assertSame( [], $this->writes );
	}

	/**
	 * Unknown fields, forbidden credentials and bad types or ranges are rejected.
	 */
	public function test_validate_rejects_unknown_forbidden_and_mistyped_fields(): void {
		$transfer = new SettingsTransfer();

		$unknown = $transfer->validate_json( '{"format":"rankkernel-settings","format_version":1,"settings":{"general":{"nope":1}}}' );
		$this->assertFalse( $unknown['valid'] );

		$forbidden = $transfer->validate_json( '{"format":"rankkernel-settings","format_version":1,"settings":{"general":{"webmaster_google":"x"}}}' );
		$this->assertFalse( $forbidden['valid'] );

		$badType = $transfer->validate_json( '{"format":"rankkernel-settings","format_version":1,"settings":{"sitemaps":{"items_per_page":"many"}}}' );
		$this->assertFalse( $badType['valid'] );

		$badRange = $transfer->validate_json( '{"format":"rankkernel-settings","format_version":1,"settings":{"sitemaps":{"items_per_page":999999}}}' );
		$this->assertFalse( $badRange['valid'] );

		$this->assertSame( [], $this->writes );
	}

	/**
	 * Oversized documents are rejected before parsing.
	 */
	public function test_validate_rejects_oversized_documents(): void {
		$transfer = new SettingsTransfer();
		$raw      = '{"format":"rankkernel-settings","format_version":1,"settings":{"general":{"title_template":"' . str_repeat( 'x', SettingsTransfer::MAX_BYTES ) . '"}}}';

		$result = $transfer->validate_json( $raw );

		$this->assertFalse( $result['valid'] );
		$this->assertSame( [], $this->writes );
	}

	/**
	 * Apply merges present fields and preserves omitted ones.
	 */
	public function test_apply_merges_present_fields_and_preserves_omitted(): void {
		$this->options['rankkernel_settings'] = [
			'title_template' => 'Old title',
			'separator'      => '-',
		];

		$result = ( new SettingsTransfer() )->apply(
			[
				'general' => [
					'title_template' => 'New title',
				],
			]
		);

		$this->assertContains( 'general.title_template', $result['applied'] );
		$this->assertSame( [], $result['failed'] );
		$this->assertSame( 'New title', $this->options['rankkernel_settings']['title_template'] );
		$this->assertSame( '-', $this->options['rankkernel_settings']['separator'] );
	}

	/**
	 * Explicit false and empty values are preserved, not treated as missing.
	 */
	public function test_apply_preserves_false_and_empty_values(): void {
		$result = ( new SettingsTransfer() )->apply(
			[
				'general'     => [
					'website_search_action' => false,
					'description_template'  => '',
				],
				'breadcrumbs' => [
					'show_home' => false,
				],
			]
		);

		$this->assertSame( [], $result['failed'] );
		$this->assertFalse( $this->options['rankkernel_settings']['website_search_action'] );
		$this->assertSame( '', $this->options['rankkernel_settings']['description_template'] );
		$this->assertFalse( $this->options['rankkernel_breadcrumbs_settings']['show_home'] );
		$this->assertContains( 'general.website_search_action', $result['applied'] );
	}

	/**
	 * Unchanged values are reported as unchanged, not applied.
	 */
	public function test_apply_reports_unchanged_values(): void {
		$this->options['rankkernel_settings'] = [ 'separator' => '|' ];

		$result = ( new SettingsTransfer() )->apply(
			[ 'general' => [ 'separator' => '|' ] ]
		);

		$this->assertContains( 'general.separator', $result['unchanged'] );
		$this->assertSame( [], $result['applied'] );
		$this->assertSame( [], $result['failed'] );
	}

	/**
	 * Invalid settings are rejected before any write.
	 */
	public function test_apply_rejects_invalid_settings_without_writes(): void {
		$before = $this->options;

		$result = ( new SettingsTransfer() )->apply(
			[ 'general' => [ 'webmaster_google' => 'evil' ] ]
		);

		$this->assertContains( 'general.webmaster_google', $result['failed'] );
		$this->assertSame( $before, $this->options );
		$this->assertSame( [], $this->writes );
	}

	/**
	 * A later option write failure is reported with earlier writes kept.
	 */
	public function test_apply_reports_partial_failure_accurately(): void {
		$this->updateResults = [ true, false ];

		$result = ( new SettingsTransfer() )->apply(
			[
				'general'     => [ 'title_template' => 'Partial title' ],
				'breadcrumbs' => [ 'home_label' => 'Partial home' ],
				'sitemaps'    => [ 'items_per_page' => 100 ],
			]
		);

		$this->assertContains( 'general.title_template', $result['applied'] );
		$this->assertNotEmpty( $result['failed'] );
		$this->assertContains( 'sitemaps', $result['not_attempted'] );
		$this->assertSame( 'Partial title', $this->options['rankkernel_settings']['title_template'] );
	}

	/**
	 * A failing first section stops later sections.
	 */
	public function test_apply_stops_after_first_failed_section(): void {
		$this->updateResults = [ false ];

		$result = ( new SettingsTransfer() )->apply(
			[
				'general'     => [ 'title_template' => 'Blocked title' ],
				'breadcrumbs' => [ 'home_label' => 'Blocked home' ],
			]
		);

		$this->assertNotEmpty( $result['failed'] );
		$this->assertContains( 'breadcrumbs', $result['not_attempted'] );
	}

	/**
	 * Destination hash changes when portable settings change.
	 */
	public function test_destination_hash_reflects_portable_state(): void {
		$transfer = new SettingsTransfer();
		$before   = $transfer->destination_hash();

		$this->options['rankkernel_settings'] = [ 'title_template' => 'Changed title' ];

		$this->assertNotSame( $before, ( new SettingsTransfer() )->destination_hash() );
	}
}
