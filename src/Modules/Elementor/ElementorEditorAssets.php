<?php
/**
 * Elementor editor assets, panel scripts and styles.
 *
 * @package RankKernel
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace RankKernel\Modules\Elementor;

defined( 'ABSPATH' ) || exit;

use RankKernel\Admin\MetadataBox;
use RankKernel\Modules\Metadata\MetaPayload;
use RankKernel\Modules\Metadata\PrimaryTerm;
use RankKernel\Modules\Metadata\TagsReplacer;
use RankKernel\Modules\ModuleEnableMap;

/**
 * Enqueues the RankKernel panel inside the Elementor editor.
 *
 * Editor only, capability gated per post. Dark mode ships as a
 * prefers-color-scheme media query in the stylesheet, so no server-side
 * read of the Elementor editorPreferences ui_theme setting is needed.
 */
final class ElementorEditorAssets {
	/**
	 * Script handle.
	 */
	public const SCRIPT_HANDLE = 'rankkernel-elementor-editor';

	/**
	 * Style handle.
	 */
	public const STYLE_HANDLE = 'rankkernel-elementor-editor';

	/**
	 * Inline config object name.
	 */
	public const OBJECT_NAME = 'rankkernelElementor';

	/**
	 * Meta keys the panel reads and writes through the REST API.
	 *
	 * @var string[]
	 */
	public const META_KEYS = [ '_rankkernel_meta_data', '_rankkernel_primary_terms' ];

	/**
	 * Title and description budgets, shared with the classic metabox.
	 */
	public const TITLE_LIMIT       = 60;
	public const DESCRIPTION_LIMIT = 160;

	/**
	 * Pure analysis engine parts, registered in load order.
	 *
	 * Same files as the classic and block editors use, so the Elementor
	 * panel scores with the identical engine. Registered here rather
	 * than borrowed because no other editor screen runs inside the
	 * Elementor editor to register them first.
	 *
	 * @var array<string, array{0: string, 1: string[]}>
	 */
	private const ENGINE_SCRIPTS = [
		'rankkernel-analysis-text-stats'      => [ 'assets/js/analysis/text-stats.js', [] ],
		'rankkernel-analysis-accents'         => [ 'assets/js/analysis/accents.js', [] ],
		'rankkernel-analysis-format'          => [ 'assets/js/analysis/analysis-format.js', [] ],
		'rankkernel-analysis-keyword-matcher' => [ 'assets/js/analysis/keyword-matcher.js', [ 'rankkernel-analysis-text-stats', 'rankkernel-analysis-accents' ] ],
		'rankkernel-analysis-analyzer'        => [ 'assets/js/analysis/analyzer.js', [ 'rankkernel-analysis-keyword-matcher', 'rankkernel-analysis-format' ] ],
		'rankkernel-analysis-editor-bridge'   => [ 'assets/js/analysis/editor-bridge.js', [] ],
	];


	/**
	 * Shared enable map.
	 *
	 * @var ModuleEnableMap|null
	 */
	private ?ModuleEnableMap $enableMap;

	/**
	 * Constructor.
	 *
	 * @param ModuleEnableMap|null $enableMap Optional shared enable map.
	 */
	public function __construct( ?ModuleEnableMap $enableMap = null ) {
		$this->enableMap = $enableMap;
	}

	/**
	 * Register the editor enqueue hook.
	 */
	public function register(): void {
		if ( ! ElementorModule::isElementorActive() ) {
			return;
		}

		add_action( 'elementor/editor/after_enqueue_scripts', [ $this, 'enqueue' ] );
	}

	/**
	 * Enqueue the panel assets, editor only and capability gated.
	 */
	public function enqueue(): void {
		$postId = $this->currentPostId();

		if ( $postId <= 0 ) {
			return;
		}

		if ( function_exists( 'current_user_can' ) && ! current_user_can( 'edit_post', $postId ) ) {
			return;
		}

		if ( ! function_exists( 'wp_register_script' ) || ! function_exists( 'wp_register_style' ) ) {
			return;
		}

		wp_register_script(
			self::SCRIPT_HANDLE,
			self::assetUrl( 'assets/js/elementor-editor.js' ),
			$this->scriptDeps(),
			\RankKernel\Plugin::version(),
			true
		);

		wp_register_style(
			self::STYLE_HANDLE,
			self::assetUrl( 'assets/css/elementor-editor.css' ),
			[],
			\RankKernel\Plugin::version()
		);

		if ( function_exists( 'wp_enqueue_script' ) ) {
			wp_enqueue_script( self::SCRIPT_HANDLE );
		}

		if ( function_exists( 'wp_enqueue_style' ) ) {
			wp_enqueue_style( self::STYLE_HANDLE );
		}

		$this->localize( $postId );
	}

