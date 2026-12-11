<?php
/**
 * Elementor FAQ extraction tests.
 *
 * @package RankKernel
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace RankKernel\Tests\Unit;

use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use RankKernel\Modules\Elementor\ElementorFaq;
use RankKernel\Modules\Metadata\Context;
use RankKernel\Settings\SettingsStore;

require_once __DIR__ . '/ElementorFaqFakeQuery.php';
require_once __DIR__ . '/ElementorControlsManagerStub.php';

/**
 * Elementor FAQ tests.
 */
final class ElementorFaqTest extends TestCase {
	/**
	 * Post meta double, keyed by meta key.
	 *
	 * @var array<string, mixed>
	 */
	private array $meta = [];

	/**
	 * Set up the test fixture.
	 */
	protected function setUp(): void {
		parent::setUp();
		\Brain\Monkey\setUp();

		$this->meta = [
			'_elementor_edit_mode' => 'builder',
			'_elementor_data'      => '[{"id":"a1","elType":"widget","widgetType":"accordion","settings":{"rankkernel_add_faq_schema":"yes","tabs":[{"tab_title":"What is Elementor?","tab_content":"<p>A page builder.</p>"},{"tab_title":"Is it free?","tab_content":"<p>Yes, with pro addons.</p>"}]},"elements":[]}]',
		];

		Functions\when( 'get_post_meta' )->alias(
			function ( int $postId, string $key, bool $single ): mixed {
				unset( $postId, $single );

				return $this->meta[ $key ] ?? '';
			}
		);
		Functions\when( 'get_permalink' )->alias( static fn ( int $postId ): string => 'https://example.com/p/' . $postId . '/' );
		Functions\when( 'register_meta' )->justReturn( true );
		Functions\when( 'add_filter' )->justReturn( true );
		Functions\when( 'add_action' )->justReturn( true );
		Functions\when( 'current_user_can' )->alias( static fn (): bool => true );
		Functions\when( 'is_preview' )->justReturn( false );
		Functions\when( 'is_feed' )->justReturn( false );
		Functions\when( 'wp_strip_all_tags' )->alias( static fn ( string $v ): string => strip_tags( $v ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- test stub mirrors wp_strip_all_tags.
	}

	/**
	 * Tear down the test fixture.
	 */
	protected function tearDown(): void {
		\Brain\Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Build a singular post context for post 42.
	 *
	 * @return Context The result.
	 */
	private static function singularContext(): Context {
		return new Context( new ElementorFaqFakeQuery(), new SettingsStore() );
	}

	/**
	 * Test a widget without the switch leaves the graph untouched.
	 */
	public function test_widget_without_switch_leaves_graph_untouched(): void {
		$this->meta['_elementor_data'] = '[{"id":"a1","elType":"widget","widgetType":"accordion","settings":{"tabs":[{"tab_title":"What is Elementor?","tab_content":"<p>A page builder.</p>"}]},"elements":[]}]';

		$faq   = new ElementorFaq();
		$graph = [ [ '@type' => 'WebPage' ] ];

		$this->assertSame( $graph, $faq->mergeFaq( $graph, self::singularContext() ) );
	}

	/**
	 * Test an accordion opt-in appends an FAQPage entity.
	 */
	public function test_accordion_opt_in_appends_faq_entity(): void {
		$faq   = new ElementorFaq();
		$graph = $faq->mergeFaq( [], self::singularContext() );

		$this->assertCount( 1, $graph );
		$this->assertSame( 'FAQPage', $graph[0]['@type'] );
		$this->assertSame( 'https://example.com/p/42/#faq', $graph[0]['@id'] );
		$this->assertCount( 2, $graph[0]['mainEntity'] );
		$this->assertSame( 'What is Elementor?', $graph[0]['mainEntity'][0]['name'] );
		$this->assertSame( 'A page builder.', $graph[0]['mainEntity'][0]['acceptedAnswer']['text'] );
	}

	/**
	 * Test an existing FAQPage merges without duplication.
	 */
	public function test_existing_faq_page_merges_without_duplication(): void {
		$faq = new ElementorFaq();

		$graph = [
			[
				'@type'      => 'FAQPage',
				'@id'        => 'https://example.com/p/42/#faq',
				'mainEntity' => [
					[
						'@type'          => 'Question',
						'name'           => 'What is Elementor?',
						'acceptedAnswer' => [
							'@type' => 'Answer',
							'text'  => 'A page builder.',
						],
					],
				],
			],
		];

		$merged = $faq->mergeFaq( $graph, self::singularContext() );

		$this->assertCount( 1, $merged );
		$this->assertCount( 2, $merged[0]['mainEntity'] );
	}

	/**
	 * Test native Elementor faq_schema suppresses output.
	 */
	public function test_native_faq_schema_suppresses_output(): void {
		$this->meta['_elementor_data'] = '[{"id":"a2","elType":"widget","widgetType":"accordion","settings":{"faq_schema":"yes","tabs":[{"tab_title":"What is Elementor?","tab_content":"<p>A page builder.</p>"}]},"elements":[]}]';

		$faq = new ElementorFaq();

		$this->assertTrue( $faq->hasNativeFaqSchema( 42 ) );
		$this->assertSame( [], $faq->mergeFaq( [], self::singularContext() ) );
	}

	/**
	 * Test a non-Elementor post never emits FAQ schema.
	 *
	 * The regression this guards: without the builder gate, any post
	 * whose meta happened to contain accordion-shaped data would emit
	 * FAQPage markup.
	 */
	public function test_non_builder_post_emits_nothing(): void {
		$this->meta['_elementor_edit_mode'] = '';

		$faq = new ElementorFaq();

		$this->assertSame( [], $faq->mergeFaq( [], self::singularContext() ) );
	}

	/**
	 * Test unresolved dynamic values are skipped.
	 */
	public function test_unresolved_dynamic_values_are_skipped(): void {
		$this->meta['_elementor_data'] = '[{"id":"t1","elType":"widget","widgetType":"toggle","settings":{"rankkernel_add_faq_schema":"yes","tabs":[{"tab_title":"{{ dynamic.title }}","tab_content":"<p>Dynamic answer.</p>"},{"tab_title":"Static question?","tab_content":"<p>Static answer.</p>"}]},"elements":[]}]';

		$faq       = new ElementorFaq();
		$questions = $faq->extractQuestions( 42 );

		$this->assertCount( 1, $questions );
		$this->assertSame( 'Static question?', $questions[0]['question'] );
	}

	/**
	 * Test the widget control registers the RankKernel switch.
	 */
	public function test_add_faq_control_registers_switch(): void {
		$element = new class() {
			/**
			 * Recorded controls.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $controls = [];

			/**
			 * Record a control definition.
			 *
			 * @param string               $name Control name.
			 * @param array<string, mixed> $args Control args.
			 */
			public function add_control( string $name, array $args ): void {
				$this->controls[ $name ] = $args;
			}
		};

		Functions\when( '__' )->alias( static fn ( string $text ): string => $text );

		( new ElementorFaq() )->addFaqControl( $element );

		$this->assertArrayHasKey( 'rankkernel_add_faq_schema', $element->controls );

		$control = $element->controls['rankkernel_add_faq_schema'];

		$this->assertSame( 'yes', $control['return_value'] );
		$this->assertSame( '', $control['default'] );
		$this->assertStringContainsString( 'duplicate', strtolower( (string) $control['description'] ) );
	}

	/**
	 * Test the control registration skips non-element input.
	 */
	public function test_add_faq_control_skips_invalid_element(): void {
		$faq = new ElementorFaq();

		$faq->addFaqControl( null );
		$faq->addFaqControl( new \stdClass() );

		$this->expectNotToPerformAssertions();
	}

	/**
	 * Test truncated extraction skips the FAQ merge.
	 */
	public function test_truncated_extraction_skips_faq_merge(): void {
		$nodes   = [];
		$nodes[] = [
			'id'         => 'a1',
			'elType'     => 'widget',
			'widgetType' => 'accordion',
			'settings'   => [
				'rankkernel_add_faq_schema' => 'yes',
				'tabs'                      => [
					[
						'tab_title'   => 'Capped question?',
						'tab_content' => '<p>Capped answer.</p>',
					],
				],
			],
			'elements'   => [],
		];

		for ( $i = 0; 2000 > $i; ++$i ) {
			$nodes[] = [
				'id'         => 'h' . $i,
				'elType'     => 'widget',
				'widgetType' => 'heading',
				'settings'   => [
					'title'       => 'T' . $i,
					'header_size' => 'h2',
				],
				'elements'   => [],
			];
		}

		$this->meta['_elementor_data'] = $nodes;

		$faq = new ElementorFaq();

		$this->assertNotEmpty( $faq->extractQuestions( 42 ) );
		$this->assertSame( [], $faq->mergeFaq( [], self::singularContext() ) );
	}
}
