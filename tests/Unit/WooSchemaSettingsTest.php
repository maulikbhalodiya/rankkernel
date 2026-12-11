<?php
/**
 * WooCommerce schema settings tests.
 *
 * @package RankKernel
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace RankKernel\Tests\Unit;

use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use RankKernel\Modules\WooCommerce\WooSchemaSettings;

/**
 * Woo Schema Settings Test.
 */
final class WooSchemaSettingsTest extends TestCase {
	/**
	 * Options.
	 *
	 * @var array<string, mixed>
	 */
	private array $options = [];

	/**
	 * Set up the test fixture.
	 */
	protected function setUp(): void {
		parent::setUp();
		\Brain\Monkey\setUp();

		$this->options = [];

		if ( ! defined( 'ABSPATH' ) ) {
			define( 'ABSPATH', '/tmp/' );
		}

		Functions\when( '__' )->alias( static fn ( string $v ): string => $v );
		Functions\when( 'wp_strip_all_tags' )->alias( static fn ( string $s ): string => strip_tags( $s ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- test asserts plain strip_tags behavior, WordPress is not loaded in unit tests.
		Functions\when( 'get_option' )->alias(
			function ( string $key, mixed $fallback = false ): mixed {
				return $this->options[ $key ] ?? $fallback;
			}
		);
		Functions\when( 'update_option' )->alias(
			function ( string $key, mixed $value ): bool { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- stub mirrors the WordPress update_option signature.
				$this->options[ $key ] = $value;

				return true;
			}
		);
	}

	/**
	 * Tear down the test fixture.
	 */
	protected function tearDown(): void {
		\Brain\Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Test defaults stay conservative.
	 */
	public function test_defaults_are_conservative(): void {
		$defaults = WooSchemaSettings::defaults();

		$this->assertSame( 'product_brand', $defaults['brand_taxonomy'] );
		$this->assertSame( '', $defaults['custom_brand'] );
		$this->assertSame( '', $defaults['manufacturer'] );
		$this->assertSame( '', $defaults['retailer'] );
		$this->assertSame( '_global_unique_id', $defaults['gtin_meta_key'] );
		$this->assertFalse( $defaults['isbn_to_book'] );
		$this->assertSame( [], $defaults['attribute_allowlist'] );
	}

	/**
	 * Test unknown keys are dropped on write.
	 */
	public function test_unknown_keys_are_dropped(): void {
		$settings = new WooSchemaSettings();

		$this->assertFalse( $settings->set( [ 'unknown_key' => 'x' ] ) );
		$this->assertArrayNotHasKey( WooSchemaSettings::OPTION, $this->options );
	}

	/**
	 * Test boolean strings never enable behavior.
	 */
	public function test_boolean_strings_never_enable(): void {
		$settings = new WooSchemaSettings();

		$this->assertSame( [ 'WooCommerce schema setting isbn_to_book must be a boolean value.' ], $settings->validate( [ 'isbn_to_book' => 'off' ] ) );
		$this->assertFalse( $settings->set( [ 'isbn_to_book' => 'off' ] ) );
		$this->assertFalse( $settings->get( 'isbn_to_book' ) );

		$this->assertTrue( $settings->set( [ 'isbn_to_book' => '1' ] ) );
		$this->assertTrue( $settings->get( 'isbn_to_book' ) );
	}

	/**
	 * Test GTIN key allowlist rejects MPN shaped keys.
	 */
	public function test_gtin_key_allowlist_rejects_mpn(): void {
		$settings = new WooSchemaSettings();

		$this->assertNotEmpty( $settings->validate( [ 'gtin_meta_key' => '_mpn' ] ) );
		$this->assertFalse( $settings->set( [ 'gtin_meta_key' => '_mpn' ] ) );
		$this->assertSame( '_global_unique_id', $settings->get( 'gtin_meta_key' ) );

		$this->assertSame( [], $settings->validate( [ 'gtin_meta_key' => '' ] ) );
		$this->assertTrue( $settings->set( [ 'gtin_meta_key' => '' ] ) );
		$this->assertSame( '', $settings->get( 'gtin_meta_key' ) );
	}

	/**
	 * Test taxonomy slugs validate strictly.
	 */
	public function test_taxonomy_slug_validates_strictly(): void {
		$settings = new WooSchemaSettings();

		$this->assertNotEmpty( $settings->validate( [ 'brand_taxonomy' => 'Product Brand!' ] ) );
		$this->assertFalse( $settings->set( [ 'brand_taxonomy' => 'Product Brand!' ] ) );
		$this->assertSame( 'product_brand', $settings->get( 'brand_taxonomy' ) );

		$this->assertTrue( $settings->set( [ 'brand_taxonomy' => 'PA_Brand' ] ) );
		$this->assertSame( 'pa_brand', $settings->get( 'brand_taxonomy' ) );
	}

	/**
	 * Test allowlist caps, dedupes, and drops non strings.
	 */
	public function test_allowlist_caps_and_dedupes(): void {
		$settings = new WooSchemaSettings();

		$keys = [ 'pa_color', 'pa_color', 'pa_size', 7, '' ];

		for ( $i = 0; $i < 30; $i++ ) {
			$keys[] = 'pa_attr_' . $i;
		}

		$this->assertTrue( $settings->set( [ 'attribute_allowlist' => $keys ] ) );

		$stored = $settings->get( 'attribute_allowlist' );

		$this->assertCount( WooSchemaSettings::MAX_ALLOWLIST, $stored );
		$this->assertSame( [ 'pa_color', 'pa_size' ], array_slice( $stored, 0, 2 ) );
		$this->assertSame( $stored, array_values( array_unique( $stored ) ) );
	}

	/**
	 * Test names trim and cap at the length bound.
	 */
	public function test_names_trim_and_cap(): void {
		$settings = new WooSchemaSettings();

		$this->assertTrue( $settings->set( [ 'custom_brand' => '  Acme  ' ] ) );
		$this->assertSame( 'Acme', $settings->get( 'custom_brand' ) );

		$this->assertNotEmpty( $settings->validate( [ 'retailer' => str_repeat( 'a', 201 ) ] ) );
	}

	/**
	 * Test stored tampering normalizes on read.
	 */
	public function test_tampered_rows_normalize_on_read(): void {
		$this->options[ WooSchemaSettings::OPTION ] = [
			'isbn_to_book'        => 'off',
			'gtin_meta_key'       => '_mpn',
			'attribute_allowlist' => 'pa_color',
			'unknown'             => 'kept?',
		];

		$all = ( new WooSchemaSettings() )->all();

		$this->assertFalse( $all['isbn_to_book'] );
		$this->assertSame( '_global_unique_id', $all['gtin_meta_key'] );
		$this->assertSame( [], $all['attribute_allowlist'] );
		$this->assertArrayNotHasKey( 'unknown', $all );
	}
}
