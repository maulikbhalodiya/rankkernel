<?php
/**
 * Elementor breadcrumbs widget tests.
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
use RankKernel\Modules\Elementor\ElementorBreadcrumbsWidget;

require_once __DIR__ . '/ElementorPresenceStub.php';
require_once __DIR__ . '/ElementorWidgetBaseStub.php';
require_once __DIR__ . '/ElementorWidgetsManagerDouble.php';

/**
 * Elementor breadcrumbs widget tests.
 */
final class ElementorBreadcrumbsWidgetTest extends TestCase {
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
		Functions\when( 'add_action' )->alias(
			function ( string $hook ): bool {
				$this->hooks[] = $hook;

				return true;
			}
		);
		Functions\when( 'add_filter' )->justReturn( true );
	}

	/**
	 * Tear down the test fixture.
	 */
	protected function tearDown(): void {
		\Brain\Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Test no registration happens without Elementor.
	 */
	public function test_no_registration_without_elementor(): void {
		$this->assertFalse( class_exists( '\Elementor\Widget_Base' ) );

		$widget = new ElementorBreadcrumbsWidget();

		$widget->register();

		$this->assertSame( [], $this->hooks );
	}

	/**
	 * Test registerWidget ignores an invalid manager.
	 */
	public function test_register_widget_ignores_invalid_manager(): void {
		$widget = new ElementorBreadcrumbsWidget();

		$widget->registerWidget( null );
		$widget->registerWidget( 'not-an-object' );

		$this->assertSame( [], $this->hooks );
	}

	/**
	 * Test widget registration and name with Elementor present.
	 *
	 * Isolated: the Elementor class aliases would flip the presence
	 * gates of every other suite in a shared process.
	 */
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_registration_with_elementor_present(): void {
		if ( ! class_exists( '\Elementor\Widget_Base', false ) ) {
			class_alias( ElementorWidgetBaseStub::class, '\Elementor\Widget_Base' );
		}

		if ( ! class_exists( '\Elementor\Plugin', false ) ) {
			class_alias( ElementorPresenceStub::class, '\Elementor\Plugin' );
		}

		$this->assertTrue( class_exists( '\Elementor\Widget_Base' ) );

		$widget  = new ElementorBreadcrumbsWidget();
		$manager = new ElementorWidgetsManagerDouble();

		$widget->register();

		$this->assertContains( 'elementor/widgets/register', $this->hooks );

		$widget->registerWidget( $manager );

		$this->assertSame( [ ElementorBreadcrumbsWidget::WIDGET_NAME ], $manager->registered );
		$this->assertSame( 'rankkernel-breadcrumbs', ElementorBreadcrumbsWidget::WIDGET_NAME );
	}
}
