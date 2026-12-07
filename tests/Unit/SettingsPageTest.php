<?php
/**
 * SettingsPage save-handler tests.
 *
 * @package RankKernel
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace RankKernel\Tests\Unit;

use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use RankKernel\Admin\SettingsPage;
use RankKernel\Admin\UserProfileField;
use RankKernel\Modules\Metadata\MetaPayload;
use RankKernel\Modules\ModuleEnableMap;
use RankKernel\Settings\SettingsStore;

/**
 * Settings Page Test.
 */
final class SettingsPageTest extends TestCase {
	use \Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;

	/**
	 * Set up the test fixture.
	 */
	protected function setUp(): void {
		parent::setUp();
		\Brain\Monkey\setUp();

		if ( ! defined( 'RANKKERNEL_FILE' ) ) {
			define( 'RANKKERNEL_FILE', '/tmp/rankkernel.php' );
		}

		if ( ! defined( 'RANKKERNEL_TESTING' ) ) {
			define( 'RANKKERNEL_TESTING', true );
		}

		Functions\when( 'esc_html' )->alias( static fn ( string $v ): string => htmlspecialchars( $v, ENT_QUOTES, 'UTF-8' ) );
		Functions\when( 'esc_html__' )->alias( static fn ( string $v, string $d = '' ): string => htmlspecialchars( $v, ENT_QUOTES, 'UTF-8' ) ); // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- stub mirrors the WordPress esc_html__ signature.
		Functions\when( 'esc_attr' )->alias( static fn ( string $v ): string => htmlspecialchars( $v, ENT_QUOTES, 'UTF-8' ) );
		Functions\when( 'esc_attr__' )->alias( static fn ( string $v, string $d = '' ): string => htmlspecialchars( $v, ENT_QUOTES, 'UTF-8' ) ); // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- stub mirrors the WordPress esc_attr__ signature.
		Functions\when( 'esc_url' )->alias( static fn ( string $v ): string => filter_var( $v, FILTER_SANITIZE_URL ) ? filter_var( $v, FILTER_SANITIZE_URL ) : $v );
		Functions\when( 'wp_kses_post' )->alias( static fn ( string $v ): string => $v );
		Functions\when( '__' )->alias( static fn ( string $v, string $d = '' ): string => $v ); // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- stub mirrors the WordPress __ signature.
		Functions\when( 'sanitize_text_field' )->alias( static fn ( string $v ): string => trim( strip_tags( $v ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- test asserts plain strip_tags behavior, WordPress is not loaded in unit tests.
		Functions\when( 'esc_url_raw' )->alias(
			static function ( string $url ): string {
				$url = trim( $url );

				return preg_match( '/^https?:\\/\\//i', $url ) ? $url : '';
			}
		);
		Functions\when( 'absint' )->alias( static fn ( mixed $value ): int => is_numeric( $value ) ? abs( (int) $value ) : 0 );
		Functions\when( 'wp_unslash' )->alias( static fn ( mixed $v ): mixed => is_string( $v ) ? stripslashes( $v ) : $v );
		Functions\when( 'admin_url' )->alias( static fn ( string $p = '' ): string => 'https://example.com/wp-admin/' . ltrim( $p, '/' ) );
		Functions\when( 'sanitize_key' )->alias(
			static function ( string $key ): string {
				return strtolower( (string) preg_replace( '/[^a-z0-9_\-]/i', '', $key ) );
			}
		);
		Functions\when( 'flush_rewrite_rules' )->justReturn( null );
		Functions\when( 'wp_nonce_field' )->justReturn( '' );
		Functions\when( 'wp_die' )->alias(
			static function (): void {
				throw new \RuntimeException( 'wp_die' );
			}
		);
		Functions\when( 'get_current_user_id' )->justReturn( 1 );
		Functions\when( 'get_transient' )->justReturn( false );
		Functions\when( 'wp_nonce_url' )->alias(
			static function ( string $url ): string {
				return $url . '&_wpnonce=valid';
			}
		);
		Functions\when( 'wp_create_nonce' )->alias( static fn ( string $action ): string => 'valid-nonce' ); // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- stub mirrors the WordPress wp_create_nonce signature.
		Functions\when( 'submit_button' )->justReturn( '' );
		Functions\when( 'checked' )->alias(
			static fn ( mixed $a, mixed $b, bool $display = true ): string => ( (string) $a === (string) $b && '' !== (string) $a ) || ( true === $a && true === $b ) ? 'checked="checked"' : '' // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- stub mirrors the WordPress checked signature.
		);
	}

	/**
	 * Tear down the test fixture.
	 */
	protected function tearDown(): void {
		\Brain\Monkey\tearDown();
		parent::tearDown();

		$_POST                     = [];
		$_GET                      = [];
		$_SERVER['REQUEST_METHOD'] = 'GET';
	}

	/**
	 * Make Page.
	 *
	 * @param array<string, mixed> $settings Stored settings values.
	 * @return SettingsPage The result.
	 */
	private function makePage( array $settings = [] ): SettingsPage {
		Functions\when( 'get_option' )->alias(
			static function ( string $key, mixed $fallback = false ) use ( $settings ) {
				if ( 'rankkernel_modules' === $key ) {
					return [];
				}
				if ( 'rankkernel_settings' === $key ) {
					return $settings;
				}
				return $fallback;
			}
		);

		$store = new SettingsStore();
		$map   = new ModuleEnableMap();

		return new SettingsPage( $store, $map );
	}

	/**
	 * Stub the WordPress lookups used while rendering a settings section.
	 */
	private function stubSettingsPageRender(): void {
		Functions\when( 'get_post_types' )->justReturn( [ 'post' => 'post' ] );
		Functions\when( 'get_taxonomies' )->justReturn( [] );
		Functions\when( 'get_object_taxonomies' )->justReturn( [] );
		Functions\when( 'get_taxonomy' )->justReturn( false );
	}

	/**
	 * Capture the profile hooks registered by the settings page.
	 *
	 * @param array<string, array<int, callable>> $hooks Hook callbacks by hook name.
	 */
	private function captureProfileHooks( array &$hooks ): void {
		Functions\when( 'add_action' )->alias(
			static function ( string $hook, mixed $callback ) use ( &$hooks ): void {
				$hooks[ $hook ][] = $callback;
			}
		);
	}

	/**
	 * Assert a profile hook was registered with a callable.
	 *
	 * @param array<string, array<int, callable>> $hooks Hook callbacks by hook name.
	 * @param string                              $hook  Hook name.
	 */
	private function assertProfileHook( array $hooks, string $hook ): void {
		$this->assertArrayHasKey( $hook, $hooks );
		$this->assertIsCallable( $hooks[ $hook ][0] );
	}

	/**
	 * Test save valid nonce and caps redirects and saves.
	 */
	public function test_save_valid_nonce_and_caps_redirects_and_saves(): void {
		$page = $this->makePage();

		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'check_admin_referer' )->justReturn( 1 );
		Functions\expect( 'update_option' )->atLeast()->once()->andReturn( true );
		Functions\expect( 'wp_safe_redirect' )
			->once()
			->with( 'https://example.com/wp-admin/admin.php?page=rankkernel-general&settings-updated=1' )
			->andReturn( true );

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST                     = [
			'rankkernel_save'    => '1',
			'_wpnonce'           => 'valid',
			'title_template'     => 'My Title %%title%%',
			'separator'          => '|',
			'webmaster_google'   => 'google123',
			'rankkernel_modules' => [ 'metadata', 'sitemaps' ],
			'purge_on_uninstall' => '1',
		];

		ob_start();
		$page->maybeHandleSave();
		ob_end_clean();

		// update_option called at least twice: settings + modules, already asserted via atLeast.
		$this->assertTrue( true );
	}

	/**
	 * Test malformed array settings are ignored without warnings.
	 */
	public function test_array_settings_input_is_ignored_without_warnings(): void {
		$page = $this->makePage(
			[
				'title_template' => 'Stored title',
				'twitter_site'   => '@stored',
			]
		);

		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'check_admin_referer' )->justReturn( 1 );
		Functions\when( 'wp_safe_redirect' )->justReturn( true );

		$captured = null;
		Functions\when( 'update_option' )->alias(
			static function ( string $key, mixed $value ) use ( &$captured ): bool {
				if ( 'rankkernel_settings' === $key ) {
					$captured = $value;
				}
				return true;
			}
		);

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST                     = [
			'rankkernel_save'             => '1',
			'_wpnonce'                    => 'valid',
			'title_template'              => [ 'bad' ],
			'description_template'        => 'New description',
			'rk_general_separator_choice' => [ 'custom' ],
			'twitter_site'                => [ 'bad' ],
		];

		ob_start();
		$page->maybeHandleSave();
		ob_end_clean();

		$this->assertIsArray( $captured );
		$this->assertSame( 'Stored title', $captured['title_template'] );
		$this->assertSame( 'New description', $captured['description_template'] );
		$this->assertSame( '@stored', $captured['twitter_site'] );
	}

	/**
	 * Test checkbox absent means false.
	 */
	public function test_checkbox_absent_means_false(): void {
		$page = $this->makePage();

		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'check_admin_referer' )->justReturn( 1 );

		$capturedSettings = null;
		Functions\when( 'update_option' )->alias(
			static function ( string $key, mixed $value ) use ( &$capturedSettings ): bool {
				if ( 'rankkernel_settings' === $key ) {
					$capturedSettings = $value;
				}
				return true;
			}
		);
		Functions\when( 'wp_safe_redirect' )->justReturn( true );

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_GET['section']           = 'advanced';
		$_POST                     = [
			'rankkernel_save' => '1',
			'_wpnonce'        => 'valid',
			'title_template'  => 't',
			// purge_on_uninstall NOT present → should be false.
		];

		ob_start();
		$page->maybeHandleSave();
		ob_end_clean();

		$this->assertIsArray( $capturedSettings );
		$this->assertArrayHasKey( 'purge_on_uninstall', $capturedSettings );
		$this->assertFalse( $capturedSettings['purge_on_uninstall'] );
	}

	/**
	 * Capture the settings partial written by a save request.
	 *
	 * @param array<string, mixed> $post Request fields.
	 * @return array<string, mixed>|null The captured settings, or null.
	 */
	private function captureSavedSettings( array $post ): ?array {
		$page = $this->makePage();

		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'check_admin_referer' )->justReturn( 1 );
		Functions\when( 'wp_safe_redirect' )->justReturn( true );

		$capturedSettings = null;
		Functions\when( 'update_option' )->alias(
			static function ( string $key, mixed $value ) use ( &$capturedSettings ): bool {
				if ( 'rankkernel_settings' === $key ) {
					$capturedSettings = $value;
				}
				return true;
			}
		);

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST                     = array_merge(
			[
				'rankkernel_save' => '1',
				'_wpnonce'        => 'valid',
			],
			$post
		);

		ob_start();
		$page->maybeHandleSave();
		ob_end_clean();

