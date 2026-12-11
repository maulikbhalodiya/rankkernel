<?php
/**
 * Elementor save bridge, recompute saved analysis on document save.
 *
 * @package RankKernel
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace RankKernel\Modules\Elementor;

defined( 'ABSPATH' ) || exit;

use RankKernel\Modules\Analysis\AnalysisSaveHandler;
use RankKernel\Modules\Analysis\AnalysisScore;

/**
 * Recomputes the stored analysis score when Elementor saves a document.
 *
 * The run reuses the AnalysisSaveHandler path, so the Elementor save and
 * the block editor save store the same record. Library templates are
 * skipped. Nothing here ever writes an _elementor_* key.
 *
 * The resolved HTML prefers ElementorContent::extract()['html'] and falls
 * back to post_content. The score engine consumes the saved row today, so
 * the resolved value documents the intended source until the engine
 * accepts injected HTML.
 */
final class ElementorSaveBridge {
	/**
	 * Score service for the save handler.
	 *
	 * @var AnalysisScore|null
	 */
	private ?AnalysisScore $score;

	/**
	 * Save handler, injected in tests.
	 *
	 * @var AnalysisSaveHandler|null
	 */
	private ?AnalysisSaveHandler $handler;

	/**
	 * Constructor.
	 *
	 * @param AnalysisScore|null       $score   Optional score service, for tests.
	 * @param AnalysisSaveHandler|null $handler Optional save handler, for tests.
	 */
	public function __construct( ?AnalysisScore $score = null, ?AnalysisSaveHandler $handler = null ) {
		$this->score   = $score;
		$this->handler = $handler;
	}

	/**
	 * Register the document save hook.
	 */
	public function register(): void {
		if ( ! ElementorModule::isElementorActive() ) {
			return;
		}

		add_action( 'elementor/document/after_save', [ $this, 'handle' ], 10, 2 );
	}

	/**
	 * Recompute the saved analysis for an Elementor document save.
	 *
	 * @param mixed $document Elementor document instance.
	 * @param mixed $data     Saved data, unused.
	 */
	public function handle( mixed $document, mixed $data = null ): void {
		unset( $data );

		$postId = $this->documentPostId( $document );

		if ( $postId <= 0 ) {
			return;
		}

		if ( function_exists( 'wp_is_post_autosave' ) && wp_is_post_autosave( $postId ) ) {
			return;
		}

		if ( function_exists( 'wp_is_post_revision' ) && wp_is_post_revision( $postId ) ) {
			return;
		}

		$postType = function_exists( 'get_post_type' ) ? (string) get_post_type( $postId ) : '';

		// EL-009: library templates never carry a score.
		if ( 'elementor_library' === $postType ) {
			return;
		}

		if ( '' !== $postType && ! AnalysisScore::isSupportedType( $postType ) ) {
			return;
		}

		// Capability check matching the document edit.
		if ( function_exists( 'current_user_can' ) && ! current_user_can( 'edit_post', $postId ) ) {
			return;
		}

		if ( ! self::isBuiltWithElementor( $postId ) ) {
			return;
		}

		// Resolve the source HTML for the record the handler stores.
		// Elementor documents keep their content outside post_content,
		// so the adapter extract is passed explicitly; everything else
		// reads the post row as before.
		$html = $this->resolveHtml( $postId );

		$this->saveHandler()->handle( $postId, null, $html );
	}

	/**
	 * Whether a post was built with Elementor.
	 *
	 * Prefers the ElementorContent verdict, falls back to the edit mode
	 * meta read when that class is unavailable. Reads only, never writes.
	 *
	 * @param int $postId Post id.
	 * @return bool The result.
	 */
	public static function isBuiltWithElementor( int $postId ): bool {
		if ( $postId <= 0 ) {
			return false;
		}

		if ( class_exists( '\RankKernel\Modules\Elementor\ElementorContent' ) ) {
			return ElementorContent::isBuiltWith( $postId );
		}

		if ( ! function_exists( 'get_post_meta' ) ) {
			return false;
		}

		return 'builder' === get_post_meta( $postId, '_elementor_edit_mode', true );
	}

	/**
	 * Post id from an Elementor document instance.
	 *
	 * @param mixed $document Document instance.
	 * @return int Post id, zero when it cannot be resolved.
	 */
	private function documentPostId( mixed $document ): int {
		if ( is_object( $document ) && method_exists( $document, 'get_main_id' ) ) {
			$id = $document->get_main_id();

			if ( is_numeric( $id ) ) {
				return (int) $id;
			}
		}

		if ( is_object( $document ) && method_exists( $document, 'get_id' ) ) {
			$id = $document->get_id();

			if ( is_numeric( $id ) ) {
				return (int) $id;
			}
		}

		return 0;
	}

	/**
	 * Resolve the HTML source for a post.
	 *
	 * Uses ElementorContent::extract()['html']. When that class is
	 * unavailable, falls back to post_content. Returns an empty string
	 * when no source resolves.
	 *
	 * @param int $postId Post id.
	 * @return string The result.
	 */
	public function resolveHtml( int $postId ): string {
		if ( ! class_exists( '\RankKernel\Modules\Elementor\ElementorContent' ) ) {
			if ( ! function_exists( 'get_post_field' ) ) {
				return '';
			}

			$field = get_post_field( 'post_content', $postId );

			return is_string( $field ) ? $field : '';
		}

		return ElementorContent::extract( $postId )['html'];
	}

	/**
	 * Save handler, built lazily with the injected score service.
	 *
	 * @return AnalysisSaveHandler The result.
	 */
	private function saveHandler(): AnalysisSaveHandler {
		if ( null !== $this->handler ) {
			return $this->handler;
		}

		$this->handler = new AnalysisSaveHandler( $this->score ?? new AnalysisScore() );

		return $this->handler;
	}
}
