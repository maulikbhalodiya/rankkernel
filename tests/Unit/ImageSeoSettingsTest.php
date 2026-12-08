<?php
/**
 * ImageSeoSettings tests.
 *
 * @package RankKernel
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace RankKernel\Tests\Unit;

use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use RankKernel\Modules\ImageSeo\ImageSeoSettings;

/**
 * Image SEO Settings Test.
 */
final class ImageSeoSettingsTest extends TestCase {
	use \Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;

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

		Functions\when( 'get_option' )->alias(
			function ( string $key, mixed $fallback = false ): mixed {
				return $this->options[ $key ] ?? $fallback;
			}
		);
		Functions\when( 'update_option' )->alias(
			function ( string $key, mixed $value, mixed ...$rest ): bool { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- stub mirrors the WordPress update_option signature.
				$this->options[ $key ] = $value;

				return true;
			}
		);
		Functions\when( '__' )->alias( static fn ( string $v ): string => $v );
		Functions\when( 'wp_strip_all_tags' )->alias( static fn ( string $v ): string => strip_tags( $v ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- test stub mirroring wp_strip_all_tags.
	}

	/**
	 * Tear down the test fixture.
	 */
	protected function tearDown(): void {
		\Brain\Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Test defaults keep every automation switch off.
	 */
	public function test_defaults_keep_automation_off(): void {
		$this->assertSame(
			[
				'runtime_alt'    => false,
				'alt_template'   => '%%image_filename%%',
				'runtime_title'  => false,
				'title_template' => '%%image_title%%',
			],
			ImageSeoSettings::defaults()
		);
	}

	/**
	 * Test constructor does not touch the database.
	 */
	public function test_constructor_performs_no_writes(): void {
		new ImageSeoSettings();

		$this->assertSame( [], $this->options );
	}

	/**
	 * Test automation requires both toggle and non-empty template.
	 *
	 * @dataProvider provide_automation_cases
	 * @param mixed $toggle   Stored toggle value.
	 * @param mixed $template Stored template value.
	 * @param bool  $expected Expected automation state.
	 */
	public function test_automation_needs_toggle_and_template( mixed $toggle, mixed $template, bool $expected ): void {
		$this->options[ ImageSeoSettings::OPTION ] = [
			'runtime_alt'  => $toggle,
			'alt_template' => $template,
		];

		$settings = new ImageSeoSettings();

		$this->assertSame( $expected, $settings->isAltAutomationOn() );
	}

	/**
	 * Automation matrix: only real booleans switch automation on.
	 *
	 * @return array<string, array{0: mixed, 1: mixed, 2: bool}>
	 */
	public static function provide_automation_cases(): array {
		return [
			'bool true plus template'  => [ true, '%%image_filename%%', true ],
			'int 1 plus template'      => [ 1, '%%image_filename%%', true ],
			'string 1 plus template'   => [ '1', '%%image_filename%%', true ],
			'bool false'               => [ false, '%%image_filename%%', false ],
			'int 0'                    => [ 0, '%%image_filename%%', false ],
			'string 0'                 => [ '0', '%%image_filename%%', false ],
			'string on'                => [ 'on', '%%image_filename%%', false ],
			'string off'               => [ 'off', '%%image_filename%%', false ],
			'string yes'               => [ 'yes', '%%image_filename%%', false ],
			'empty string toggle'      => [ '', '%%image_filename%%', false ],
			'null toggle'              => [ null, '%%image_filename%%', false ],
			'array toggle'             => [ [ 'x' ], '%%image_filename%%', false ],
			'true with empty template' => [ true, '   ', false ],
			'missing template'         => [ true, null, false ],
		];
	}

	/**
	 * Test title automation is independent of alt automation.
	 */
	public function test_title_switch_does_not_enable_alt(): void {
		$this->options[ ImageSeoSettings::OPTION ] = [
			'runtime_alt'    => false,
			'alt_template'   => '%%image_filename%%',
			'runtime_title'  => true,
			'title_template' => '%%image_title%%',
		];

		$settings = new ImageSeoSettings();

		$this->assertFalse( $settings->isAltAutomationOn() );
		$this->assertTrue( $settings->isTitleAutomationOn() );
	}

	/**
	 * Test validate accepts a correct document.
	 */
	public function test_validate_accepts_correct_document(): void {
		$settings = new ImageSeoSettings();

		$this->assertSame(
			[],
			$settings->validate(
				[
					'runtime_alt'    => true,
					'alt_template'   => '%%image_filename%%',
					'runtime_title'  => false,
					'title_template' => '%%image_title%%',
				]
			)
		);
	}

	/**
	 * Test validate rejects malformed documents and values.
	 */
	public function test_validate_rejects_malformed_documents(): void {
		$settings = new ImageSeoSettings();

		$this->assertNotSame( [], $settings->validate( 'nope' ) );
		$this->assertNotSame( [], $settings->validate( [ 'runtime_alt' => 'on' ] ) );
		$this->assertNotSame( [], $settings->validate( [ 'runtime_alt' => 'off' ] ) );
		$this->assertNotSame( [], $settings->validate( [ 'runtime_alt' => '' ] ) );
		$this->assertNotSame( [], $settings->validate( [ 'runtime_alt' => [ 'x' ] ] ) );
		$this->assertNotSame( [], $settings->validate( [ 'alt_template' => 42 ] ) );
		$this->assertNotSame( [], $settings->validate( [ 'alt_template' => '%%nope%%' ] ) );
		$this->assertNotSame( [], $settings->validate( [ 'alt_template' => str_repeat( 'x', 201 ) ] ) );
	}

	/**
	 * Test validate ignores unknown keys without failing.
	 */
	public function test_validate_ignores_unknown_keys(): void {
		$settings = new ImageSeoSettings();

		$this->assertSame( [], $settings->validate( [ 'unknown_key' => 'x' ] ) );
	}

	/**
	 * Test set stores normalized values and drops the rest.
	 */
	public function test_set_normalizes_and_drops(): void {
		$settings = new ImageSeoSettings();

		$this->assertTrue(
			$settings->set(
				[
					'runtime_alt'  => 1,
					'alt_template' => '%%image_filename%%',
					'evil_key'     => 'x',
				]
			)
		);

		$stored = $this->options[ ImageSeoSettings::OPTION ];

		$this->assertTrue( $stored['runtime_alt'] );
		$this->assertArrayNotHasKey( 'evil_key', $stored );
	}

	/**
	 * Test set drops unusable toggle strings instead of enabling automation.
	 */
	public function test_set_drops_toggle_strings(): void {
		$settings = new ImageSeoSettings();

		$this->assertFalse( $settings->set( [ 'runtime_alt' => 'on' ] ) );
		$this->assertSame( [], $this->options );
	}

	/**
	 * Test set truncates overlong templates instead of failing the save.
	 */
	public function test_set_truncates_overlong_template(): void {
		$settings = new ImageSeoSettings();

		$this->assertTrue( $settings->set( [ 'alt_template' => str_repeat( 'x', 300 ) ] ) );

		$stored = $this->options[ ImageSeoSettings::OPTION ];

		$this->assertSame( 200, strlen( $stored['alt_template'] ) );
	}

	/**
	 * Test set merges over stored values.
	 */
	public function test_set_merges_over_stored(): void {
		$this->options[ ImageSeoSettings::OPTION ] = [ 'runtime_alt' => true ];

		$settings = new ImageSeoSettings();

		$this->assertTrue( $settings->set( [ 'alt_template' => '%%image_title%%' ] ) );

		$stored = $this->options[ ImageSeoSettings::OPTION ];

		$this->assertTrue( $stored['runtime_alt'] );
		$this->assertSame( '%%image_title%%', $stored['alt_template'] );
	}

	/**
	 * Test a tampered non-string template fails closed on read.
	 */
	public function test_non_string_template_fails_closed_on_read(): void {
		$this->options[ ImageSeoSettings::OPTION ] = [
			'runtime_alt'  => true,
			'alt_template' => [ 'not', 'a', 'string' ],
		];

		$settings = new ImageSeoSettings();

		$this->assertSame( '', $settings->get( 'alt_template' ) );
		$this->assertFalse( $settings->isAltAutomationOn() );
	}

	/**
	 * Test the removed batch-size key is not persisted.
	 */
	public function test_removed_batch_size_key_is_dropped(): void {
		$settings = new ImageSeoSettings();

		$this->assertFalse( $settings->set( [ 'bulk_batch_size' => 10 ] ) );
		$this->assertSame( [], $this->options );
	}
}
