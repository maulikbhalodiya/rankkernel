<?php
/**
 * Image SEO module tests.
 *
 * @package RankKernel
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace RankKernel\Tests\Unit;

use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RankKernel\Modules\ImageSeo\ImageSeoModule;
use RankKernel\Modules\ImageSeo\ImageSeoSettings;
use RankKernel\Modules\ModuleEnableMap;

/**
 * Image SEO Module Test.
 */
final class ImageSeoModuleTest extends TestCase {
	/**
	 * Registered hooks.
	 *
	 * @var array<int, string>
	 */
	private array $hooks = [];

	/**
	 * Set up the test fixture.
	 */
	protected function setUp(): void {
		parent::setUp();
		\Brain\Monkey\setUp();

		$this->hooks = [];

		Functions\when( '__' )->alias( static fn ( string $v ): string => $v );
		Functions\when( 'wp_strip_all_tags' )->alias( static fn ( string $v ): string => strip_tags( $v ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- test stub mirrors wp_strip_all_tags.
		Functions\when( 'update_option' )->justReturn( true );
			Functions\when( 'get_option' )->alias(
				function ( string $key, mixed $fallback = false ): mixed {
					if ( 'rankkernel_modules' === $key && isset( $GLOBALS['rk_modules_map'] ) && is_array( $GLOBALS['rk_modules_map'] ) ) {
						return $GLOBALS['rk_modules_map'];
					}

					return $fallback;
				}
			);
		Functions\when( 'add_action' )->justReturn( true );
		Functions\when( 'add_filter' )->alias(
			function ( string $hook ): bool {
				$this->hooks[] = $hook;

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
	 * Build an enable map double from a raw modules list.
	 *
	 * @param string[] $ids Enabled module ids.
	 * @return ModuleEnableMap The result.
	 */
	private static function mapWith( array $ids ): ModuleEnableMap {
		$GLOBALS['rk_modules_map'] = $ids;

		return new ModuleEnableMap();
	}

	/**
	 * Test module identity contract.
	 */
	public function test_identity_contract(): void {
		$module = new ImageSeoModule();

		$this->assertSame( 'image-seo', $module->getId() );
		$this->assertSame( [], $module->dependsOn() );
		$this->assertIsInt( $module->getPriority() );
	}

	/**
	 * Test disabled module boots zero hooks.
	 */
	public function test_disabled_module_boots_zero_hooks(): void {
		$enableMap = self::mapWith( [] );
		$settings  = new ImageSeoSettings();
		$module    = new ImageSeoModule( $settings, $enableMap );

		$this->assertFalse( $module->isEnabled() );

		$module->register();
		$module->boot();

		$this->assertSame( [], $this->hooks );
	}

	/**
	 * Test enabled module without automation registers zero hooks.
	 */
	public function test_enabled_module_without_automation_registers_zero_hooks(): void {
		$enableMap = self::mapWith( [ 'image-seo' ] );

		$settings = new ImageSeoSettings();
		$this->assertFalse( $settings->isAltAutomationOn() );
		$this->assertFalse( $settings->isTitleAutomationOn() );

		$module = new ImageSeoModule( $settings, $enableMap );

		$this->assertTrue( $module->isEnabled() );

		$module->register();
		$module->boot();

		$this->assertSame( [], $this->hooks );
	}

	/**
	 * Test enabled module with alt automation registers the content filter.
	 *
	 * Isolated: the Tag Processor double defines a global class name,
	 * and loading it in the shared process would flip the class_exists
	 * gates of unrelated suites.
	 */
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_enabled_module_with_alt_automation_registers_hooks(): void {
		require_once __DIR__ . '/WpHtmlTagProcessorDouble.php';
		$settings = new ImageSeoSettings();
		$settings->set(
			[
				'runtime_alt'  => true,
				'alt_template' => '%%image_filename%%',
			]
		);

		$enableMap = self::mapWith( [ 'image-seo' ] );
		$module    = new ImageSeoModule( $settings, $enableMap );

		$module->register();
		$module->boot();

		$this->assertContains( 'the_content', $this->hooks );
		$this->assertContains( 'post_thumbnail_html', $this->hooks );
	}

	/**
	 * Test title automation alone does not enable alt automation.
	 *
	 * Isolated for the same global class reason as the alt hook test.
	 */
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_title_only_automation_registers_hooks_without_alt(): void {
		require_once __DIR__ . '/WpHtmlTagProcessorDouble.php';
		$settings = new ImageSeoSettings();
		$settings->set(
			[
				'runtime_title'  => true,
				'title_template' => '%%image_title%%',
			]
		);

		$enableMap = self::mapWith( [ 'image-seo' ] );
		$module    = new ImageSeoModule( $settings, $enableMap );

		$module->register();
		$module->boot();

		// Hooks register (title automation is on) but alt stays off.
		$this->assertContains( 'the_content', $this->hooks );
		$this->assertFalse( $settings->isAltAutomationOn() );
		$this->assertTrue( $settings->isTitleAutomationOn() );
	}
}
