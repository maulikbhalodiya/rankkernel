<?php
/**
 * Elementor FAQ extraction, opt-in accordion schema.
 *
 * @package RankKernel
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace RankKernel\Modules\Elementor;

defined( 'ABSPATH' ) || exit;

use RankKernel\Modules\Metadata\Context;

/**
 * Adds Elementor accordion, toggle and tabs Q and A pairs to the schema graph.
 *
 * Opt-in per widget through the rankkernel_add_faq_schema switch,
 * registered on the accordion, toggle and tabs sections and off by
 * default. Merges through the rankkernel/schema/graph filter, never
 * builds a second graph: when the graph already holds an FAQPage node
 * the questions merge into it with dedupe, otherwise one FAQPage node
 * appends. Output is suppressed when Elementor native faq_schema is on
 * for those widgets. Answers with unresolved dynamic values are
 * skipped, never fabricated.
 */
final class ElementorFaq {
	/**
	 * Widget sections receiving the FAQ switch, as element and section.
	 *
	 * @var array<int, array{0: string, 1: string}>
	 */
	private const CONTROL_SECTIONS = [
		[ 'accordion', 'section_title' ],
		[ 'toggle', 'section_toggle' ],
		[ 'tabs', 'section_tabs' ],
	];

	/**
	 * Maximum questions, matching the FAQ piece cap.
	 */
	public const MAX_QUESTIONS = 100;

	/**
	 * Register the widget switch and the graph merge filter.
	 */
	public function register(): void {
		if ( ! ElementorModule::isElementorActive() ) {
			return;
		}

		if ( function_exists( 'add_action' ) ) {
			foreach ( self::CONTROL_SECTIONS as $section ) {
				add_action( 'elementor/element/' . $section[0] . '/' . $section[1] . '/before_section_end', [ $this, 'addFaqControl' ] );
			}
		}

		if ( function_exists( 'add_filter' ) ) {
			add_filter( 'rankkernel/schema/graph', [ $this, 'mergeFaq' ], 10, 2 );
		}
	}

	/**
	 * Add the FAQ schema switch to an accordion, toggle or tabs section.
	 *
	 * Runs on Elementor's section hooks; the element always offers
	 * add_control() there, but the guard keeps unit doubles and future
	 * Elementor shapes from fataling.
	 *
	 * @param mixed $element Elementor element instance.
	 */
	public function addFaqControl( mixed $element ): void {
		if ( ! is_object( $element ) || ! method_exists( $element, 'add_control' ) ) {
			return;
		}

		if ( ! class_exists( '\Elementor\Controls_Manager' ) ) {
			return;
		}

		$element->add_control(
			ElementorContent::FAQ_SETTING_KEY,
			[
				'label'        => function_exists( '__' ) ? __( 'Add FAQ Schema (RankKernel)', 'rankkernel' ) : 'Add FAQ Schema (RankKernel)',
				'description'  => function_exists( '__' ) ? __( 'Emit these questions as FAQPage structured data. Turn off Elementor\'s own FAQ Schema on this widget to avoid duplicate markup.', 'rankkernel' ) : 'Emit these questions as FAQPage structured data.',
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'default'      => '',
				'return_value' => 'yes',
			]
		);
	}

	/**
	 * Merge Elementor questions into the schema graph.
	 *
	 * @param mixed $graph Assembled graph nodes.
	 * @param mixed $ctx   Request context.
	 * @return array<int, mixed> Final graph.
	 */
	public function mergeFaq( mixed $graph, mixed $ctx ): array {
		$graph = is_array( $graph ) ? array_values( $graph ) : [];

		if ( ! $ctx instanceof Context ) {
			return $graph;
		}

		if ( 'post' !== $ctx->queriedType() || ! $ctx->isSingular() ) {
			return $graph;
		}

		$postId = $ctx->queriedId();

		if ( $postId <= 0 ) {
			return $graph;
		}

		if ( ! ElementorSaveBridge::isBuiltWithElementor( $postId ) ) {
			return $graph;
		}

		if ( $this->hasNativeFaqSchema( $postId ) ) {
			return $graph;
		}

		if ( class_exists( '\RankKernel\Modules\Elementor\ElementorContent' ) ) {
			$result = ElementorContent::extract( $postId );

			if ( ! empty( $result['truncated'] ) ) {
				return $graph;
			}

			$questions = $this->sanitizeRows( $result['faq'] );
		} else {
			$questions = $this->extractQuestions( $postId );
		}

		if ( [] === $questions ) {
			return $graph;
		}

		return $this->mergeIntoGraph( $graph, $ctx, $questions );
	}