		return $capturedSettings;
	}

	/**
	 * Test the general separator picker saves a preset symbol.
	 */
	public function test_general_separator_preset_choice_saves_the_symbol(): void {
		$capturedSettings = $this->captureSavedSettings(
			[
				'rk_general_separator_choice' => '|',
			]
		);

		$this->assertIsArray( $capturedSettings );
		$this->assertArrayHasKey( 'separator', $capturedSettings );
		$this->assertSame( '|', $capturedSettings['separator'] );
	}

	/**
	 * Test the general separator picker saves a custom value.
	 */
	public function test_general_separator_custom_value_saves_through(): void {
		$capturedSettings = $this->captureSavedSettings(
			[
				'rk_general_separator_choice' => 'custom',
				'rk_general_separator_custom' => '→',
			]
		);

		$this->assertIsArray( $capturedSettings );
		$this->assertArrayHasKey( 'separator', $capturedSettings );
		$this->assertSame( '→', $capturedSettings['separator'] );
	}

	/**
	 * Test an untouched chooser leaves the separator alone, so the en dash
	 * default stays in place.
	 */
	public function test_general_separator_chooser_absent_keeps_the_default(): void {
		$capturedSettings = $this->captureSavedSettings(
			[
				'title_template' => 't',
			]
		);

		$this->assertIsArray( $capturedSettings );
		$this->assertSame( '–', $capturedSettings['separator'] );
	}

	/**
	 * Test a hostile custom separator value is sanitised on save.
	 */
	public function test_general_separator_custom_value_is_sanitised(): void {
		$capturedSettings = $this->captureSavedSettings(
			[
				'rk_general_separator_choice' => 'custom',
				'rk_general_separator_custom' => '<script>alert(1)</script>',
			]
		);

		$this->assertIsArray( $capturedSettings );
		$this->assertSame( 'alert(1)', $capturedSettings['separator'] );
	}

	/**
	 * Test the general separator picker preselects Custom for a stored value
	 * outside the preset list, which includes the en dash default.
	 */
	public function test_general_separator_default_renders_as_the_custom_choice(): void {
		$this->stubSettingsPageRender();
		$page = $this->makePage();

		$_GET['section'] = 'general';

		ob_start();
		$page->render();
		$output = (string) ob_get_clean();

		$this->assertStringContainsString( 'id="rk-separator-choice-custom"', $output );
		$this->assertStringContainsString( 'value="custom" checked="checked"', $output );
		$this->assertStringContainsString( 'name="rk_general_separator_custom"', $output );
		$this->assertStringContainsString( 'value="–"', $output );
	}

	/**
	 * Test invalid nonce no save wp die.
	 */
	public function test_invalid_nonce_no_save_wp_die(): void {
		$page = $this->makePage();

		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'check_admin_referer' )->alias(
			static function (): void {
				wp_die( 'Bad nonce' );
			}
		);
		Functions\expect( 'update_option' )->never();

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST                     = [
			'rankkernel_save' => '1',
			'_wpnonce'        => 'bad',
			'title_template'  => 'x',
		];

		$this->expectException( \RuntimeException::class );
		$this->expectExceptionMessage( 'wp_die' );

		ob_start();
		try {
			$page->maybeHandleSave();
		} finally {
			ob_end_clean();
		}
	}

	/**
	 * Test missing caps wp die.
	 */
	public function test_missing_caps_wp_die(): void {
		$page = $this->makePage();

		Functions\when( 'current_user_can' )->justReturn( false );
		Functions\expect( 'update_option' )->never();
		Functions\expect( 'check_admin_referer' )->never();

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST                     = [
			'rankkernel_save' => '1',
			'_wpnonce'        => 'valid',
		];

		$this->expectException( \RuntimeException::class );

		ob_start();
		try {
			$page->maybeHandleSave();
		} finally {
			ob_end_clean();
		}
	}

	/**
	 * Test redirect after save.
	 */
	public function test_redirect_after_save(): void {
		$page = $this->makePage();

		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'check_admin_referer' )->justReturn( 1 );
		Functions\when( 'update_option' )->justReturn( true );
		Functions\expect( 'wp_safe_redirect' )
			->once()
			->with(
				\Mockery::on(
					static function ( string $url ): bool {
						return str_contains( $url, 'page=rankkernel' ) && str_contains( $url, 'settings-updated=1' );
					}
				)
			)
			->andReturn( true );

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST                     = [
			'rankkernel_save' => '1',
			'_wpnonce'        => 'valid',
			'title_template'  => 'hello',
		];

		ob_start();
		$page->maybeHandleSave();
		ob_end_clean();

		$this->assertTrue( true );
	}

	/**
	 * Test the General Settings shell renders the persistent left nav and sections.
	 */
	public function test_general_settings_shell_renders_nav_and_sections(): void {
		Functions\when( 'get_post_types' )->justReturn( [ 'post' => 'post' ] );
		Functions\when( 'get_taxonomies' )->justReturn( [] );
		Functions\when( 'get_object_taxonomies' )->justReturn( [] );
		Functions\when( 'get_taxonomy' )->justReturn( false );
		Functions\when( 'is_wp_error' )->justReturn( false );

		$page = $this->makePage();

		ob_start();
		$page->render();
		$output = (string) ob_get_clean();

		$this->assertStringContainsString( 'class="rk-settings"', $output );
		$this->assertStringContainsString( 'class="rk-settings-nav"', $output );
		$this->assertStringContainsString( 'section=general', $output );
		$this->assertStringContainsString( 'section=breadcrumbs', $output );
		$this->assertStringContainsString( 'section=webmaster', $output );
		$this->assertStringContainsString( 'section=advanced', $output );
		$this->assertStringContainsString( 'id="rk-section-general"', $output );
		$this->assertStringContainsString( 'aria-describedby="rk-title-template-hint"', $output );
		$this->assertStringContainsString( 'id="rk-title-template-hint"', $output );
		$this->assertStringContainsString( 'aria-describedby="rk-desc-template-hint"', $output );
		$this->assertStringContainsString( 'id="rk-desc-template-hint"', $output );
		$this->assertStringContainsString( 'class="rk-token-chip"', $output );
		$this->assertStringContainsString( 'data-token="%%title%%"', $output );
		$this->assertStringContainsString( 'data-target="rk-title-template"', $output );
		$this->assertStringContainsString( 'data-target="rk-desc-template"', $output );
		$this->assertStringContainsString( 'aria-label="Insert %%title%% token into title template"', $output );
		$this->assertStringNotContainsString( 'id="rk-section-breadcrumbs"', $output );
	}

	/**
	 * Test the full page renders the save failed notice from the failure flag.
	 */
	public function test_full_page_render_shows_the_save_failed_notice(): void {
		$this->stubSettingsPageRender();

		$_GET['rk_notice'] = 'save_failed';

		ob_start();
		$this->makePage()->render();
		$output = (string) ob_get_clean();

		$this->assertStringContainsString( 'Settings could not be saved', $output );
	}

	/**
	 * Test the partial render also surfaces the save failed notice.
	 */
	public function test_partial_render_shows_the_save_failed_notice(): void {
		Functions\when( 'get_post_types' )->justReturn( [ 'post' => 'post' ] );
		Functions\when( 'get_taxonomies' )->justReturn( [] );
		Functions\when( 'get_object_taxonomies' )->justReturn( [] );
		Functions\when( 'get_taxonomy' )->justReturn( false );

		$this->stubCrawlPage( [] );

		$_GET['rk_partial'] = 'breadcrumbs';
		$_GET['section']    = 'breadcrumbs';
		$_GET['rk_notice']  = 'save_failed';

		$page = $this->makePage();

		ob_start();
		$page->maybeHandleSave();
		$output = (string) ob_get_clean();

		$this->assertStringContainsString( 'Settings could not be saved', $output );
		$this->assertStringContainsString( 'id="rk-section-breadcrumbs"', $output );
	}

	/**
	 * Test media assets load only on the settings screen with the picker dependency.
	 */
	public function test_enqueue_assets_loads_media_only_on_settings_screen(): void {
		$registered   = [];
		$mediaCalls   = 0;
		$translations = [];

		Functions\when( 'wp_enqueue_media' )->alias(
			static function () use ( &$mediaCalls ): void {
				++$mediaCalls;
			}
		);
		Functions\when( 'wp_register_script' )->alias(
			static function ( string $handle, string $src, array $deps, mixed $ver, bool $inFooter ) use ( &$registered ): bool { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
				$registered[ $handle ] = $deps;

				return true;
			}
		);
		Functions\when( 'wp_set_script_translations' )->alias(
			static function ( string $handle, string $domain = 'default', string $path = '' ) use ( &$translations ): bool { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
				$translations[ $handle ] = $domain;

				return true;
			}
		);
		Functions\when( 'wp_enqueue_script' )->justReturn( true );
		Functions\when( 'wp_register_style' )->justReturn( true );
		Functions\when( 'wp_enqueue_style' )->justReturn( true );
		Functions\when( 'plugins_url' )->alias( static fn ( string $path = '', string $file = '' ): string => 'https://example.com/' . $path ); // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed

		$page = $this->makePage();

		$page->enqueueAssets( 'some_other_page' );
		$this->assertSame( 0, $mediaCalls );

		$page->enqueueAssets( 'rankkernel_page_rankkernel-general' );
		$this->assertSame( 1, $mediaCalls );
		$this->assertContains( 'media-editor', $registered['rankkernel-settings-admin'] );
		$this->assertContains( 'wp-a11y', $registered['rankkernel-settings-admin'] );
		$this->assertContains( 'wp-i18n', $registered['rankkernel-settings-admin'] );
		$this->assertSame( 'rankkernel', $translations['rankkernel-settings-admin'] ?? null );
	}

	/**
	 * Test the settings stylesheet is enqueued only on the settings screen.
	 */
	public function test_enqueue_assets_adds_settings_stylesheet(): void {
		if ( ! defined( 'RANKKERNEL_FILE' ) ) {
			define( 'RANKKERNEL_FILE', __FILE__ );
		}

		$registered = [];
		$styleDeps  = [];

		Functions\when( 'wp_enqueue_media' )->justReturn( true );
		Functions\when( 'wp_register_script' )->justReturn( true );
		Functions\when( 'wp_set_script_translations' )->justReturn( true );
		Functions\when( 'wp_enqueue_script' )->justReturn( true );
		Functions\when( 'wp_register_style' )->alias(
			static function ( string $handle, string $src = '', array $deps = [], mixed $ver = false ) use ( &$registered, &$styleDeps ): bool { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- stub mirrors the WordPress wp_register_style signature.
				$registered[]         = $handle;
				$styleDeps[ $handle ] = $deps;

				return true;
			}
		);
		Functions\when( 'wp_enqueue_style' )->alias(
			static function ( string $handle ) use ( &$registered ): void {
				$registered[] = $handle;
			}
		);
		Functions\when( 'plugins_url' )->alias( static fn ( string $path = '', string $file = '' ): string => 'https://example.com/' . $path ); // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- stub mirrors the WordPress plugins_url signature.

		$page = $this->makePage();

		$page->enqueueAssets( 'some_other_page' );
		$this->assertNotContains( 'rankkernel-settings-admin', $registered );

		$page->enqueueAssets( 'rankkernel_page_rankkernel-general' );
		$this->assertContains( 'rankkernel-settings-admin', $registered );
		$this->assertContains( 'rankkernel-admin', $registered );
		// The sheet styles rk-ui components and its notice margin rule competes with the
		// shared one at equal specificity, so the UI layer must print first.
		$this->assertSame( [ 'rankkernel-admin', 'rankkernel-ui' ], $styleDeps['rankkernel-settings-admin'] );
	}

	/**
	 * Test the robots section renders when the module is enabled.
	 */
	public function test_robots_section_renders_when_enabled(): void {
		Functions\when( 'get_post_types' )->justReturn( [ 'post' => 'post' ] );
		Functions\when( 'get_taxonomies' )->justReturn( [] );
		Functions\when( 'get_object_taxonomies' )->justReturn( [] );
		Functions\when( 'get_taxonomy' )->justReturn( false );

		$this->stubCrawlPage( [ 'robots' ] );

		$_GET['section'] = 'robots';

		$page = new SettingsPage( new SettingsStore(), new ModuleEnableMap() );

		ob_start();
		$page->render();
		$output = (string) ob_get_clean();

		$this->assertStringContainsString( 'section=robots', $output );
		$this->assertStringContainsString( 'id="rk-section-robots"', $output );
		$this->assertStringContainsString( 'rk_robots_policy[gptbot]', $output );
		$this->assertStringContainsString( '<nav class="rk-robots-tabs"', $output );

		$robotsTabNav = [];
		preg_match( '/<nav class="rk-robots-tabs".*?<\/nav>/s', $output, $robotsTabNav );
		$this->assertNotEmpty( $robotsTabNav, 'The robots tab landmark should render.' );
		$this->assertStringContainsString( 'aria-label="Robots.txt tabs"', $robotsTabNav[0] );
		$this->assertStringContainsString( 'aria-current="page"', $robotsTabNav[0] );
		$this->assertSame( 1, substr_count( $robotsTabNav[0], 'aria-current="page"' ), 'Exactly one robots tab may be marked as current' );
	}

	/**
	 * Test the robots section edit tab renders override textarea with aria-describedby.
	 */
	public function test_robots_section_edit_tab_renders_override_with_aria_describedby(): void {
		Functions\when( 'get_post_types' )->justReturn( [ 'post' => 'post' ] );
		Functions\when( 'get_taxonomies' )->justReturn( [] );
		Functions\when( 'get_object_taxonomies' )->justReturn( [] );
		Functions\when( 'get_taxonomy' )->justReturn( false );

		$this->stubCrawlPage( [ 'robots' ] );

		$_GET['section']    = 'robots';
		$_GET['robots_tab'] = 'edit';

		$page = new SettingsPage( new SettingsStore(), new ModuleEnableMap() );

		ob_start();
		$page->render();
		$output = (string) ob_get_clean();

		$this->assertStringContainsString( 'id="rk-robots-override"', $output );
		$this->assertStringContainsString( 'aria-describedby="rk-robots-override-hint"', $output );
		$this->assertStringContainsString( 'id="rk-robots-override-hint"', $output );
	}

	/**
	 * Test the robots preview Sitemap line uses the router URL, never a
	 * hardcoded example.com placeholder that could leak into saved rows.
	 */
	public function test_robots_preview_sitemap_line_uses_router_url(): void {
		Functions\when( 'get_post_types' )->justReturn( [ 'post' => 'post' ] );
		Functions\when( 'get_taxonomies' )->justReturn( [] );
		Functions\when( 'get_object_taxonomies' )->justReturn( [] );
		Functions\when( 'get_taxonomy' )->justReturn( false );

		$this->stubCrawlPage( [ 'robots' ] );

		$_GET['section'] = 'robots';

		$page = new SettingsPage( new SettingsStore(), new ModuleEnableMap() );

		ob_start();
		$page->render();
		$output = (string) ob_get_clean();

		$this->assertStringContainsString( 'rankkernel_sitemap=index', $output );
		$this->assertStringNotContainsString( 'example.com/sitemap_index.xml', $output );
	}

	/**
	 * Test the robots settings save with the settings form.
	 */
	public function test_robots_settings_saved(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'check_admin_referer' )->justReturn( 1 );
		$redirect = null;
		Functions\when( 'wp_safe_redirect' )->alias(
			static function ( string $url ) use ( &$redirect ): void {
				$redirect = $url;
			}
		);
		Functions\when( 'wp_rand' )->justReturn( 12345 );
		Functions\when( 'wp_check_invalid_utf8' )->alias( static fn ( string $text, bool $strip = false ): string => $text ); // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- stub mirrors the WordPress wp_check_invalid_utf8 signature.
		Functions\when( 'apply_filters' )->alias( static fn ( string $hook, mixed $value ): mixed => $value );

		$captured = null;

		Functions\when( 'update_option' )->alias(
			static function ( string $key, mixed $value, mixed $autoload = null ) use ( &$captured ): bool { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- stub mirrors the WordPress update_option signature.
				if ( 'rankkernel_robots_settings' === $key ) {
					$captured = $value;
				}

				return true;
			}
		);

		Functions\when( 'get_option' )->alias(
			static function ( string $key, mixed $fallback = false ): mixed {
				if ( 'rankkernel_modules' === $key ) {
					return [ 'robots' ];
				}

				return $fallback;
			}
		);

		$page = new SettingsPage( new SettingsStore(), new ModuleEnableMap() );

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_GET['section']           = 'robots';
		$_POST                     = [
			'rankkernel_save'    => '1',
			'_wpnonce'           => 'valid',
			'rk_robots_override' => "User-agent: *\nDisallow: /tmp/\n",
			'rk_robots_policy'   => [ 'gptbot' => 'allow' ],
		];

		ob_start();
		$page->maybeHandleSave();
		ob_end_clean();

		$this->assertIsArray( $captured );
		$this->assertStringContainsString( 'Disallow: /tmp/', $captured['override'] );
		$this->assertSame( 'allow', $captured['crawlers']['gptbot'] );
		$this->assertIsString( $redirect );
		$this->assertStringContainsString( 'settings-updated=1', (string) $redirect );
		$this->assertStringNotContainsString( 'save_failed', (string) $redirect );
	}

	/**
	 * Test robots edit inner save reports success without general fields.
	 */
	public function test_robots_edit_inner_save_reports_success(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'check_admin_referer' )->justReturn( 1 );
		$redirect = null;
		Functions\when( 'wp_safe_redirect' )->alias(
			static function ( string $url ) use ( &$redirect ): void {
				$redirect = $url;
			}
		);
		Functions\when( 'wp_check_invalid_utf8' )->alias( static fn ( string $text, bool $strip = false ): string => $text ); // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- stub mirrors the WordPress wp_check_invalid_utf8 signature.
		Functions\when( 'apply_filters' )->alias( static fn ( string $hook, mixed $value ): mixed => $value );

		Functions\when( 'update_option' )->justReturn( true );
		Functions\when( 'get_option' )->alias(
			static function ( string $key, mixed $fallback = false ): mixed {
				if ( 'rankkernel_modules' === $key ) {
					return [ 'robots' ];
				}

				return $fallback;
			}
		);

		$page = new SettingsPage( new SettingsStore(), new ModuleEnableMap() );

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_GET['section']           = 'robots';
		$_POST                     = [
			'rk_robots_save'     => '1',
			'_wpnonce'           => 'valid',
			'rk_robots_override' => "User-agent: *\nDisallow: /tmp/\n",
		];

		ob_start();
		$page->maybeHandleSave();
		ob_end_clean();

		$this->assertIsString( $redirect );
		$this->assertStringContainsString( 'settings-updated=1', (string) $redirect );
		$this->assertStringNotContainsString( 'save_failed', (string) $redirect );
	}

	/**
	 * Test the robots reset clears the override.
	 */
	public function test_robots_reset_clears_override(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'check_admin_referer' )->justReturn( 1 );
		Functions\when( 'wp_safe_redirect' )->justReturn( true );
		Functions\when( 'apply_filters' )->alias( static fn ( string $hook, mixed $value ): mixed => $value );
		Functions\when( 'wp_check_invalid_utf8' )->alias( static fn ( string $text, bool $strip = false ): string => $text ); // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- stub mirrors the WordPress wp_check_invalid_utf8 signature.

		$captured = null;

		Functions\when( 'update_option' )->alias(
			static function ( string $key, mixed $value, mixed $autoload = null ) use ( &$captured ): bool { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- stub mirrors the WordPress update_option signature.
				if ( 'rankkernel_robots_settings' === $key ) {
					$captured = $value;
				}

				return true;
			}
		);
		Functions\when( 'get_option' )->alias(
			static function ( string $key, mixed $fallback = false ): mixed {
				if ( 'rankkernel_modules' === $key ) {
					return [ 'robots' ];
				}
				if ( 'rankkernel_robots_settings' === $key ) {
					return [ 'override' => "User-agent: *\nDisallow: /x/\n" ];
				}

				return $fallback;
			}
		);

		$page = new SettingsPage( new SettingsStore(), new ModuleEnableMap() );

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST                     = [
			'rk_robots_reset' => '1',
			'_wpnonce'        => 'valid',
		];

		ob_start();
		$page->maybeHandleSave();
		ob_end_clean();

		$this->assertIsArray( $captured );
		$this->assertSame( '', $captured['override'] );
	}

	/**
	 * Stub the WordPress functions the robots and llms sections need.
	 *
	 * @param array<string, mixed> $modules Module enable map value.
	 */
	private function stubCrawlPage( array $modules ): void {
		Functions\when( 'esc_textarea' )->alias( static fn ( string $value ): string => htmlspecialchars( $value, ENT_QUOTES, 'UTF-8' ) );
		Functions\when( 'get_bloginfo' )->justReturn( 'Example Site' );
		Functions\when( 'wp_rand' )->justReturn( 12345 );
		Functions\when( 'home_url' )->alias( static fn ( string $path = '' ): string => 'https://example.com' . $path );
		Functions\when( 'add_query_arg' )->alias(
			static function ( mixed $key = '', mixed $value = '', string $url = '' ): string {
				$pairs = is_array( $key ) ? $key : [ (string) $key => $value ];
				$base  = is_array( $key ) && is_string( $value ) ? $value : $url;
				$sep   = str_contains( $base, '?' ) ? '&' : '?';

				return $base . $sep . http_build_query( $pairs );
			}
		);
		Functions\when( 'sanitize_key' )->alias(
			static function ( string $key ): string {
				return strtolower( (string) preg_replace( '/[^a-z0-9_\-]/i', '', $key ) );
			}
		);
		Functions\when( 'wp_parse_url' )->alias(
			static function ( string $url, int $component = -1 ): mixed {
				return parse_url( $url, $component ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- test double backing the stubbed wp_parse_url with the native parser.
			}
		);
		Functions\when( 'wp_check_invalid_utf8' )->alias( static fn ( string $text, bool $strip = false ): string => $text ); // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- stub mirrors the WordPress wp_check_invalid_utf8 signature.
		Functions\when( 'apply_filters' )->alias( static fn ( string $hook, mixed $value ): mixed => $value );
		Functions\when( 'get_option' )->alias(
			static function ( string $key, mixed $fallback = false ) use ( $modules ): mixed {
				if ( 'rankkernel_modules' === $key ) {
					return $modules;
				}

				return $fallback;
			}
		);
	}

	/**
	 * Test the llms section renders when the module is enabled.
	 */
	public function test_llms_section_renders_when_enabled(): void {
		Functions\when( 'get_post_types' )->justReturn( [ 'post' => 'post' ] );
		Functions\when( 'get_taxonomies' )->justReturn( [] );
		Functions\when( 'get_object_taxonomies' )->justReturn( [] );
		Functions\when( 'get_taxonomy' )->justReturn( false );

		$this->stubCrawlPage( [ 'robots' ] );

		$_GET['section'] = 'llms';

		$page = new SettingsPage( new SettingsStore(), new ModuleEnableMap() );

		ob_start();
		$page->render();
		$output = (string) ob_get_clean();

		$this->assertStringContainsString( 'section=llms', $output );
		$this->assertStringContainsString( 'id="rk-section-llms"', $output );
		$this->assertStringContainsString( 'rk_llms_content', $output );
		$this->assertStringContainsString( 'name="rk_llms_write"', $output );
		$this->assertStringContainsString( 'aria-describedby="rk-llms-summary-hint"', $output );
		$this->assertStringContainsString( 'id="rk-llms-summary-hint"', $output );
		$this->assertStringContainsString( 'aria-describedby="rk-llms-content-hint"', $output );
		$this->assertStringContainsString( 'id="rk-llms-content-hint"', $output );
	}

	/**
	 * Test the llms section renders the consistency warning when llms.txt is
	 * on while an AI search crawler is blocked in robots.txt.
	 */
	public function test_llms_section_shows_consistency_warning_for_blocked_consumer(): void {
		Functions\when( 'get_post_types' )->justReturn( [ 'post' => 'post' ] );
		Functions\when( 'get_taxonomies' )->justReturn( [] );
		Functions\when( 'get_object_taxonomies' )->justReturn( [] );
		Functions\when( 'get_taxonomy' )->justReturn( false );

		$this->stubCrawlPage( [ 'robots' ] );

		Functions\when( 'get_option' )->alias(
			static function ( string $key, mixed $fallback = false ): mixed {
				if ( 'rankkernel_modules' === $key ) {
					return [ 'robots' ];
				}

				if ( 'rankkernel_llms_settings' === $key ) {
					return [ 'enabled' => true ];
				}

				if ( 'rankkernel_robots_settings' === $key ) {
					return [ 'crawlers' => [ 'perplexitybot' => 'block' ] ];
				}

				return $fallback;
			}
		);

		$_GET['section'] = 'llms';

		$page = new SettingsPage( new SettingsStore(), new ModuleEnableMap() );

		ob_start();
		$page->render();
		$output = (string) ob_get_clean();

		$this->assertStringContainsString( 'Consistency check', $output );
		$this->assertStringContainsString( 'PerplexityBot', $output );
	}

	/**
	 * Test a consistent setup renders no consistency warning at all.
	 */
	public function test_llms_section_shows_no_warning_for_a_consistent_setup(): void {
		Functions\when( 'get_post_types' )->justReturn( [ 'post' => 'post' ] );
		Functions\when( 'get_taxonomies' )->justReturn( [] );
		Functions\when( 'get_object_taxonomies' )->justReturn( [] );
		Functions\when( 'get_taxonomy' )->justReturn( false );

		$this->stubCrawlPage( [ 'robots' ] );

		Functions\when( 'get_option' )->alias(
			static function ( string $key, mixed $fallback = false ): mixed {
				if ( 'rankkernel_modules' === $key ) {
					return [ 'robots' ];
				}

				if ( 'rankkernel_llms_settings' === $key ) {
					return [ 'enabled' => true ];
				}

				return $fallback;
			}
		);

		$_GET['section'] = 'llms';

		$page = new SettingsPage( new SettingsStore(), new ModuleEnableMap() );

		ob_start();
		$page->render();
		$output = (string) ob_get_clean();

		$this->assertStringContainsString( 'id="rk-section-llms"', $output );
		$this->assertStringNotContainsString( 'Consistency check', $output );
	}

	/**
	 * Test the llms settings save with the settings form.
	 */
	public function test_llms_settings_saved(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'check_admin_referer' )->justReturn( 1 );
		Functions\when( 'wp_safe_redirect' )->justReturn( true );

		$this->stubCrawlPage( [ 'robots' ] );

		$captured  = null;
		$validator = false;

		Functions\when( 'update_option' )->alias(
			static function ( string $key, mixed $value, mixed $autoload = null ) use ( &$captured, &$validator ): bool { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- stub mirrors the WordPress update_option signature.
				if ( 'rankkernel_llms_settings' === $key ) {
					$captured = $value;
				}
				if ( 'rankkernel_llms_validator' === $key ) {
					$validator = true;
				}

				return true;
			}
		);

		$page = new SettingsPage( new SettingsStore(), new ModuleEnableMap() );

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_GET['section']           = 'llms';
		$_POST                     = [
			'rankkernel_save' => '1',
			'_wpnonce'        => 'valid',
			'rk_llms_enabled' => '1',
			'rk_llms_summary' => 'A summary.',
			'rk_llms_content' => "## Company\n\n- [About](https://example.com/about)\n",
		];

		ob_start();
		$page->maybeHandleSave();
		ob_end_clean();

		$this->assertIsArray( $captured );
		$this->assertTrue( $captured['enabled'] );
		$this->assertStringContainsString( '## Company', $captured['content'] );
		$this->assertTrue( $validator );
	}

	/**
	 * Test disabling llms.txt removes the managed physical file.
	 */
	public function test_llms_disable_removes_managed_file(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'check_admin_referer' )->justReturn( 1 );
		Functions\when( 'wp_safe_redirect' )->justReturn( true );

		$this->stubCrawlPage( [ 'robots' ] );

		$temp = tempnam( sys_get_temp_dir(), 'rkllms' );

		$this->assertIsString( $temp );

		unlink( $temp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- test fixture removes its own temp file.

		Functions\when( 'apply_filters' )->alias(
			static function ( string $hook, mixed $value ) use ( $temp ): mixed {
				if ( 'rankkernel/llms/physical_file' === $hook ) {
					return $temp;
				}

				return $value;
			}
		);

		$store = [];
		Functions\when( 'update_option' )->alias(
			static function ( string $key, mixed $value ) use ( &$store ): bool {
				$store[ $key ] = $value;

				return true;
			}
		);
		Functions\when( 'get_option' )->alias(
			static function ( string $key, mixed $fallback = false ) use ( &$store ): mixed {
				if ( 'rankkernel_modules' === $key ) {
					return [ 'robots' ];
				}

				return array_key_exists( $key, $store ) ? $store[ $key ] : $fallback;
			}
		);
		Functions\when( 'delete_option' )->alias(
			static function ( string $key ) use ( &$store ): bool {
				unset( $store[ $key ] );

				return true;
			}
		);

		// Seed a plugin-managed file the way write() records it.
		file_put_contents( $temp, "# Site\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- test fixture writes a temp file outside the plugin.
		$store['rankkernel_llms_physical_path'] = $temp;

		$this->assertFileExists( $temp );

		$page = new SettingsPage( new SettingsStore(), new ModuleEnableMap() );

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_GET['section']           = 'llms';
		$_POST                     = [
			'rankkernel_save' => '1',
			'_wpnonce'        => 'valid',
		];

		ob_start();
		$page->maybeHandleSave();
		ob_end_clean();

		$this->assertFileDoesNotExist( $temp, 'Disabling llms.txt must remove the managed physical file.' );
	}

	/**
	 * Test the six social profile URLs round-trip through the settings form.
	 */
	public function test_social_profile_urls_round_trip(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'check_admin_referer' )->justReturn( 1 );
		Functions\when( 'wp_safe_redirect' )->justReturn( true );

		$this->stubCrawlPage( [ 'robots' ] );

		$captured = null;

		Functions\when( 'update_option' )->alias(
			static function ( string $key, mixed $value, mixed $autoload = null ) use ( &$captured ): bool { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- stub mirrors the WordPress update_option signature.
				if ( 'rankkernel_settings' === $key ) {
					$captured = $value;
				}

				return true;
			}
		);

		$page = new SettingsPage( new SettingsStore(), new ModuleEnableMap() );

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_GET['section']           = 'social';
		$_POST                     = [
			'rankkernel_save'  => '1',
			'_wpnonce'         => 'valid',
			'social_facebook'  => 'https://facebook.com/example',
			'social_twitter'   => 'https://twitter.com/example',
			'social_instagram' => 'https://instagram.com/example',
			'social_linkedin'  => 'https://linkedin.com/company/example',
			'social_youtube'   => 'https://youtube.com/@example',
			'social_pinterest' => 'https://pinterest.com/example',
		];

		ob_start();
		$page->maybeHandleSave();
		ob_end_clean();

		$this->assertIsArray( $captured );

		foreach ( array( 'facebook', 'twitter', 'instagram', 'linkedin', 'youtube', 'pinterest' ) as $network ) {
			$this->assertArrayHasKey( 'social_' . $network, $captured, 'every profile URL must persist' );
			$this->assertStringContainsString( 'example', (string) $captured[ 'social_' . $network ] );
		}
	}


	/**
	 * Test the physical llms.txt write action.
	 */
	public function test_llms_write_action_writes_file(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'check_admin_referer' )->justReturn( 1 );
		Functions\when( 'update_option' )->justReturn( true );

		$temp = tempnam( sys_get_temp_dir(), 'rkllmswrite' );

		$this->assertIsString( $temp );

		unlink( $temp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- test fixture removes its own temp file.

		$redirect = '';
		Functions\when( 'wp_safe_redirect' )->alias(
			static function ( string $url ) use ( &$redirect ): void {
				$redirect = $url;
			}
		);
		Functions\when( 'get_option' )->alias(
			static function ( string $key, mixed $fallback = false ): mixed {
				if ( 'rankkernel_modules' === $key ) {
					return [ 'robots' ];
				}

				return $fallback;
			}
		);
		Functions\when( 'get_bloginfo' )->justReturn( 'Example Site' );
		Functions\when( 'wp_rand' )->justReturn( 12345 );
		Functions\when( 'wp_check_invalid_utf8' )->alias( static fn ( string $text, bool $strip = false ): string => $text ); // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- stub mirrors the WordPress wp_check_invalid_utf8 signature.
		Functions\when( 'apply_filters' )->alias(
			static function ( string $hook, mixed $value ) use ( $temp ): mixed {
				if ( 'rankkernel/llms/physical_file' === $hook ) {
					return $temp;
				}

				return $value;
			}
		);

		$page = new SettingsPage( new SettingsStore(), new ModuleEnableMap() );

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST                     = [
			'rk_llms_write'   => '1',
			'_wpnonce'        => 'valid',
			'rk_llms_summary' => 'A summary.',
			'rk_llms_content' => "## Company\n\n- [About](https://example.com/about)\n",
		];

		ob_start();
		$page->maybeHandleSave();
		ob_end_clean();

		$this->assertFileExists( $temp );
		$this->assertStringContainsString( 'rk_notice=written', $redirect );

		unlink( $temp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- test fixture removes its own temp file.
	}

	/**
	 * Test only the active settings section renders.
	 */
	public function test_only_active_section_renders(): void {
		Functions\when( 'get_post_types' )->justReturn( [ 'post' => 'post' ] );
		Functions\when( 'get_taxonomies' )->justReturn( [] );
		Functions\when( 'get_object_taxonomies' )->justReturn( [] );
		Functions\when( 'get_taxonomy' )->justReturn( false );

		$this->stubCrawlPage( [] );

		$_GET['section'] = 'webmaster';

		$page = new SettingsPage( new SettingsStore(), new ModuleEnableMap() );

		ob_start();
		$page->render();
		$output = (string) ob_get_clean();

		$this->assertStringContainsString( 'id="rk-section-webmaster"', $output );
		$this->assertStringNotContainsString( 'id="rk-section-general"', $output );
		$this->assertStringNotContainsString( 'section=htaccess', $output );
	}

	/**
	 * Test the htaccess section renders its warnings.
	 */
	public function test_htaccess_section_renders_with_warnings(): void {
		Functions\when( 'get_post_types' )->justReturn( [ 'post' => 'post' ] );
		Functions\when( 'get_taxonomies' )->justReturn( [] );
		Functions\when( 'get_object_taxonomies' )->justReturn( [] );
		Functions\when( 'get_taxonomy' )->justReturn( false );
		Functions\when( 'sanitize_text_field' )->alias( static fn ( string $value ): string => trim( $value ) );
		Functions\when( 'wp_unslash' )->alias( static fn ( mixed $value ): mixed => $value );

		$this->stubCrawlPage( [ 'robots' ] );

		$_GET['section'] = 'htaccess';

		$page = new SettingsPage( new SettingsStore(), new ModuleEnableMap() );

		ob_start();
		$page->render();
		$output = (string) ob_get_clean();

		$this->assertStringContainsString( 'id="rk-section-htaccess"', $output );
		$this->assertStringContainsString( 'Managed directives only', $output );
		$this->assertStringContainsString( 'rk-banner-warning', $output );
		$this->assertStringNotContainsString( 'rk_htaccess_content', $output );
		$this->assertStringNotContainsString( 'notice notice-warning', $output );
	}

	/**
	 * Test robots, llms and htaccess sections hide when the module is off.
	 */
	public function test_robots_llms_htaccess_sections_hidden_when_robots_off(): void {
		Functions\when( 'get_post_types' )->justReturn( [ 'post' => 'post' ] );
		Functions\when( 'get_taxonomies' )->justReturn( [] );
		Functions\when( 'get_object_taxonomies' )->justReturn( [] );
		Functions\when( 'get_taxonomy' )->justReturn( false );

		$this->stubCrawlPage( [] );

		$_GET['section'] = 'htaccess';

		$page = new SettingsPage( new SettingsStore(), new ModuleEnableMap() );

		ob_start();
		$page->render();
		$output = (string) ob_get_clean();

		$this->assertStringNotContainsString( 'section=robots', $output );
		$this->assertStringNotContainsString( 'section=llms', $output );
		$this->assertStringNotContainsString( 'section=htaccess', $output );
		$this->assertStringNotContainsString( 'id="rk-section-htaccess"', $output );
	}

	/**
	 * Test the htaccess section renders when the module is enabled.
	 */
	public function test_htaccess_section_renders_when_enabled(): void {
		Functions\when( 'get_post_types' )->justReturn( [ 'post' => 'post' ] );
		Functions\when( 'get_taxonomies' )->justReturn( [] );
		Functions\when( 'get_object_taxonomies' )->justReturn( [] );
		Functions\when( 'get_taxonomy' )->justReturn( false );

		$this->stubCrawlPage( [ 'robots' ] );

		$_GET['section'] = 'htaccess';

		$page = new SettingsPage( new SettingsStore(), new ModuleEnableMap() );

		ob_start();
		$page->render();
		$output = (string) ob_get_clean();

		$this->assertStringContainsString( 'section=htaccess', $output );
		$this->assertStringContainsString( 'id="rk-section-htaccess"', $output );
	}

	/**
	 * Test the htaccess save writes the file when the module is enabled.
	 */
	public function test_htaccess_save_writes_when_enabled(): void {
		$path = sys_get_temp_dir() . '/rkht_' . uniqid() . '.htaccess';

		if ( ! defined( 'ABSPATH' ) ) {
			define( 'ABSPATH', '/tmp/' );
		}

		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'check_admin_referer' )->justReturn( 1 );
		Functions\when( 'wp_safe_redirect' )->justReturn( true );
		Functions\when( 'apply_filters' )->alias(
			static function ( string $hook, mixed $value ) use ( $path ): mixed {
				if ( 'rankkernel/htaccess/path' === $hook ) {
					return $path;
				}

				return $value;
			}
		);
		Functions\when( 'get_option' )->alias(
			static function ( string $key, mixed $fallback = false ): mixed {
				if ( 'rankkernel_modules' === $key ) {
					return [ 'robots' ];
				}

				return $fallback;
			}
		);

		$GLOBALS['is_apache'] = true; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- test toggles Apache detection for the htaccess save path, unset after the save.

		$page = new SettingsPage( new SettingsStore(), new ModuleEnableMap() );

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_GET['section']           = 'htaccess';
		$_POST                     = [
			'_wpnonce'               => 'valid',
			'rk_htaccess_save'       => '1',
			'rk_htaccess_directives' => [ 'block_directory_browsing' => '1' ],
		];

		ob_start();
		$page->maybeHandleSave();
		ob_end_clean();

		unset( $GLOBALS['is_apache'] );

		$this->assertFileExists( $path );
		$this->assertStringContainsString( 'Options -Indexes', (string) file_get_contents( $path ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- test reads its own temp file.

		unlink( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- test removes its own temp file.
	}

	/**
	 * Test the htaccess save is refused when the module is off.
	 */
	public function test_htaccess_save_refused_when_robots_off(): void {
		$path = sys_get_temp_dir() . '/rkht_' . uniqid() . '.htaccess';

		if ( ! defined( 'ABSPATH' ) ) {
			define( 'ABSPATH', '/tmp/' );
		}

		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'check_admin_referer' )->justReturn( 1 );
		Functions\when( 'wp_safe_redirect' )->justReturn( true );
		Functions\when( 'apply_filters' )->alias(
			static function ( string $hook, mixed $value ) use ( $path ): mixed {
				if ( 'rankkernel/htaccess/path' === $hook ) {
					return $path;
				}

				return $value;
			}
		);
		Functions\when( 'get_option' )->alias(
			static function ( string $key, mixed $fallback = false ): mixed {
				if ( 'rankkernel_modules' === $key ) {
					return [];
				}

				return $fallback;
			}
		);

		$GLOBALS['is_apache'] = true; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- test toggles Apache detection for the htaccess save path, unset after the save.

		$page = new SettingsPage( new SettingsStore(), new ModuleEnableMap() );

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_GET['section']           = 'htaccess';
		$_POST                     = [
			'_wpnonce'               => 'valid',
			'rk_htaccess_save'       => '1',
			'rk_htaccess_directives' => [ 'block_directory_browsing' => '1' ],
		];

		ob_start();
		$page->maybeHandleSave();
		ob_end_clean();

		unset( $GLOBALS['is_apache'] );

		$this->assertFileDoesNotExist( $path, 'a disabled module must not write the file' );
	}

	/**
	 * Test a partial request renders only the section, on the load hook.
	 *
	 * The load hook is where the fix lives: the page callback runs after the
	 * admin header, so a partial rendered there would ship the whole admin
	 * page and the section loader would swap that in. Rendering on the load
	 * hook keeps the reply to the section and its save button.
	 */
	public function test_partial_request_renders_only_the_section_on_the_load_hook(): void {
		Functions\when( 'get_post_types' )->justReturn( [ 'post' => 'post' ] );
		Functions\when( 'get_taxonomies' )->justReturn( [] );
		Functions\when( 'get_object_taxonomies' )->justReturn( [] );
		Functions\when( 'get_taxonomy' )->justReturn( false );

		$this->stubCrawlPage( [] );

		$_GET['section']    = 'breadcrumbs';
		$_GET['rk_partial'] = 'breadcrumbs';

		$page = new SettingsPage( new SettingsStore(), new ModuleEnableMap() );

		ob_start();
		$page->maybeHandleSave();
		$output = (string) ob_get_clean();

		$this->assertStringContainsString( 'id="rk-section-breadcrumbs"', $output );
		$this->assertStringNotContainsString( 'rk-settings-nav', $output );
		$this->assertStringNotContainsString( '<form', $output );
		$this->assertStringNotContainsString( 'wpwrap', $output );
		$this->assertStringNotContainsString( '<html', $output );
	}

	/**
	 * Test a normal page load renders nothing on the load hook.
	 *
	 * Without a partial the hook must stay silent, so the page callback still
	 * renders the full settings screen.
	 */
	public function test_load_hook_renders_nothing_without_a_partial(): void {
		Functions\when( 'get_post_types' )->justReturn( [ 'post' => 'post' ] );
		Functions\when( 'get_taxonomies' )->justReturn( [] );
		Functions\when( 'get_object_taxonomies' )->justReturn( [] );
		Functions\when( 'get_taxonomy' )->justReturn( false );

		$this->stubCrawlPage( [] );

		$_GET['section'] = 'breadcrumbs';

		$page = new SettingsPage( new SettingsStore(), new ModuleEnableMap() );

		ob_start();
		$page->maybeHandleSave();
		$output = (string) ob_get_clean();

		$this->assertSame( '', $output );
	}

	/**
	 * Test the social section renders its stored image and site handle.
	 */
	public function test_social_section_renders_stored_image_and_site_handle(): void {
		$this->stubSettingsPageRender();

		$_GET['section'] = 'social';

		$page = $this->makePage(
			[
				'social_default_image'    => 'https://example.com/social.jpg',
				'social_default_image_id' => 42,
				'twitter_site'            => 'rankkernel',
			]
		);

		ob_start();
		$page->render();
		$output = (string) ob_get_clean();

		$this->assertStringContainsString( 'section=social', $output );
		$this->assertStringContainsString( 'id="rk-section-social"', $output );
		$this->assertStringContainsString( 'name="social_default_image"', $output );
		$this->assertStringContainsString( 'name="social_default_image_id"', $output );
		$this->assertStringContainsString( 'name="twitter_site"', $output );
		$this->assertStringContainsString( 'value="https://example.com/social.jpg"', $output );
		$this->assertStringContainsString( 'value="42"', $output );
		$this->assertStringContainsString( 'value="rankkernel"', $output );
		$this->assertStringContainsString( 'id="rk-social-default-image-select"', $output );
		$this->assertStringContainsString( 'aria-describedby="rk-twitter-site-hint"', $output );
		$this->assertStringContainsString( 'id="rk-twitter-site-hint"', $output );
		$this->assertStringContainsString( 'aria-describedby="rk-social-profiles-hint"', $output );
		$this->assertStringContainsString( 'id="rk-social-profiles-hint"', $output );
	}

	/**
	 * Test social settings save through type specific sanitizers.
	 */
	public function test_social_settings_save_uses_type_specific_sanitizers(): void {
		$page = $this->makePage();

		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'check_admin_referer' )->justReturn( 1 );
		Functions\when( 'wp_safe_redirect' )->justReturn( true );

		$captured = null;
		Functions\when( 'update_option' )->alias(
			static function ( string $key, mixed $value ) use ( &$captured ): bool {
				if ( 'rankkernel_settings' === $key ) {
					$captured = $value;
				}

				return true;
			}
		);

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST                     = [
			'rankkernel_save'         => '1',
			'social_default_image'    => ' https://example.com/social.jpg ',
			'social_default_image_id' => '42',
			'twitter_site'            => ' @rank-kernel ',
		];

		ob_start();
		$page->maybeHandleSave();
		ob_end_clean();

		$this->assertIsArray( $captured );
		$this->assertSame( 'https://example.com/social.jpg', $captured['social_default_image'] );
		$this->assertSame( 42, $captured['social_default_image_id'] );
		$this->assertSame( 'rankkernel', $captured['twitter_site'] );
	}

	/**
	 * Test hostile social settings are neutralised by their dedicated sanitizers.
	 */
	public function test_social_settings_rejects_hostile_values(): void {
		$page = $this->makePage();

		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'check_admin_referer' )->justReturn( 1 );
		Functions\when( 'wp_safe_redirect' )->justReturn( true );

		$captured = null;
		Functions\when( 'update_option' )->alias(
			static function ( string $key, mixed $value ) use ( &$captured ): bool {
				if ( 'rankkernel_settings' === $key ) {
					$captured = $value;
				}

				return true;
			}
		);

		$hostileHandle = '\"><script>alert(1)</script>@foo bar';

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST                     = [
			'rankkernel_save'         => '1',
			'social_default_image'    => 'javascript:alert(1)',
			'social_default_image_id' => '-7',
			'twitter_site'            => $hostileHandle,
		];

		ob_start();
		$page->maybeHandleSave();
		ob_end_clean();

		$this->assertIsArray( $captured );
		$this->assertSame( '', $captured['social_default_image'] );
		$this->assertSame( 0, $captured['social_default_image_id'] );
		// The boundary sanitizer strips the script tag before the handle sanitizer
		// removes punctuation, so the hostile tag text is not retained.
		$this->assertSame( 'alert1foobar', $captured['twitter_site'] );
		$this->assertMatchesRegularExpression( '/^[A-Za-z0-9_]{0,15}$/', $captured['twitter_site'] );
	}

	/**
	 * Test non numeric and negative image ids both save as zero.
	 */
	public function test_non_numeric_or_negative_image_id_saves_as_zero(): void {
		$captured = [];
		Functions\when( 'update_option' )->alias(
			static function ( string $key, mixed $value ) use ( &$captured ): bool {
				if ( 'rankkernel_settings' === $key ) {
					$captured[] = $value;
				}

				return true;
			}
		);
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'check_admin_referer' )->justReturn( 1 );
		Functions\when( 'wp_safe_redirect' )->justReturn( true );

		foreach ( [ 'not-a-number', '-7' ] as $rawId ) {
			// Seed a non-zero id so the sanitized zero below actually changes
			// the stored value and a write must occur.
			$page = $this->makePage( [ 'social_default_image_id' => 5 ] );

			$_SERVER['REQUEST_METHOD'] = 'POST';
			$_GET['section']           = 'social';
			$_POST                     = [
				'rankkernel_save'         => '1',
				'social_default_image_id' => $rawId,
			];

			ob_start();
			$page->maybeHandleSave();
			ob_end_clean();
		}

		$this->assertCount( 2, $captured );
		$this->assertSame( 0, $captured[0]['social_default_image_id'] );
		$this->assertSame( 0, $captured[1]['social_default_image_id'] );
	}

	/**
	 * Test the social section is accepted by the partial loader.
	 */
	public function test_social_section_is_reachable_as_a_partial(): void {
		$this->stubSettingsPageRender();

		$_GET['section']    = 'social';
		$_GET['rk_partial'] = 'social';

		$page = $this->makePage();

		ob_start();
		$page->maybeHandleSave();
		$output = (string) ob_get_clean();

		$this->assertStringContainsString( 'id="rk-section-social"', $output );
		$this->assertStringNotContainsString( 'rk-settings-nav', $output );
	}

	/**
	 * Test the profile field renders the stored handle in bare form.
	 */
	public function test_user_profile_field_renders_sanitized_handle(): void {
		$hooks = [];
		$this->captureProfileHooks( $hooks );
		( new UserProfileField() )->register();

		$this->assertArrayHasKey( 'show_user_profile', $hooks );
		$this->assertArrayHasKey( 'edit_user_profile', $hooks );
		$this->assertArrayHasKey( 'personal_options_update', $hooks );
		$this->assertArrayHasKey( 'edit_user_profile_update', $hooks );

		Functions\when( 'get_user_meta' )->alias(
			static function ( mixed ...$args ): string {
				unset( $args );

				return '@author_handle';
			}
		);

		ob_start();
		call_user_func( $hooks['show_user_profile'][0], (object) [ 'ID' => 42 ] );
		$output = (string) ob_get_clean();

		$this->assertStringContainsString( 'name="rankkernel_twitter_handle"', $output );
		$this->assertStringContainsString( 'value="author_handle"', $output );
		$this->assertStringNotContainsString( '@author_handle', $output );
	}

	/**
	 * Test the profile field saves a normalised handle with edit capability.
	 */
	public function test_user_profile_field_saves_with_edit_user_capability(): void {
		$hooks = [];
		$this->captureProfileHooks( $hooks );
		( new UserProfileField() )->register();
		$this->assertProfileHook( $hooks, 'personal_options_update' );

		Functions\when( 'check_admin_referer' )->justReturn( 1 );
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'get_user_meta' )->justReturn( '' );
		$captured = [];
		Functions\when( 'update_user_meta' )->alias(
			static function ( int $userId, string $key, mixed $value ) use ( &$captured ): bool {
				$captured[] = [ $userId, $key, $value ];

				return true;
			}
		);

		$_POST = [
			'_wpnonce'                  => 'valid',
			'rankkernel_twitter_handle' => '@author-handle',
		];

		call_user_func( $hooks['personal_options_update'][0], 42 );

		$this->assertSame( [ [ 42, 'rankkernel_twitter_handle', 'authorhandle' ] ], $captured );
	}

	/**
	 * Test the profile field refuses a user the current user cannot edit.
	 */
	public function test_user_profile_field_does_not_save_without_edit_user_capability(): void {
		$hooks = [];
		$this->captureProfileHooks( $hooks );
		( new UserProfileField() )->register();
		$this->assertProfileHook( $hooks, 'edit_user_profile_update' );

		Functions\when( 'check_admin_referer' )->justReturn( 1 );
		Functions\when( 'current_user_can' )->justReturn( false );
		Functions\expect( 'update_user_meta' )->never();

		$_POST = [
			'_wpnonce'                  => 'valid',
			'rankkernel_twitter_handle' => 'authorhandle',
		];

		$this->expectException( \RuntimeException::class );
		$this->expectExceptionMessage( 'wp_die' );

		call_user_func( $hooks['edit_user_profile_update'][0], 42 );
	}

	/**
	 * Test the profile field does not write when its input is absent.
	 */
	public function test_user_profile_field_does_not_save_when_field_is_absent(): void {
		$hooks = [];
		$this->captureProfileHooks( $hooks );
		( new UserProfileField() )->register();
		$this->assertProfileHook( $hooks, 'personal_options_update' );

		Functions\when( 'check_admin_referer' )->justReturn( 1 );
		Functions\when( 'current_user_can' )->justReturn( true );
		$called = false;
		Functions\when( 'update_user_meta' )->alias(
			static function () use ( &$called ): bool {
				$called = true;

				return true;
			}
		);

		$_POST = [ '_wpnonce' => 'valid' ];

		call_user_func( $hooks['personal_options_update'][0], 42 );

		$this->assertFalse( $called );
	}

	/**
	 * Test the profile field refuses a request with an invalid profile nonce.
	 */
	public function test_user_profile_field_does_not_save_without_valid_profile_nonce(): void {
		$hooks = [];
		$this->captureProfileHooks( $hooks );
		( new UserProfileField() )->register();
		$this->assertProfileHook( $hooks, 'personal_options_update' );

		Functions\when( 'check_admin_referer' )->alias(
			static function (): void {
				wp_die( 'Bad nonce' );
			}
		);
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\expect( 'update_user_meta' )->never();

		$_POST = [
			'_wpnonce'                  => 'invalid',
			'rankkernel_twitter_handle' => 'authorhandle',
		];

		$this->expectException( \RuntimeException::class );
		$this->expectExceptionMessage( 'wp_die' );

		call_user_func( $hooks['personal_options_update'][0], 42 );
	}

	/**
	 * Test the profile field surfaces a failed handle write.
	 *
	 * A strict false from update_user_meta means nothing was stored, so the
	 * handler stops with a visible error instead of letting core show its own
	 * success notice.
	 */
	public function test_user_profile_field_reports_a_failed_write(): void {
		$hooks = [];
		$this->captureProfileHooks( $hooks );
		( new UserProfileField() )->register();
		$this->assertProfileHook( $hooks, 'personal_options_update' );

		Functions\when( 'check_admin_referer' )->justReturn( 1 );
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'get_user_meta' )->justReturn( '' );
		Functions\when( 'update_user_meta' )->justReturn( false );

		$_POST = [
			'_wpnonce'                  => 'valid',
			'rankkernel_twitter_handle' => 'authorhandle',
		];

		$this->expectException( \RuntimeException::class );
		$this->expectExceptionMessage( 'wp_die' );

		call_user_func( $hooks['personal_options_update'][0], 42 );
	}

	/**
	 * Test an array shaped handle is ignored instead of fatalling the sanitiser.
	 */
	public function test_user_profile_field_ignores_an_array_shaped_handle(): void {
		$hooks = [];
		$this->captureProfileHooks( $hooks );
		( new UserProfileField() )->register();
		$this->assertProfileHook( $hooks, 'personal_options_update' );

		Functions\when( 'check_admin_referer' )->justReturn( 1 );
		Functions\when( 'current_user_can' )->justReturn( true );
		$called = false;
		Functions\when( 'update_user_meta' )->alias(
			static function () use ( &$called ): bool {
				$called = true;

				return true;
			}
		);

		$_POST = [
			'_wpnonce'                  => 'valid',
			'rankkernel_twitter_handle' => [ 'nested' => 'value' ],
		];

		call_user_func( $hooks['personal_options_update'][0], 42 );

		$this->assertFalse( $called, 'an array shaped handle must be ignored, not passed to the sanitiser' );
	}

	/**
	 * Test the profile field succeeds without error when the handle is unchanged.
	 */
	public function test_user_profile_field_succeeds_when_handle_is_unchanged(): void {
		$hooks = [];
		$this->captureProfileHooks( $hooks );
		( new UserProfileField() )->register();
		$this->assertProfileHook( $hooks, 'personal_options_update' );

		Functions\when( 'check_admin_referer' )->justReturn( 1 );
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'get_user_meta' )->justReturn( 'authorhandle' );
		Functions\expect( 'update_user_meta' )->never();
		Functions\expect( 'wp_die' )->never();

		$_POST = [
			'_wpnonce'                  => 'valid',
			'rankkernel_twitter_handle' => '@authorhandle',
		];

		call_user_func( $hooks['personal_options_update'][0], 42 );
		$this->assertTrue( true );
	}

	/**
	 * Make a page whose robots module is enabled and whose llms option is seeded.
	 *
	 * @param array<string, mixed> $settings Stored main settings values.
	 * @param array<string, mixed> $llms     Stored llms settings values.
	 * @return SettingsPage The result.
	 */
	private function makeRobotsPage( array $settings = [], array $llms = [] ): SettingsPage {
		Functions\when( 'wp_rand' )->justReturn( 7 );
		Functions\when( 'wp_check_invalid_utf8' )->alias( static fn ( string $v ): string => $v );
		Functions\when( 'get_option' )->alias(
			static function ( string $key, mixed $fallback = false ) use ( $settings, $llms ): mixed {
				if ( 'rankkernel_modules' === $key ) {
					return [ 'robots' ];
				}

				if ( 'rankkernel_settings' === $key ) {
					return $settings;
				}

				if ( 'rankkernel_llms_settings' === $key ) {
					return $llms;
				}

				if ( 'rankkernel_robots_settings' === $key ) {
					return [];
				}

				return $fallback;
			}
		);

		return new SettingsPage( new SettingsStore(), new ModuleEnableMap() );
	}

	/**
	 * Saving from an unrelated tab keeps a curated llms.txt byte-identical.
	 */
	public function test_save_from_unrelated_tab_preserves_llms(): void {
		$page = $this->makeRobotsPage(
			[],
			[
				'enabled' => true,
				'summary' => 'Curated summary.',
				'content' => 'Curated document.',
			]
		);

		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'check_admin_referer' )->justReturn( 1 );

		$writes = [];

		Functions\when( 'update_option' )->alias(
			static function ( string $key, mixed $value ) use ( &$writes ): bool {
				$writes[ $key ] = $value;

				return true;
			}
		);
		Functions\when( 'wp_safe_redirect' )->justReturn( true );

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_GET['section']           = 'webmaster';
		$_POST                     = [
			'_wpnonce'         => 'valid',
			'rankkernel_save'  => '1',
			'webmaster_google' => 'google123',
		];

		ob_start();
		$page->maybeHandleSave();
		ob_end_clean();

		$this->assertArrayNotHasKey( 'rankkernel_llms_settings', $writes, 'a webmaster save must not touch llms.txt' );
		$this->assertArrayNotHasKey( 'rankkernel_robots_settings', $writes, 'a webmaster save must not touch robots policy' );
	}

	/**
	 * Saving from an unrelated tab keeps an undecided purge state undecided.
	 */
	public function test_save_from_unrelated_tab_preserves_purge_null(): void {
		$page = $this->makeRobotsPage( [ 'separator' => '|' ] );

		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'check_admin_referer' )->justReturn( 1 );

		$writes = [];

		Functions\when( 'update_option' )->alias(
			static function ( string $key, mixed $value ) use ( &$writes ): bool {
				$writes[ $key ] = $value;

				return true;
			}
		);
		Functions\when( 'wp_safe_redirect' )->justReturn( true );

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_GET['section']           = 'general';
		$_POST                     = [
			'_wpnonce'        => 'valid',
			'rankkernel_save' => '1',
			'separator'       => '|',
		];

		ob_start();
		$page->maybeHandleSave();
		ob_end_clean();

		if ( isset( $writes['rankkernel_settings'] ) && is_array( $writes['rankkernel_settings'] ) ) {
			$this->assertArrayNotHasKey( 'purge_on_uninstall', $writes['rankkernel_settings'], 'a general save must not decide purge_on_uninstall' );
		} else {
			$this->assertArrayNotHasKey( 'rankkernel_settings', $writes, 'a general save with no changes writes nothing' );
		}
	}

	/**
	 * Saving from the llms tab still writes the llms document.
	 */
	public function test_save_from_llms_tab_writes_llms(): void {
		$page = $this->makeRobotsPage();

		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'check_admin_referer' )->justReturn( 1 );
		Functions\when( 'wp_rand' )->justReturn( 7 );

		$writes = [];

		Functions\when( 'update_option' )->alias(
			static function ( string $key, mixed $value ) use ( &$writes ): bool {
				$writes[ $key ] = $value;

				return true;
			}
		);
		Functions\when( 'wp_safe_redirect' )->justReturn( true );

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_GET['section']           = 'llms';
		$_POST                     = [
			'_wpnonce'        => 'valid',
			'rankkernel_save' => '1',
			'rk_llms_enabled' => '1',
			'rk_llms_summary' => 'Fresh summary.',
			'rk_llms_content' => 'Fresh document.',
		];

		ob_start();
		$page->maybeHandleSave();
		ob_end_clean();

		$this->assertArrayHasKey( 'rankkernel_llms_settings', $writes, 'an llms save must write llms.txt' );
		$this->assertSame( 'Fresh document.', $writes['rankkernel_llms_settings']['content'] );
	}

	/**
	 * Test an llms save flushes rewrite rules so the route goes live at once.
	 */
	public function test_llms_save_flushes_rewrite_rules(): void {
		$page = $this->makeRobotsPage();

		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'check_admin_referer' )->justReturn( 1 );
		Functions\when( 'wp_rand' )->justReturn( 7 );
		Functions\when( 'update_option' )->justReturn( true );
		Functions\when( 'wp_safe_redirect' )->justReturn( true );

		$flushes = 0;

		Functions\when( 'flush_rewrite_rules' )->alias(
			static function () use ( &$flushes ): void {
				++$flushes;
			}
		);

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_GET['section']           = 'llms';
		$_POST                     = [
			'_wpnonce'        => 'valid',
			'rankkernel_save' => '1',
			'rk_llms_enabled' => '1',
			'rk_llms_summary' => 'Fresh summary.',
			'rk_llms_content' => 'Fresh document.',
		];

		ob_start();
		$page->maybeHandleSave();
		ob_end_clean();

		$this->assertSame( 1, $flushes, 'a successful llms save flushes exactly once' );
	}

	/**
	 * The save nonce is scoped to the posted section.
	 */
	public function test_save_uses_section_specific_nonce(): void {
		$page = $this->makeRobotsPage();

		Functions\when( 'current_user_can' )->justReturn( true );

		$actions = [];

		Functions\when( 'check_admin_referer' )->alias(
			static function ( string $action ) use ( &$actions ): bool {
				$actions[] = $action;

				return true;
			}
		);
		Functions\when( 'update_option' )->justReturn( true );
		Functions\when( 'wp_safe_redirect' )->justReturn( true );

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_GET['section']           = 'robots';
		$_POST                     = [
			'_wpnonce'        => 'valid',
			'rankkernel_save' => '1',
		];

		ob_start();
		$page->maybeHandleSave();
		ob_end_clean();

		$this->assertContains( 'rankkernel_settings_robots', $actions, 'a robots save must verify the robots nonce' );
	}

	/**
	 * Save a social section POST through the real handler and capture the write.
	 *
	 * @param array<string, mixed> $seeded Stored settings before the save.
	 * @param array<string, mixed> $post   Posted social fields.
	 * @return array<string, mixed>|null Captured settings, or null when nothing was written.
	 */
	private function saveSocialPost( array $seeded, array $post ): ?array {
		$page = $this->makePage( $seeded );

		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'check_admin_referer' )->justReturn( 1 );
		Functions\when( 'wp_safe_redirect' )->justReturn( true );

		$captured = null;
		Functions\when( 'update_option' )->alias(
			static function ( string $key, mixed $value ) use ( &$captured ): bool {
				if ( 'rankkernel_settings' === $key && is_array( $value ) ) {
					$captured = $value;
				}

				return true;
			}
		);

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_GET['section']           = 'social';
		$_POST                     = array_merge( [ 'rankkernel_save' => '1' ], $post );

		ob_start();
		$page->maybeHandleSave();
		ob_end_clean();

		return $captured;
	}

	/**
	 * M-5 case 16: a valid HTTPS URL with a zero id is sanitized and persisted.
	 */
	public function test_social_default_image_https_url_with_zero_id_persists(): void {
		$saved = $this->saveSocialPost(
			[],
			[
				'social_default_image'    => ' https://example.com/social-card.jpg ',
				'social_default_image_id' => '0',
			]
		);

		$this->assertIsArray( $saved );
		$this->assertSame( 'https://example.com/social-card.jpg', $saved['social_default_image'] );
		$this->assertSame( 0, $saved['social_default_image_id'] );
	}

	/**
	 * M-5 case 16: a valid HTTP URL is accepted by the same sanitization path.
	 */
	public function test_social_default_image_http_url_persists(): void {
		$saved = $this->saveSocialPost(
			[],
			[ 'social_default_image' => 'http://cdn.example.org/wp-content/uploads/hero.jpg' ]
		);

		$this->assertIsArray( $saved );
		$this->assertSame( 'http://cdn.example.org/wp-content/uploads/hero.jpg', $saved['social_default_image'] );
	}

	/**
	 * M-5 case 16: an empty URL clears a previously stored default.
	 */
	public function test_social_default_image_empty_url_clears_stored_default(): void {
		$saved = $this->saveSocialPost(
			[
				'social_default_image'    => 'https://example.com/old.jpg',
				'social_default_image_id' => 7,
			],
			[
				'social_default_image'    => '',
				'social_default_image_id' => '0',
			]
		);

		$this->assertIsArray( $saved );
		$this->assertSame( '', $saved['social_default_image'] );
		$this->assertSame( 0, $saved['social_default_image_id'] );
	}

	/**
	 * M-5 case 16: a disallowed URL scheme never reaches persisted settings.
	 */
	public function test_social_default_image_rejects_disallowed_scheme(): void {
		$saved = $this->saveSocialPost(
			[
				'social_default_image'    => 'https://example.com/good.jpg',
				'social_default_image_id' => 7,
			],
			[
				'social_default_image'    => 'javascript:alert(1)',
				'social_default_image_id' => '0',
			]
		);

		$this->assertIsArray( $saved );
		$this->assertSame( '', $saved['social_default_image'] );
		$this->assertSame( 0, $saved['social_default_image_id'] );
	}
	/**
	 * Portable settings export requires the manage capability.
	 */
	public function test_transfer_export_requires_capability(): void {
		$page = $this->makePage();

		Functions\when( 'current_user_can' )->justReturn( false );
		Functions\expect( 'update_option' )->never();
		Functions\expect( 'check_admin_referer' )->never();
		$_GET = [
			'rk_transfer' => 'export',
			'_wpnonce'    => 'valid',
		];

		$this->expectException( \RuntimeException::class );

		ob_start();
		try {
			$page->maybeHandleSave();
		} finally {
			ob_end_clean();
			$_GET = [];
		}
	}

	/**
	 * Portable settings export requires a valid nonce.
	 */
	public function test_transfer_export_requires_valid_nonce(): void {
		$page = $this->makePage();

		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'check_admin_referer' )->alias(
			static function (): void {
				wp_die( 'Bad nonce' );
			}
		);
		Functions\expect( 'update_option' )->never();

		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_GET                      = [
			'rk_transfer' => 'export',
			'_wpnonce'    => 'invalid',
		];

		$this->expectException( \RuntimeException::class );

		ob_start();
		try {
			$page->maybeHandleSave();
		} finally {
			ob_end_clean();
			$_GET = [];
		}
	}

	/**
	 * Portable settings validation denies an unauthorized user before any upload handling.
	 */
	public function test_transfer_validate_requires_capability(): void {
		$page = $this->makePage();

		Functions\when( 'current_user_can' )->justReturn( false );
		Functions\expect( 'update_option' )->never();
		Functions\expect( 'check_admin_referer' )->never();
		Functions\expect( 'set_transient' )->never();

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST                     = [
			'rk_transfer_validate' => '1',
			'_wpnonce'             => 'valid',
		];

		$this->expectException( \RuntimeException::class );
		$this->expectExceptionMessage( 'wp_die' );

		ob_start();
		try {
			$page->maybeHandleSave();
		} finally {
			ob_end_clean();
			$_POST = [];
		}
	}

	/**
	 * Portable settings export downloads only allowlisted fields.
	 */
	public function test_transfer_export_downloads_allowlisted_json(): void {
		$store = [
			'rankkernel_settings' => [
				'title_template'   => 'Export %title%',
				'webmaster_google' => 'SECRET-EXPORT',
			],
		];
		$page  = $this->makePage();

		Functions\when( 'get_option' )->alias(
			static function ( string $key, mixed $fallback = false ) use ( $store ): mixed {
				return $store[ $key ] ?? $fallback;
			}
		);
		Functions\expect( 'update_option' )->never();
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'check_admin_referer' )->justReturn( 1 );
		Functions\when( 'nocache_headers' )->justReturn( null );
		Functions\when( 'wp_json_encode' )->alias(
			static function ( mixed $data, int $options = 0 ): string {
				$encoded = json_encode( $data, $options ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- test stub, WordPress is not loaded in unit tests.

				return is_string( $encoded ) ? $encoded : '';
			}
		);

		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_GET                      = [
			'rk_transfer' => 'export',
			'_wpnonce'    => 'valid',
		];

		ob_start();
		$page->maybeHandleSave();
		$body = (string) ob_get_clean();
		$_GET = [];

		$decoded = json_decode( $body, true );
		$this->assertIsArray( $decoded );
		$this->assertSame( 'rankkernel-settings', $decoded['format'] );
		$this->assertSame( 1, $decoded['format_version'] );
		$this->assertSame( 'Export %title%', $decoded['settings']['general']['title_template'] );
		$this->assertArrayNotHasKey( 'webmaster_google', $decoded['settings']['general'] );
		$this->assertStringNotContainsString( 'SECRET-EXPORT', $body );
	}

	/**
	 * Import validation without an uploaded file rejects without writes.
	 */
	public function test_transfer_validate_without_file_rejects_without_writes(): void {
		$redirect = '';
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'check_admin_referer' )->justReturn( 1 );
		Functions\when( 'admin_url' )->alias( static fn ( string $p = '' ): string => 'https://example.com/wp-admin/' . ltrim( $p, '/' ) );
		Functions\when( 'wp_safe_redirect' )->alias(
			static function ( string $url ) use ( &$redirect ): bool {
				$redirect = $url;

				return true;
			}
		);
		Functions\expect( 'update_option' )->never();

		$page = $this->makePage();

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST                     = [
			'rk_transfer_validate' => '1',
			'_wpnonce'             => 'valid',
		];

		ob_start();
		$page->maybeHandleSave();
		ob_end_clean();
		$_POST = [];

		$this->assertStringContainsString( 'rk_notice=transfer_invalid', $redirect );
	}

	/**
	 * Import apply without a preview rejects without writes.
	 */
	public function test_transfer_apply_without_preview_rejects_without_writes(): void {
		$transients = [];
		Functions\when( 'get_transient' )->alias(
			static function ( string $k ) use ( &$transients ): mixed {
				return $transients[ $k ] ?? false;
			}
		);
		Functions\when( 'set_transient' )->alias(
			static function ( string $k, mixed $v ) use ( &$transients ): bool {
				$transients[ $k ] = $v;

				return true;
			}
		);
		Functions\when( 'delete_transient' )->alias(
			static function ( string $k ) use ( &$transients ): bool {
				unset( $transients[ $k ] );

				return true;
			}
		);
		Functions\when( 'get_current_user_id' )->justReturn( 7 );
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'check_admin_referer' )->justReturn( 1 );
		Functions\when( 'admin_url' )->alias( static fn ( string $p = '' ): string => 'https://example.com/wp-admin/' . ltrim( $p, '/' ) );
		$redirect = '';
		Functions\when( 'wp_safe_redirect' )->alias(
			static function ( string $url ) use ( &$redirect ): bool {
				$redirect = $url;

				return true;
			}
		);
		Functions\expect( 'update_option' )->never();

		$page = $this->makePage();

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST                     = [
			'rk_transfer_apply' => '1',
			'_wpnonce'          => 'valid',
		];

		ob_start();
		$page->maybeHandleSave();
		ob_end_clean();
		$_POST = [];

		$this->assertStringContainsString( 'rk_notice=transfer_invalid', $redirect );
	}

	/**
	 * A forged apply payload cannot inject settings outside the preview.
	 */
	public function test_transfer_apply_ignores_forged_posted_settings(): void {
		$transients = [];
		Functions\when( 'get_transient' )->alias(
			static function ( string $k ) use ( &$transients ): mixed {
				return $transients[ $k ] ?? false;
			}
		);
		Functions\when( 'set_transient' )->alias(
			static function ( string $k, mixed $v ) use ( &$transients ): bool {
				$transients[ $k ] = $v;

				return true;
			}
		);
		Functions\when( 'delete_transient' )->alias(
			static function ( string $k ) use ( &$transients ): bool {
				unset( $transients[ $k ] );

				return true;
			}
		);
		Functions\when( 'get_current_user_id' )->justReturn( 7 );
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'check_admin_referer' )->justReturn( 1 );
		Functions\when( 'admin_url' )->alias( static fn ( string $p = '' ): string => 'https://example.com/wp-admin/' . ltrim( $p, '/' ) );
		$redirect = '';
		Functions\when( 'wp_safe_redirect' )->alias(
			static function ( string $url ) use ( &$redirect ): bool {
				$redirect = $url;

				return true;
			}
		);
		Functions\when( 'wp_json_encode' )->alias(
			static function ( mixed $data, int $options = 0 ): string {
				$encoded = json_encode( $data, $options ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- test stub, WordPress is not loaded in unit tests.

				return is_string( $encoded ) ? $encoded : '';
			}
		);

		$stored = [
			'rankkernel_settings' => [ 'title_template' => 'Before apply' ],
		];
		Functions\when( 'get_option' )->alias(
			static function ( string $key, mixed $fallback = false ) use ( &$stored ): mixed {
				return $stored[ $key ] ?? $fallback;
			}
		);
		Functions\when( 'update_option' )->alias(
			static function ( string $key, mixed $value ) use ( &$stored ): bool {
				$stored[ $key ] = $value;

				return true;
			}
		);

		$transfer = new \RankKernel\Settings\SettingsTransfer();
		$preview  = $transfer->validate_json( '{"format":"rankkernel-settings","format_version":1,"settings":{"general":{"title_template":"Reviewed title"}}}' );
		$this->assertTrue( $preview['valid'] );
		$preview['dest_hash']                       = $transfer->destination_hash();
		$transients['rankkernel_settings_import_7'] = $preview;

		$page = new \RankKernel\Admin\SettingsPage(
			new \RankKernel\Settings\SettingsStore(),
			new \RankKernel\Modules\ModuleEnableMap()
		);

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST                     = [
			'rk_transfer_apply' => '1',
			'_wpnonce'          => 'valid',
			'settings'          => [
				'general' => [
					'title_template'   => 'Forged title',
					'webmaster_google' => 'forged-secret',
				],
			],
		];

		ob_start();
		$page->maybeHandleSave();
		ob_end_clean();
		$_POST = [];

		$this->assertStringContainsString( 'rk_notice=transfer_applied', $redirect );
		$this->assertSame( 'Reviewed title', $stored['rankkernel_settings']['title_template'] );
		$this->assertSame( '', $stored['rankkernel_settings']['webmaster_google'] );
		$this->assertStringNotContainsString( 'forged-secret', (string) wp_json_encode( $stored ) );
	}

	/**
	 * A changed destination requires refreshed validation before apply.
	 */
	public function test_transfer_apply_detects_changed_destination(): void {
		$transients = [];
		Functions\when( 'get_transient' )->alias(
			static function ( string $k ) use ( &$transients ): mixed {
				return $transients[ $k ] ?? false;
			}
		);
		Functions\when( 'set_transient' )->alias(
			static function ( string $k, mixed $v ) use ( &$transients ): bool {
				$transients[ $k ] = $v;

				return true;
			}
		);
		Functions\when( 'delete_transient' )->alias(
			static function ( string $k ) use ( &$transients ): bool {
				unset( $transients[ $k ] );

				return true;
			}
		);
		Functions\when( 'get_current_user_id' )->justReturn( 7 );
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'check_admin_referer' )->justReturn( 1 );
		Functions\when( 'admin_url' )->alias( static fn ( string $p = '' ): string => 'https://example.com/wp-admin/' . ltrim( $p, '/' ) );
		$redirect = '';
		Functions\when( 'wp_safe_redirect' )->alias(
			static function ( string $url ) use ( &$redirect ): bool {
				$redirect = $url;

				return true;
			}
		);
		Functions\when( 'wp_json_encode' )->alias(
			static function ( mixed $data, int $options = 0 ): string {
				$encoded = json_encode( $data, $options ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- test stub, WordPress is not loaded in unit tests.

				return is_string( $encoded ) ? $encoded : '';
			}
		);

		$stored = [
			'rankkernel_settings' => [ 'title_template' => 'Before apply' ],
		];
		Functions\when( 'get_option' )->alias(
			static function ( string $key, mixed $fallback = false ) use ( &$stored ): mixed {
				return $stored[ $key ] ?? $fallback;
			}
		);
		Functions\when( 'update_option' )->alias(
			static function ( string $key, mixed $value ) use ( &$stored ): bool {
				$stored[ $key ] = $value;

				return true;
			}
		);

		$transfer = new \RankKernel\Settings\SettingsTransfer();
		$preview  = $transfer->validate_json( '{"format":"rankkernel-settings","format_version":1,"settings":{"general":{"title_template":"Reviewed title"}}}' );
		$this->assertTrue( $preview['valid'] );
		$preview['dest_hash']                       = 'stale-hash-does-not-match';
		$transients['rankkernel_settings_import_7'] = $preview;

		$page = new \RankKernel\Admin\SettingsPage(
			new \RankKernel\Settings\SettingsStore(),
			new \RankKernel\Modules\ModuleEnableMap()
		);

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST                     = [
			'rk_transfer_apply' => '1',
			'_wpnonce'          => 'valid',
		];

		ob_start();
		$page->maybeHandleSave();
		ob_end_clean();
		$_POST = [];

		$this->assertStringContainsString( 'rk_notice=transfer_invalid', $redirect );
		$this->assertSame( 'Before apply', $stored['rankkernel_settings']['title_template'] );
	}

	/**
	 * A validated import applies and reports the real outcome.
	 */
	public function test_transfer_apply_persists_validated_settings(): void {
		$transients = [];
		Functions\when( 'get_transient' )->alias(
			static function ( string $k ) use ( &$transients ): mixed {
				return $transients[ $k ] ?? false;
			}
		);
		Functions\when( 'set_transient' )->alias(
			static function ( string $k, mixed $v ) use ( &$transients ): bool {
				$transients[ $k ] = $v;

				return true;
			}
		);
		Functions\when( 'delete_transient' )->alias(
			static function ( string $k ) use ( &$transients ): bool {
				unset( $transients[ $k ] );

				return true;
			}
		);
		Functions\when( 'get_current_user_id' )->justReturn( 7 );
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'check_admin_referer' )->justReturn( 1 );
		Functions\when( 'admin_url' )->alias( static fn ( string $p = '' ): string => 'https://example.com/wp-admin/' . ltrim( $p, '/' ) );
		$redirect = '';
		Functions\when( 'wp_safe_redirect' )->alias(
			static function ( string $url ) use ( &$redirect ): bool {
				$redirect = $url;

				return true;
			}
		);
		Functions\when( 'wp_json_encode' )->alias(
			static function ( mixed $data, int $options = 0 ): string {
				$encoded = json_encode( $data, $options ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- test stub, WordPress is not loaded in unit tests.

				return is_string( $encoded ) ? $encoded : '';
			}
		);

		$stored = [
			'rankkernel_settings' => [ 'title_template' => 'Before apply' ],
		];
		Functions\when( 'get_option' )->alias(
			static function ( string $key, mixed $fallback = false ) use ( &$stored ): mixed {
				return $stored[ $key ] ?? $fallback;
			}
		);
		Functions\when( 'update_option' )->alias(
			static function ( string $key, mixed $value ) use ( &$stored ): bool {
				$stored[ $key ] = $value;

				return true;
			}
		);

		$transfer = new \RankKernel\Settings\SettingsTransfer();
		$preview  = $transfer->validate_json( '{"format":"rankkernel-settings","format_version":1,"settings":{"general":{"title_template":"Reviewed title"}}}' );
		$this->assertTrue( $preview['valid'] );
		$preview['dest_hash']                       = $transfer->destination_hash();
		$transients['rankkernel_settings_import_7'] = $preview;

		$page = new \RankKernel\Admin\SettingsPage(
			new \RankKernel\Settings\SettingsStore(),
			new \RankKernel\Modules\ModuleEnableMap()
		);

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST                     = [
			'rk_transfer_apply' => '1',
			'_wpnonce'          => 'valid',
		];

		ob_start();
		$page->maybeHandleSave();
		ob_end_clean();
		$_POST = [];

		$this->assertStringContainsString( 'rk_notice=transfer_applied', $redirect );
		$this->assertSame( 'Reviewed title', $stored['rankkernel_settings']['title_template'] );
	}

	/**
	 * The advanced section exposes the portable settings transfer controls.
	 */
	public function test_advanced_section_renders_transfer_controls(): void {
		Functions\when( 'get_post_types' )->justReturn( [ 'post' => 'post' ] );
		Functions\when( 'get_taxonomies' )->justReturn( [] );
		Functions\when( 'get_object_taxonomies' )->justReturn( [] );
		Functions\when( 'get_taxonomy' )->justReturn( false );
		Functions\when( 'get_bloginfo' )->justReturn( 'Example Site' );
		Functions\when( 'get_current_user_id' )->justReturn( 7 );
		Functions\when( 'get_transient' )->justReturn( false );
		Functions\when( 'wp_nonce_url' )->alias(
			static function ( string $url ): string {
				return $url . '&_wpnonce=valid';
			}
		);
		Functions\when( 'wp_create_nonce' )->alias( static fn ( string $action ): string => 'valid-nonce' ); // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- stub mirrors the WordPress wp_create_nonce signature.
		Functions\when( 'wp_nonce_field' )->justReturn( '' );
		Functions\when( 'checked' )->alias( static fn ( mixed $a, mixed $b, bool $display = true ): string => '' ); // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found,Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- stub mirrors the WordPress checked signature.

		$_GET['section'] = 'advanced';

		ob_start();
		$this->makePage()->render();
		$html = (string) ob_get_clean();
		$_GET = [];

		$this->assertStringContainsString( 'Export Settings', $html );
		$this->assertStringContainsString( 'rk_transfer=export', $html );
		$this->assertStringContainsString( 'rk_settings_file', $html );
		$this->assertStringContainsString( 'rk_transfer_validate', $html );
	}
}