	/**
	 * Script dependencies, base editor globals plus the pure engine.
	 *
	 * The engine is registered here when the Analysis module is on,
	 * because no other editor screen runs inside the Elementor editor
	 * to register it first. When Analysis is off the panel still mounts
	 * and edits metadata; only live scoring stays unavailable.
	 *
	 * @return string[] The result.
	 */
	private function scriptDeps(): array {
		$deps = [ 'wp-element', 'wp-components', 'wp-data', 'wp-api-fetch', 'wp-i18n' ];

		if ( ! function_exists( 'wp_register_script' ) ) {
			return $deps;
		}

		if ( ! $this->analysisEnabled() ) {
			return $deps;
		}

		foreach ( $this->registerAnalysisEngine() as $handle ) {
			if ( ! in_array( $handle, $deps, true ) ) {
				$deps[] = $handle;
			}
		}

		return $deps;
	}

	/**
	 * Register the pure engine scripts, in load order.
	 *
	 * @return string[] The registered handles, in load order.
	 */
	private function registerAnalysisEngine(): array {
		$pluginFile = defined( 'RANKKERNEL_FILE' ) ? (string) RANKKERNEL_FILE : '';
		$version    = \RankKernel\Plugin::version();
		$handles    = [];

		foreach ( self::ENGINE_SCRIPTS as $handle => $parts ) {
			$source = function_exists( 'plugins_url' ) ? plugins_url( $parts[0], $pluginFile ) : '';

			wp_register_script( $handle, $source, $parts[1], $version, true );

			if ( 'rankkernel-analysis-format' === $handle && function_exists( 'wp_set_script_translations' ) ) {
				wp_set_script_translations( $handle, 'rankkernel' );
			}

			$handles[] = $handle;
		}

		return $handles;
	}

	/**
	 * Whether live analysis is available in this editor.
	 *
	 * @return bool The result.
	 */
	private function analysisEnabled(): bool {
		return null === $this->enableMap || $this->enableMap->isEnabled( 'analysis' );
	}

	/**
	 * Localize the panel config object.
	 *
	 * The field names match the store contract the panel script documents:
	 * document identity, REST transport, initial values, token and
	 * taxonomy metadata. Initial values are sanitized server side, so the
	 * panel never renders an untrusted payload.
	 *
	 * @param int $postId Current post id.
	 */
	private function localize( int $postId ): void {
		if ( ! function_exists( 'wp_add_inline_script' ) || ! function_exists( 'wp_json_encode' ) ) {
			return;
		}

		$config = [
			'postId'              => $postId,
			'documentId'          => $postId,
			'postTypeRestBase'    => $this->postTypeRestBase( $postId ),
			'restRoot'            => function_exists( 'rest_url' ) ? (string) rest_url( '/' ) : '/wp-json/',
			'saveUrl'             => '',
			'nonce'               => function_exists( 'wp_create_nonce' ) ? (string) wp_create_nonce( 'wp_rest' ) : '',
			'initialMeta'         => $this->initialMeta( $postId ),
			'initialPrimaryTerms' => $this->initialPrimaryTerms( $postId ),
			'initialSlug'         => $this->postSlug( $postId ),
			'slug'                => $this->postSlug( $postId ),
			'metaKeys'            => self::META_KEYS,
			'tokens'              => TagsReplacer::SUPPORTED_TOKENS,
			'limits'              => [
				'title'       => self::TITLE_LIMIT,
				'description' => self::DESCRIPTION_LIMIT,
			],
			'canEdit'             => [
				'metadata' => $this->canEdit( $postId, 'metadata' ),
				'analysis' => $this->canEdit( $postId, 'analysis' ),
			],
		];

		$shared = $this->sharedEditorState( $postId );

		foreach ( [ 'permalink', 'siteUrl', 'siteName', 'templates', 'tokenLabels', 'defaults', 'strings', 'primaryTerms', 'restPath' ] as $key ) {
			if ( isset( $shared[ $key ] ) ) {
				$config[ $key ] = $shared[ $key ];
			}
		}

		if ( isset( $shared['primaryTerms']['taxonomies'] ) ) {
			$config['taxonomies'] = $shared['primaryTerms']['taxonomies'];
		}

		if ( '' === $config['saveUrl'] && isset( $config['restPath'] ) && is_string( $config['restPath'] ) ) {
			$config['saveUrl'] = $config['restPath'];
		}

		$json = wp_json_encode( $config );

		if ( ! is_string( $json ) ) {
			return;
		}

		wp_add_inline_script(
			self::SCRIPT_HANDLE,
			'window.' . self::OBJECT_NAME . ' = ' . $json . ';',
			'before'
		);
	}

