<?php
/**
 * ElementorContent adapter tests over stubbed post meta.
 *
 * @package RankKernel
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace RankKernel\Tests\Unit;

use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use RankKernel\Modules\Elementor\ElementorContent;

/**
 * Elementor Content Test.
 */
final class ElementorContentTest extends TestCase {
	/**
	 * Post meta store, keyed by post id then meta key.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $meta = [];

	/**
	 * Set up the test fixture.
	 */
	protected function setUp(): void {
		parent::setUp();
		\Brain\Monkey\setUp();

		if ( ! defined( 'ABSPATH' ) ) {
			define( 'ABSPATH', '/tmp/' );
		}

		$this->meta = [];

		Functions\when( 'get_post_meta' )->alias(
			function ( int $postId, string $key, bool $single = false ): mixed {
				$value = $this->meta[ $postId ][ $key ] ?? '';

				return $single ? $value : [ $value ];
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
	 * Build one element node.
	 *
	 * @param string              $id       Element id.
	 * @param string              $widget   Widget type, empty for containers.
	 * @param array<string,mixed> $settings Widget settings.
	 * @param array<int,mixed>    $children Child elements.
	 * @param string              $elType   Element type.
	 * @return array<string,mixed> Element node.
	 */
	private static function el( string $id, string $widget, array $settings = [], array $children = [], string $elType = 'widget' ): array {
		$node = [
			'id'       => $id,
			'elType'   => $elType,
			'settings' => $settings,
			'elements' => $children,
		];

		if ( '' !== $widget ) {
			$node['widgetType'] = $widget;
		}

		return $node;
	}

	/**
	 * Store `_elementor_data` for a post.
	 *
	 * @param int   $postId Post id.
	 * @param mixed $data   Meta value, array or JSON string.
	 */
	private function setElementorData( int $postId, mixed $data ): void {
		$this->meta[ $postId ]['_elementor_data'] = $data;
	}

	/**
	 * Store the Elementor edit mode for a post.
	 *
	 * @param int    $postId Post id.
	 * @param string $mode   Edit mode value.
	 */
	private function setEditMode( int $postId, string $mode ): void {
		$this->meta[ $postId ]['_elementor_edit_mode'] = $mode;
	}

	/**
	 * Store attachment alt text.
	 *
	 * @param int    $attachmentId Attachment id.
	 * @param string $alt          Alt text.
	 */
	private function setAlt( int $attachmentId, string $alt ): void {
		$this->meta[ $attachmentId ]['_wp_attachment_image_alt'] = $alt;
	}

	/**
	 * Nest one node inside containers to the given depth.
	 *
	 * @param int                 $levels Depth of container wrapping.
	 * @param array<string,mixed> $inner  Innermost node.
	 * @return array<int,mixed> Top-level element list.
	 */
	private static function nest( int $levels, array $inner ): array {
		$node = $inner;

		for ( $i = $levels; 0 < $i; --$i ) {
			$node = self::el( 'd' . $i, '', [], [ $node ], 'container' );
		}

		return [ $node ];
	}

	/**
	 * Test missing meta returns the empty result.
	 */
	public function test_extract_returns_empty_when_no_meta(): void {
		$this->assertSame(
			[
				'html'             => '',
				'text'             => '',
				'headings'         => [],
				'links'            => [],
				'images'           => [],
				'faq'              => [],
				'truncated'        => false,
				'truncated_fields' => [],
			],
			ElementorContent::extract( 11 )
		);
	}

	/**
	 * Test malformed JSON never fatals and returns empty.
	 */
	public function test_extract_returns_empty_for_malformed_json(): void {
		$this->setElementorData( 11, '{"elements":' );

		$this->assertSame( '', ElementorContent::extract( 11 )['text'] );
		$this->assertSame( [], ElementorContent::extract( 11 )['headings'] );
	}

	/**
	 * Test non-array payloads return empty without fatal.
	 */
	public function test_extract_returns_empty_for_non_array_input(): void {
		$this->setElementorData( 11, 42 );

		$result = ElementorContent::extract( 11 );

		$this->assertSame( '', $result['text'] );
		$this->assertSame( [], $result['faq'] );
	}

	/**
	 * Test a JSON string payload extracts like the array form.
	 */
	public function test_extract_handles_json_string(): void {
		$this->setElementorData(
			11,
			'[{"id":"a1","elType":"widget","widgetType":"heading","settings":{"title":"Hello","header_size":"h1"},"elements":[]}]'
		);

		$result = ElementorContent::extract( 11 );

		$this->assertSame(
			[
				[
					'level' => 1,
					'text'  => 'Hello',
				],
			],
			$result['headings']
		);
	}

	/**
	 * Test heading levels map from header_size with h2 default.
	 */
	public function test_extract_heading_levels(): void {
		$this->setElementorData(
			11,
			[
				self::el(
					'h1',
					'heading',
					[
						'title'       => 'One',
						'header_size' => 'h1',
					]
				),
				self::el(
					'h3',
					'heading',
					[
						'title'       => 'Three',
						'header_size' => 'H3',
					]
				),
				self::el(
					'hb',
					'heading',
					[
						'title'       => 'Bogus',
						'header_size' => 'massive',
					]
				),
				self::el( 'hm', 'heading', [ 'title' => 'Missing' ] ),
			]
		);

		$result = ElementorContent::extract( 11 );

		$this->assertSame(
			[
				[
					'level' => 1,
					'text'  => 'One',
				],
				[
					'level' => 3,
					'text'  => 'Three',
				],
				[
					'level' => 2,
					'text'  => 'Bogus',
				],
				[
					'level' => 2,
					'text'  => 'Missing',
				],
			],
			$result['headings']
		);
		$this->assertStringContainsString( '<h1>One</h1>', $result['html'] );
	}

	/**
	 * Test nested sections and containers extract in document order.
	 */
	public function test_extract_nested_containers(): void {
		$this->setElementorData(
			11,
			[
				self::el(
					's1',
					'',
					[],
					[
						self::el(
							'c1',
							'',
							[],
							[
								self::el(
									'h1',
									'heading',
									[
										'title'       => 'Nested title',
										'header_size' => 'h2',
									]
								),
								self::el( 't1', 'text-editor', [ 'editor' => '<p>Nested <strong>body</strong>.</p>' ] ),
							],
							'column'
						),
					],
					'section'
				),
			]
		);

		$result = ElementorContent::extract( 11 );

		$this->assertSame(
			[
				[
					'level' => 2,
					'text'  => 'Nested title',
				],
			],
			$result['headings']
		);
		$this->assertSame( "Nested title\nNested body .", $result['text'] );
	}

	/**
	 * Test icon-list repeaters extract text and links per row.
	 */
	public function test_extract_icon_list_repeater(): void {
		$this->setElementorData(
			11,
			[
				self::el(
					'il1',
					'icon-list',
					[
						'icon_list' => [
							[
								'text' => 'First',
								'link' => [ 'url' => 'https://example.com/1' ],
							],
							[ 'text' => 'Second' ],
							'not-a-row',
						],
					]
				),
			]
		);

		$result = ElementorContent::extract( 11 );

		$this->assertSame( "First\nSecond", $result['text'] );
		$this->assertSame(
			[
				[
					'url'  => 'https://example.com/1',
					'text' => 'First',
				],
			],
			$result['links']
		);
	}

	/**
	 * Test gallery ids record attachments without a source URL.
	 */
	public function test_extract_gallery_ids(): void {
		$this->setElementorData(
			11,
			[
				self::el( 'g1', 'image-gallery', [ 'wp_gallery' => [ 21, 22 ] ] ),
			]
		);

		$result = ElementorContent::extract( 11 );

		$this->assertSame(
			[
				[
					'src'           => '',
					'alt'           => '',
					'attachment_id' => 21,
				],
				[
					'src'           => '',
					'alt'           => '',
					'attachment_id' => 22,
				],
			],
			$result['images']
		);
	}

	/**
	 * Test buttons record links and skip empty URLs.
	 */
	public function test_extract_button_links(): void {
		$this->setElementorData(
			11,
			[
				self::el(
					'b1',
					'button',
					[
						'text' => 'Click me',
						'link' => [ 'url' => 'https://example.com/go' ],
					]
				),
				self::el(
					'b2',
					'button',
					[
						'text' => 'No target',
						'link' => [ 'url' => '' ],
					]
				),
			]
		);

		$result = ElementorContent::extract( 11 );

		$this->assertSame(
			[
				[
					'url'  => 'https://example.com/go',
					'text' => 'Click me',
				],
			],
			$result['links']
		);
		$this->assertStringContainsString( 'Click me', $result['text'] );
	}

	/**
	 * Test image alt resolves from attachment meta when data stores none.
	 */
	public function test_extract_resolves_image_alt_from_meta(): void {
		$this->setAlt( 31, 'Sunset Ridge' );
		$this->setElementorData(
			11,
			[
				self::el(
					'i1',
					'image',
					[
						'image'   => [
							'id'  => 31,
							'url' => 'https://example.com/r.jpg',
						],
						'caption' => 'Evening <em>view</em>.',
					]
				),
			]
		);

		$result = ElementorContent::extract( 11 );

		$this->assertSame(
			[
				[
					'src'           => 'https://example.com/r.jpg',
					'alt'           => 'Sunset Ridge',
					'attachment_id' => 31,
				],
			],
			$result['images']
		);
		$this->assertSame( 'Evening view .', $result['text'] );
	}

	/**
	 * Test a stored image alt wins over attachment meta.
	 */
	public function test_extract_prefers_stored_image_alt(): void {
		$this->setAlt( 32, 'Meta alt' );
		$this->setElementorData(
			11,
			[
				self::el(
					'i1',
					'image',
					[
						'image' => [
							'id'  => 32,
							'url' => 'https://example.com/l.jpg',
							'alt' => 'Lake',
						],
					]
				),
			]
		);

		$result = ElementorContent::extract( 11 );

		$this->assertSame( 'Lake', $result['images'][0]['alt'] );
	}

	/**
	 * Test dynamic-tagged values stay unresolved in static data mode.
	 */
	public function test_extract_leaves_dynamic_values_unresolved(): void {
		$this->setElementorData(
			11,
			[
				self::el(
					'h1',
					'heading',
					[
						'title'       => 'Stale fallback',
						'header_size' => 'h2',
						'__dynamic__' => [ 'title' => '[elementor-tag id="1"]' ],
					]
				),
				self::el( 't1', 'text-editor', [ 'editor' => '<p>Static body.</p>' ] ),
			]
		);

		$result = ElementorContent::extract( 11 );

		$this->assertSame( [], $result['headings'] );
		$this->assertSame( 'Static body.', $result['text'] );
	}

	/**
	 * Test the node cap truncates huge documents safely.
	 */
	public function test_extract_caps_nodes(): void {
		$elements = [];

		for ( $i = 0; 2001 > $i; ++$i ) {
			$elements[] = self::el(
				'n' . $i,
				'heading',
				[
					'title'       => 'T' . $i,
					'header_size' => 'h2',
				]
			);
		}

		$this->setElementorData( 11, $elements );

		$result = ElementorContent::extract( 11 );

		$this->assertCount( ElementorContent::MAX_NODES, $result['headings'] );
		$this->assertSame( 'T0', $result['headings'][0]['text'] );
		$this->assertSame( 'T1999', $result['headings'][1999]['text'] );
	}

	/**
	 * Test the node cap reports truncation with the nodes reason.
	 */
	public function test_extract_reports_truncation_when_nodes_capped(): void {
		$elements = [];

		for ( $i = 0; 2001 > $i; ++$i ) {
			$elements[] = self::el(
				'n' . $i,
				'heading',
				[
					'title'       => 'T' . $i,
					'header_size' => 'h2',
				]
			);
		}

		$this->setElementorData( 11, $elements );

		$result = ElementorContent::extract( 11 );

		$this->assertTrue( $result['truncated'] );
		$this->assertSame( [ 'nodes' ], $result['truncated_fields'] );
	}

	/**
	 * Test depth overflow reports truncation with the depth reason.
	 */
	public function test_extract_reports_truncation_when_depth_capped(): void {
		$deep   = self::nest(
			150,
			self::el(
				'deep',
				'heading',
				[
					'title'       => 'Too deep',
					'header_size' => 'h2',
				]
			)
		);
		$deep[] = self::el(
			'shallow',
			'heading',
			[
				'title'       => 'Shallow',
				'header_size' => 'h2',
			]
		);

		$this->setElementorData( 11, $deep );

		$result = ElementorContent::extract( 11 );

		$this->assertTrue( $result['truncated'] );
		$this->assertSame( [ 'depth' ], $result['truncated_fields'] );
	}

	/**
	 * Test the text budget reports truncation with the text reason.
	 */
	public function test_extract_reports_truncation_when_text_capped(): void {
		$elements = [];

		for ( $i = 0; 40 > $i; ++$i ) {
			$elements[] = self::el(
				't' . $i,
				'heading',
				[
					'title'       => str_repeat( 'a', 6000 ),
					'header_size' => 'h2',
				]
			);
		}

		$this->setElementorData( 11, $elements );

		$result = ElementorContent::extract( 11 );

		$this->assertTrue( $result['truncated'] );
		$this->assertSame( [ 'text' ], $result['truncated_fields'] );
	}

	/**
	 * Test the links budget reports truncation with the links reason.
	 */
	public function test_extract_reports_truncation_when_links_capped(): void {
		$rows = [];

		for ( $i = 0; 5001 > $i; ++$i ) {
			$rows[] = [
				'text' => 'L' . $i,
				'link' => [ 'url' => 'https://example.com/' . $i ],
			];
		}

		$this->setElementorData(
			11,
			[ self::el( 'il-big', 'icon-list', [ 'icon_list' => $rows ] ) ]
		);

		$result = ElementorContent::extract( 11 );

		$this->assertTrue( $result['truncated'] );
		$this->assertSame( [ 'links-images' ], $result['truncated_fields'] );
		$this->assertCount( ElementorContent::MAX_LINKS_IMAGES, $result['links'] );
	}

	/**
	 * Test ordinary extractions report no truncation.
	 */
	public function test_extract_reports_no_truncation_for_small_document(): void {
		$this->setElementorData(
			11,
			[
				self::el(
					'h1',
					'heading',
					[
						'title'       => 'Hello',
						'header_size' => 'h2',
					]
				),
			]
		);

		$result = ElementorContent::extract( 11 );

		$this->assertFalse( $result['truncated'] );
		$this->assertSame( [], $result['truncated_fields'] );

		$empty = ElementorContent::extract( 12 );

		$this->assertFalse( $empty['truncated'] );
		$this->assertSame( [], $empty['truncated_fields'] );
	}

	/**
	 * Test depth overflow is skipped without fatal.
	 */
	public function test_extract_survives_deep_nesting(): void {
		$deep   = self::nest(
			150,
			self::el(
				'deep',
				'heading',
				[
					'title'       => 'Too deep',
					'header_size' => 'h2',
				]
			)
		);
		$deep[] = self::el(
			'shallow',
			'heading',
			[
				'title'       => 'Shallow',
				'header_size' => 'h2',
			]
		);

		$this->setElementorData( 11, $deep );

		$result = ElementorContent::extract( 11 );

		$this->assertSame(
			[
				[
					'level' => 2,
					'text'  => 'Shallow',
				],
			],
			$result['headings']
		);
		$this->assertStringNotContainsString( 'Too deep', $result['text'] );
	}

	/**
	 * Test shortcode widgets contribute nothing to text or HTML.
	 */
	public function test_extract_excludes_shortcode_from_text(): void {
		$this->setElementorData(
			11,
			[
				self::el( 's1', 'shortcode', [ 'shortcode' => '[gallery ids="1,2"]' ] ),
			]
		);

		$result = ElementorContent::extract( 11 );

		$this->assertSame( '', $result['text'] );
		$this->assertSame( '', $result['html'] );
		$this->assertSame( [], $result['headings'] );
		$this->assertSame( [], $result['links'] );
	}

	/**
	 * Test FAQ extraction from accordion, toggle, and tabs, including nesting.
	 */
	public function test_extract_faq(): void {
		$this->setElementorData(
			11,
			[
				self::el(
					'a1',
					'accordion',
					[
						'rankkernel_add_faq_schema' => 'yes',
						'tabs'                      => [
							[
								'tab_title'   => 'When?',
								'tab_content' => '<p>Use <strong>water</strong> &amp; sun.</p>',
							],
							[
								'tab_title'   => 'Unanswered',
								'tab_content' => '',
							],
							[
								'tab_title'   => '',
								'tab_content' => '<p>Orphan answer.</p>',
							],
						],
					],
					[
						self::el(
							'a2',
							'accordion',
							[
								'rankkernel_add_faq_schema' => 'yes',
								'tabs' => [
									[
										'tab_title'   => 'Nested?',
										'tab_content' => '<p>Nested answer.</p>',
									],
								],
							]
						),
					]
				),
				self::el(
					't1',
					'toggle',
					[
						'rankkernel_add_faq_schema' => 'yes',
						'tabs'                      => [
							[
								'tab_title'   => 'Toggle?',
								'tab_content' => '<p>Toggle answer.</p>',
							],
						],
					]
				),
				self::el(
					'tb1',
					'tabs',
					[
						'rankkernel_add_faq_schema' => 'yes',
						'tabs'                      => [
							[
								'tab_title'   => 'Tab?',
								'tab_content' => '<p>Tab answer.</p>',
							],
						],
					]
				),
				self::el(
					'plain1',
					'accordion',
					[
						'tabs' => [
							[
								'tab_title'   => 'Unmarked?',
								'tab_content' => '<p>Unmarked answer.</p>',
							],
						],
					]
				),
			]
		);

		$result = ElementorContent::extract( 11 );

		$this->assertSame(
			[
				[
					'question' => 'When?',
					'answer'   => 'Use water & sun.',
				],
				[
					'question' => 'Nested?',
					'answer'   => 'Nested answer.',
				],
				[
					'question' => 'Toggle?',
					'answer'   => 'Toggle answer.',
				],
				[
					'question' => 'Tab?',
					'answer'   => 'Tab answer.',
				],
			],
			$result['faq']
		);
		$this->assertStringContainsString( 'Orphan answer.', $result['text'] );
		$this->assertStringContainsString( 'Unmarked answer.', $result['text'] );
		$this->assertStringNotContainsString( 'Unmarked?', implode( ' ', array_column( $result['faq'], 'question' ) ) );
	}

	/**
	 * Test testimonial, box, HTML, divider, anchor, and video widgets.
	 */
	public function test_extract_misc_widgets(): void {
		$this->setElementorData(
			11,
			[
				self::el(
					'te1',
					'testimonial',
					[
						'content' => '<p>Lovely stay.</p>',
						'name'    => 'Ann',
						'job'     => 'Surfer',
						'link'    => [ 'url' => 'https://example.com/ann' ],
					]
				),
				self::el(
					'ib1',
					'icon-box',
					[
						'title_text'       => 'Fast',
						'description_text' => 'Very <em>fast</em>.',
					]
				),
				self::el( 'h1', 'html', [ 'html' => '<p>Hi <em>there</em></p><script>alert(1)</script>' ] ),
				self::el( 'v1', 'video', [ 'youtube_url' => 'https://youtube.com/watch?v=x' ] ),
				self::el( 'd1', 'divider', [ 'text' => '***' ] ),
				self::el( 'm1', 'menu-anchor', [ 'anchor' => 'contact' ] ),
			]
		);

		$result = ElementorContent::extract( 11 );

		foreach ( [ 'Lovely stay.', 'Ann', 'Surfer', 'Fast', 'Very fast .', 'Hi there', '***', 'contact' ] as $expected ) {
			$this->assertStringContainsString( $expected, $result['text'] );
		}

		$this->assertSame(
			[
				[
					'url'  => 'https://example.com/ann',
					'text' => 'Ann',
				],
			],
			$result['links']
		);
		$this->assertStringNotContainsString( 'youtube', $result['text'] );
		$this->assertStringNotContainsString( 'alert', $result['text'] );
		$this->assertSame( [], $result['faq'] );
	}

	/**
	 * Test responsive tablet values apply when the desktop key is missing.
	 */
	public function test_extract_responsive_fallback(): void {
		$this->setElementorData(
			11,
			[
				self::el(
					'h1',
					'heading',
					[
						'header_size'  => 'h3',
						'title_tablet' => 'Tablet Title',
					]
				),
			]
		);

		$result = ElementorContent::extract( 11 );

		$this->assertSame(
			[
				[
					'level' => 3,
					'text'  => 'Tablet Title',
				],
			],
			$result['headings']
		);
	}

	/**
	 * Test carousel slides extract images and links.
	 */
	public function test_extract_carousel(): void {
		$this->setElementorData(
			11,
			[
				self::el(
					'c1',
					'image-carousel',
					[
						'carousel' => [
							[
								'id'   => 41,
								'url'  => 'https://example.com/c.jpg',
								'link' => [ 'url' => 'https://example.com/go' ],
							],
							'not-a-slide',
						],
					]
				),
			]
		);

		$result = ElementorContent::extract( 11 );

		$this->assertSame(
			[
				[
					'src'           => 'https://example.com/c.jpg',
					'alt'           => '',
					'attachment_id' => 41,
				],
			],
			$result['images']
		);
		$this->assertSame(
			[
				[
					'url'  => 'https://example.com/go',
					'text' => '',
				],
			],
			$result['links']
		);
	}

	/**
	 * Test unknown widgets never leak settings into text.
	 */
	public function test_extract_skips_unknown_widgets(): void {
		$this->setElementorData(
			11,
			[
				self::el(
					'x1',
					'fancy-slider',
					[
						'text'  => 'Promo',
						'title' => 'Promo Title',
						'css'   => '.promo{color:red}',
					]
				),
			]
		);

		$result = ElementorContent::extract( 11 );

		$this->assertSame( '', $result['text'] );
		$this->assertSame( '', $result['html'] );
	}

	/**
	 * Test container links record with empty anchor text.
	 */
	public function test_extract_container_link(): void {
		$this->setElementorData(
			11,
			[
				self::el( 'c1', '', [ 'link' => [ 'url' => 'https://example.com/more' ] ], [], 'container' ),
			]
		);

		$result = ElementorContent::extract( 11 );

		$this->assertSame(
			[
				[
					'url'  => 'https://example.com/more',
					'text' => '',
				],
			],
			$result['links']
		);
		$this->assertSame( '', $result['text'] );
	}

	/**
	 * Test isBuiltWith falls back to the edit mode meta.
	 */
	public function test_is_built_with_meta_fallback(): void {
		$this->setEditMode( 11, 'builder' );
		$this->setEditMode( 12, 'draft' );

		$this->assertTrue( ElementorContent::isBuiltWith( 11 ) );
		$this->assertFalse( ElementorContent::isBuiltWith( 12 ) );
		$this->assertFalse( ElementorContent::isBuiltWith( 13 ) );
		$this->assertFalse( ElementorContent::isBuiltWith( 0 ) );
	}
}
