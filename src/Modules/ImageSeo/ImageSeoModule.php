<?php
/**
 * Image SEO module, registration and boot.
 *
 * @package RankKernel
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace RankKernel\Modules\ImageSeo;

defined( 'ABSPATH' ) || exit;

use RankKernel\Modules\ModuleEnableMap;
use RankKernel\Modules\ModuleInterface;

/**
 * Image SEO module, default off.
 *
 * Register wires the settings store with no hooks. Boot registers
 * frontend filters only when the module is enabled; the runtime
 * switches themselves gate whether any content filter is added, so
 * enabling the module alone never changes output.
 */
final class ImageSeoModule implements ModuleInterface {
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
	 * Settings store.
	 *
	 * @var ImageSeoSettings
	 */
	private ImageSeoSettings $settings;

	/**
	 * Runtime filter, built on boot when automation is on.
	 *
	 * @var ImageRuntime|null
	 */
	private ?ImageRuntime $runtime = null;

	/**
	 * Constructor.
	 *
	 * @param ImageSeoSettings|null $settings   Settings store.
	 * @param ModuleEnableMap|null  $enableMap  Optional shared enable map.
	 */
	public function __construct( ?ImageSeoSettings $settings = null, ?ModuleEnableMap $enableMap = null ) {
		$this->settings  = $settings ?? new ImageSeoSettings();
		$this->enableMap = $enableMap;
	}

	/**
	 * Get module id.
	 *
	 * @return string The result.
	 */
	public function getId(): string {
		return 'image-seo';
	}

	/**
	 * Get human readable name.
	 *
	 * @return string The result.
	 */
	public function getName(): string {
		return __( 'Image SEO', 'rankkernel' );
	}

	/**
	 * Boot priority, after content modules, before output filters.
	 *
	 * @return int The result.
	 */
	public function getPriority(): int {
		return 60;
	}

	/**
	 * Dependencies.
	 *
	 * @return string[] The result.
	 */
	public function dependsOn(): array {
		return [];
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
			$this->enabledCache = $this->enableMap->isEnabled( 'image-seo' );

			return $this->enabledCache;
		}

		$map = function_exists( 'get_option' ) ? get_option( 'rankkernel_modules', [] ) : [];

		if ( ! is_array( $map ) ) {
			$map = [];
		}

		$this->enabledCache = in_array( 'image-seo', $map, true );

		return $this->enabledCache;
	}

	/**
	 * Wire services with no hooks.
	 */
	public function register(): void {
		// Settings are read on demand with defaults merged in; nothing to
		// seed, migrate, or hook here. Disabled means zero work.
	}

	/**
	 * Register hooks, only when enabled.
	 *
	 * Frontend filters attach only when at least one automation switch is
	 * on with a non-empty template, so a merely enabled module with both
	 * switches off renders byte-identical output.
	 */
	public function boot(): void {
		if ( ! $this->isEnabled() ) {
			return;
		}

		$altOn   = $this->settings->isAltAutomationOn();
		$titleOn = $this->settings->isTitleAutomationOn();

		if ( ! $altOn && ! $titleOn ) {
			return;
		}

		$this->runtime = new ImageRuntime( $this->settings );
		$this->runtime->register();
	}
}