	/**
	 * Shared Gutenberg/classic editor state, reused verbatim.
	 *
	 * The token labels, templates, social defaults, strings and primary
	 * term taxonomy list are identical across editors by construction,
	 * so the Elementor panel can never drift from the sidebar.
	 *
	 * @param int $postId Current post id.
	 * @return array<string, mixed> Shared state, possibly empty.
	 */
	private function sharedEditorState( int $postId ): array {
		if ( ! class_exists( MetadataBox::class ) ) {
			return [];
		}

		try {
			return ( new MetadataBox() )->localizedState( $postId );
		} catch ( \Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- editor must never fatal on a state failure.
			return [];
		}
	}

	/**
	 * Sanitized stored metadata payload for the panel's initial values.
	 *
	 * @param int $postId Current post id.
	 * @return array<string, mixed> Sanitized payload.
	 */
	private function initialMeta( int $postId ): array {
		if ( $postId <= 0 || ! function_exists( 'get_post_meta' ) ) {
			return MetaPayload::defaults();
		}

		return MetaPayload::sanitize( MetaPayload::decodeMetaValue( get_post_meta( $postId, '_rankkernel_meta_data', true ) ) );
	}

	/**
	 * Sanitized stored primary term selection.
	 *
	 * @param int $postId Current post id.
	 * @return array<string, int> Taxonomy slug to term id.
	 */
	private function initialPrimaryTerms( int $postId ): array {
		if ( $postId <= 0 || ! function_exists( 'get_post_meta' ) ) {
			return [];
		}

		return PrimaryTerm::sanitize( get_post_meta( $postId, PrimaryTerm::META_KEY, true ) );
	}

	/**
	 * Current post slug.
	 *
	 * @param int $postId Current post id.
	 * @return string Slug or empty string.
	 */
	private function postSlug( int $postId ): string {
		if ( $postId <= 0 || ! function_exists( 'get_post_field' ) ) {
			return '';
		}

		$slug = get_post_field( 'post_name', $postId );

		return is_string( $slug ) ? $slug : '';
	}

	/**
	 * REST base for the post type, mirroring the classic editor path.
	 *
	 * @param int $postId Current post id.
	 * @return string REST base.
	 */
	private function postTypeRestBase( int $postId ): string {
		$restBase = 'posts';

		if ( $postId > 0 && function_exists( 'get_post_type' ) && function_exists( 'get_post_type_object' ) ) {
			$postType = get_post_type( $postId );

			if ( is_string( $postType ) && '' !== $postType ) {
				$object = get_post_type_object( $postType );

				if ( is_object( $object ) ) {
					if ( is_string( $object->rest_base ) && '' !== $object->rest_base ) {
						$restBase = $object->rest_base;
					} elseif ( is_string( $object->name ) && '' !== $object->name ) {
						$restBase = $object->name . 's';
					}
				}
			}
		}

		return $restBase;
	}

	/**
	 * Whether the panel may use a consumer module for this post.
	 *
	 * The capability matches the document edit check; the module flag
	 * comes from the shared enable map.
	 *
	 * @param int    $postId   Post id.
	 * @param string $moduleId Consumer module id.
	 * @return bool The result.
	 */
	private function canEdit( int $postId, string $moduleId ): bool {
		if ( function_exists( 'current_user_can' ) && ! current_user_can( 'edit_post', $postId ) ) {
			return false;
		}

		if ( null !== $this->enableMap ) {
			return $this->enableMap->isEnabled( $moduleId );
		}

		return true;
	}

	/**
	 * Current edited post id, zero when it cannot be resolved.
	 *
	 * @return int The result.
	 */
	private function currentPostId(): int {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only editor asset gating, no write follows.
		if ( isset( $_GET['post'] ) && is_numeric( $_GET['post'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- same read-only gating read as above.
			return (int) $_GET['post'];
		}

		if ( function_exists( 'get_the_ID' ) ) {
			return (int) get_the_ID();
		}

		return 0;
	}

	/**
	 * Plugin relative asset URL, empty when unavailable (tests, early boot).
	 *
	 * @param string $path Plugin relative path.
	 * @return string The result.
	 */
	private static function assetUrl( string $path ): string {
		if ( ! function_exists( 'plugins_url' ) ) {
			return '';
		}

		$main = dirname( __DIR__, 3 ) . '/rankkernel.php';

		return (string) plugins_url( $path, $main );
	}
}
