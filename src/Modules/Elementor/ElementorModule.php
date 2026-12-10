<?php
/**
 * Elementor SEO module, registration and boot.
 *
 * @package RankKernel
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace RankKernel\Modules\Elementor;

defined( 'ABSPATH' ) || exit;

use RankKernel\Modules\ModuleEnableMap;
use RankKernel\Modules\ModuleInterface;

/**
 * Elementor SEO module, default off.
 *
 * Register wires nothing with hooks. Boot early-returns unless the module
 * is enabled and Elementor is active, then boots one bridge per consumer
 * module, each additionally gated on its consumer (analysis, schema,
 * sitemaps, breadcrumbs). A disabled or Elementor-less install adds zero
 * hooks. Nothing here ever writes an _elementor_* key.
 *
 * Compatibility notes, verified against the RankKernel code paths:
 *
 * EL-009 library templates: elementor_library post types are skipped in
 * the save bridge, the sitemap image merge and the FAQ extraction, so
 * library templates never enter the sitemap, the panel or the graph.
 *
 * EL-010 maintenance and coming-soon mode: RankKernel ships no
 * maintenance product, so there is no mode to suppress here. No-op.
 *
 * EL-013 elementor preview: Context::queriedType() already maps a
 * preview request to the dedicated preview type, FaqPiece::isNeeded()
 * requires the post type, and every bridge below re-checks preview
 * state, so no redirect and no schema output can break the Elementor
 * preview iframe. No extra guard was missing.
 *
 * EL-025 video: RankKernel ships no video schema product, so there is
 * no video node to extract from Elementor widgets. No-op.
 *
 * EL-026 schema admin assets: the editor assets below enqueue only on
 * elementor/editor/after_enqueue_scripts, never on a RankKernel admin
 * screen, so they cannot collide with the schema settings assets.
 */
final class ElementorModule implements ModuleInterface {
	/**
	 * Cached enabled check.
	 *
	 * @var bool|null
	 */
	private ?bool $enabledCache = null;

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
	 * Whether Elementor is active.
	 *
	 * The version constant is preferred, the main plugin class is the
	 * fallback for installs that define no constant.
	 *
	 * @return bool The result.
	 */
	public static function isElementorActive(): bool {
		if ( defined( 'ELEMENTOR_VERSION' ) ) {
			return true;
		}

		return class_exists( '\Elementor\Plugin' );
	}

	/**
	 * Get module id.
	 *
	 * @return string The result.
	 */
	public function getId(): string {
		return 'elementor';
	}

	/**
	 * Get human readable name.
	 *
	 * @return string The result.
	 */
	public function getName(): string {
		return __( 'Elementor SEO', 'rankkernel' );
	}

	/**
	 * Boot priority, after the content modules it bridges into.
	 *
	 * @return int The result.
	 */
	public function getPriority(): int {
		return 65;
	}

	/**
	 * Dependencies, needs the metadata Context layer.
	 *
	 * @return string[] The result.
	 */
	public function dependsOn(): array {
		return [ 'metadata' ];
	}

	/**
	 * Whether the module is enabled (reads cached settings map).
	 *
	 * @return bool The result.
	 */
	public function isEnabled(): bool {
		if ( null !== $this->enabledCache ) {
			return $this->enabledCache;
		}

		if ( null !== $this->enableMap ) {
			$this->enabledCache = $this->enableMap->isEnabled( 'elementor' );

			return $this->enabledCache;
		}

		$map = function_exists( 'get_option' ) ? get_option( 'rankkernel_modules', [] ) : [];

		if ( ! is_array( $map ) ) {
			$map = [];
		}

		$this->enabledCache = in_array( 'elementor', $map, true );

		return $this->enabledCache;
	}

	/**
	 * Wire services with no hooks.
	 */
	public function register(): void {
		// Elementor integration registers nothing outside boot(): every
		// hook is gated on the module, Elementor presence and the
		// consumer module that owns it.
	}

	/**
	 * Register hooks, only when enabled and Elementor is active.
	 *
	 * Each bridge additionally gates on its consumer module, so enabling
	 * Elementor SEO without analysis still adds no analysis hooks.
	 */
	public function boot(): void {
		if ( ! $this->isEnabled() ) {
			return;
		}

		if ( ! self::isElementorActive() ) {
			return;
		}

		$map = $this->enableMap();

		if ( $map->isEnabled( 'analysis' ) ) {
			( new ElementorEditorAssets( $map ) )->register();
			( new ElementorSaveBridge() )->register();
		}

		if ( $map->isEnabled( 'sitemaps' ) ) {
			( new ElementorSitemapImages() )->register();
		}

		if ( $map->isEnabled( 'schema' ) ) {
			( new ElementorFaq() )->register();
		}

		if ( $map->isEnabled( 'breadcrumbs' ) ) {
			( new ElementorBreadcrumbsWidget() )->register();
		}
	}

	/**
	 * Shared enable map, building one from the option when none injected.
	 *
	 * @return ModuleEnableMap The result.
	 */
	private function enableMap(): ModuleEnableMap {
		if ( null !== $this->enableMap ) {
			return $this->enableMap;
		}

		$this->enableMap = new ModuleEnableMap();

		return $this->enableMap;
	}
}