	/**
	 * Whether Elementor native faq_schema is on for this post.
	 *
	 * Walks the _elementor_data document for a truthy faq_schema widget
	 * setting. Reads only, never writes.
	 *
	 * @param int $postId Post id.
	 * @return bool The result.
	 */
	public function hasNativeFaqSchema( int $postId ): bool {
		foreach ( $this->readDocumentData( $postId ) as $node ) {
			if ( ! is_array( $node ) ) {
				continue;
			}

			// Elementor stores the toggle in the widget settings; the
			// top-level key is checked too for forward compatibility.
			$settingsValue = null;

			if ( isset( $node['settings'] ) && is_array( $node['settings'] ) && array_key_exists( 'faq_schema', $node['settings'] ) ) {
				$settingsValue = $node['settings']['faq_schema'];
			} elseif ( array_key_exists( 'faq_schema', $node ) ) {
				$settingsValue = $node['faq_schema'];
			}

			if ( null !== $settingsValue && $this->isTruthy( $settingsValue ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Extract validated Q and A pairs for a post.
	 *
	 * Uses ElementorContent::extract()['faq'] rows, then sanitizes for
	 * dedupe and the question cap. Falls back to parsing accordion,
	 * toggle and tabs items from the _elementor_data document when that
	 * class is unavailable.
	 *
	 * @param int $postId Post id.
	 * @return array<int, array{question: string, answer: string}> Valid rows.
	 */
	public function extractQuestions( int $postId ): array {
		if ( ! class_exists( '\RankKernel\Modules\Elementor\ElementorContent' ) ) {
			return $this->sanitizeRows( $this->legacyRows( $postId ) );
		}

		return $this->sanitizeRows( ElementorContent::extract( $postId )['faq'] );
	}

	/**
	 * Raw Q and A rows from the _elementor_data document.
	 *
	 * Fallback for installs where the ElementorContent class is
	 * unavailable. Reads only, never writes.
	 *
	 * @param int $postId Post id.
	 * @return array<int, array{question: string, answer: string}> Raw rows.
	 */
	private function legacyRows( int $postId ): array {
		$rows = [];

		foreach ( $this->readDocumentData( $postId ) as $node ) {
			if ( ! is_array( $node ) || ! isset( $node['widgetType'] ) || ! is_string( $node['widgetType'] ) ) {
				continue;
			}

			if ( ! in_array( strtolower( $node['widgetType'] ), [ 'accordion', 'toggle', 'tabs' ], true ) ) {
				continue;
			}

			$settings = isset( $node['settings'] ) && is_array( $node['settings'] ) ? $node['settings'] : [];

			// Accordion, toggle and tabs widgets all repeat over tabs.
			if ( ! isset( $settings['tabs'] ) || ! is_array( $settings['tabs'] ) ) {
				continue;
			}

			foreach ( $settings['tabs'] as $item ) {
				if ( ! is_array( $item ) ) {
					continue;
				}

				$question = $item['tab_title'] ?? '';
				$answer   = $item['tab_content'] ?? '';

				$rows[] = [
					'question' => is_scalar( $question ) ? (string) $question : '',
					'answer'   => is_scalar( $answer ) ? (string) $answer : '',
				];
			}
		}

		return $rows;
	}

	/**
	 * Merge questions into the graph, into an existing FAQPage when present.
	 *
	 * @param array<int, mixed>                                   $graph     Assembled graph.
	 * @param Context                                             $ctx       Request context.
	 * @param array<int, array{question: string, answer: string}> $questions Valid rows.
	 * @return array<int, mixed> Final graph.
	 */
	private function mergeIntoGraph( array $graph, Context $ctx, array $questions ): array {
		$entities = [];

		foreach ( $questions as $row ) {
			$entities[] = [
				'@type'          => 'Question',
				'name'           => $row['question'],
				'acceptedAnswer' => [
					'@type' => 'Answer',
					'text'  => $row['answer'],
				],
			];
		}

		foreach ( $graph as $index => $node ) {
			if ( ! is_array( $node ) || ( $node['@type'] ?? '' ) !== 'FAQPage' ) {
				continue;
			}

			$existing = isset( $node['mainEntity'] ) && is_array( $node['mainEntity'] ) ? array_values( $node['mainEntity'] ) : [];
			$seen     = [];

			foreach ( $existing as $entity ) {
				if ( is_array( $entity ) && isset( $entity['name'] ) && is_string( $entity['name'] ) ) {
					$seen[ strtolower( trim( $entity['name'] ) ) ] = true;
				}
			}

			foreach ( $entities as $entity ) {
				$key = strtolower( trim( (string) $entity['name'] ) );

				if ( '' !== $key && ! isset( $seen[ $key ] ) && count( $existing ) < self::MAX_QUESTIONS ) {
					$seen[ $key ] = true;
					$existing[]   = $entity;
				}
			}

			$node['mainEntity'] = $existing;
			$graph[ $index ]    = $node;

			return array_values( $graph );
		}

		$permalink = $ctx->permalink();

		if ( '' === $permalink ) {
			return $graph;
		}

		$graph[] = [
			'@type'      => 'FAQPage',
			'@id'        => $permalink . '#faq',
			'mainEntity' => array_slice( $entities, 0, self::MAX_QUESTIONS ),
		];

		return array_values( $graph );
	}

	/**
	 * Sanitize raw rows to plain text Q and A pairs.
	 *
	 * Drops empty questions, unresolved dynamic values and duplicates on
	 * the lowercased trimmed question, caps at MAX_QUESTIONS.
	 *
	 * @param mixed $rows Raw rows.
	 * @return array<int, array{question: string, answer: string}> Valid rows.
	 */
	private function sanitizeRows( mixed $rows ): array {
		if ( ! is_array( $rows ) ) {
			return [];
		}

		$seen  = [];
		$valid = [];

		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$question = isset( $row['question'] ) ? self::plainText( (string) $row['question'] ) : '';

			if ( '' === $question || self::isUnresolved( (string) ( $row['question'] ?? '' ) ) ) {
				continue;
			}

			$answer = isset( $row['answer'] ) ? self::plainText( (string) $row['answer'] ) : '';

			if ( '' === $answer || self::isUnresolved( (string) ( $row['answer'] ?? '' ) ) ) {
				continue;
			}

			$key = strtolower( $question );

			if ( isset( $seen[ $key ] ) ) {
				continue;
			}

			$seen[ $key ] = true;
			$valid[]      = [
				'question' => $question,
				'answer'   => $answer,
			];

			if ( count( $valid ) >= self::MAX_QUESTIONS ) {
				break;
			}
		}

		return $valid;
	}

	/**
	 * Whether a raw value holds an unresolved dynamic tag.
	 *
	 * @param string $raw Raw value.
	 * @return bool The result.
	 */
	private static function isUnresolved( string $raw ): bool {
		return str_contains( $raw, '{{' ) || str_contains( $raw, '[elementor' );
	}

	/**
	 * Plain text for schema fields, all markup removed.
	 *
	 * @param string $text Raw value.
	 * @return string The result.
	 */
	private static function plainText( string $text ): string {
		$spaced = (string) preg_replace( '#<(?:br\s*/?|/(?:p|div|li|h[1-6]|td|tr|blockquote))\s*>#i', ' ', $text );

		if ( function_exists( 'wp_strip_all_tags' ) ) {
			$clean = wp_strip_all_tags( $spaced );
		} else {
			$clean = strip_tags( $spaced ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- Fallback for contexts without WP loaded, where wp_strip_all_tags is unavailable.
		}

		$clean = html_entity_decode( (string) $clean, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$clean = (string) preg_replace( '/\s+/u', ' ', $clean );

		return trim( $clean );
	}

	/**
	 * Truthy widget setting check without array coercion.
	 *
	 * @param mixed $value Raw setting.
	 * @return bool The result.
	 */
	private function isTruthy( mixed $value ): bool {
		if ( is_bool( $value ) ) {
			return $value;
		}

		if ( is_int( $value ) ) {
			return 1 === $value;
		}

		if ( is_string( $value ) ) {
			return in_array( strtolower( trim( $value ) ), [ '1', 'true', 'yes', 'on' ], true );
		}

		return false;
	}

	/**
	 * Read the _elementor_data document as a flat node list.
	 *
	 * @param int $postId Post id.
	 * @return array<int, mixed> Flat nodes, empty when unreadable.
	 */
	private function readDocumentData( int $postId ): array {
		if ( ! function_exists( 'get_post_meta' ) ) {
			return [];
		}

		$raw = get_post_meta( $postId, '_elementor_data', true );

		if ( is_array( $raw ) ) {
			$data = $raw;
		} elseif ( is_string( $raw ) && '' !== trim( $raw ) ) {
			$decoded = json_decode( $raw, true );

			if ( ! is_array( $decoded ) ) {
				return [];
			}

			$data = $decoded;
		} else {
			return [];
		}

		$flat = [];

		$this->flatten( $data, $flat );

		return $flat;
	}

	/**
	 * Flatten nested elements into one node list.
	 *
	 * @param mixed   $node Current node.
	 * @param mixed[] $flat Collected nodes.
	 */
	private function flatten( mixed $node, array &$flat ): void {
		if ( ! is_array( $node ) ) {
			return;
		}

		if ( array_is_list( $node ) ) {
			foreach ( $node as $item ) {
				$this->flatten( $item, $flat );
			}

			return;
		}

		$flat[] = $node;

		foreach ( [ 'elements', 'elements_cache', 'children' ] as $childKey ) {
			if ( isset( $node[ $childKey ] ) && is_array( $node[ $childKey ] ) ) {
				$this->flatten( $node[ $childKey ], $flat );
			}
		}

		if ( isset( $node['settings'] ) && is_array( $node['settings'] ) ) {
			foreach ( $node['settings'] as $setting ) {
				if ( is_array( $setting ) && array_is_list( $setting ) ) {
					$this->flatten( $setting, $flat );
				}
			}
		}
	}
}
