<?php
/**
 * Integration tests for the SEO_Integration utility class.
 *
 * @package WordPress\AI\Tests\Integration\Includes\Abilities\Meta_Description
 */

namespace WordPress\AI\Tests\Integration\Includes\Abilities\Meta_Description;

use WP_UnitTestCase;
use WordPress\AI\Abilities\Meta_Description\SEO_Integration;

/**
 * SEO_Integration test case.
 *
 * @since 0.7.0
 */
class SEO_IntegrationTest extends WP_UnitTestCase {

	/**
	 * Set up test case.
	 *
	 * @since 1.4.0
	 */
	public function setUp(): void {
		parent::setUp();
		SEO_Integration::clear_cache();
	}

	/**
	 * Tear down test case.
	 *
	 * @since 0.7.0
	 */
	public function tearDown(): void {
		remove_all_filters( 'wpai_meta_description_seo_plugins' );
		remove_all_filters( 'wpai_meta_description_meta_key' );
		SEO_Integration::clear_cache();
		remove_action( 'activated_plugin', array( SEO_Integration::class, 'clear_cache_on_plugin_change' ) );
		remove_action( 'deactivated_plugin', array( SEO_Integration::class, 'clear_cache_on_plugin_change' ) );
		parent::tearDown();
	}

	/**
	 * Activates Yoast SEO in the active plugins list.
	 *
	 * @return array<string> The previously active plugins, to restore afterwards.
	 */
	private function activate_yoast(): array {
		$active = get_option( 'active_plugins', array() );
		update_option( 'active_plugins', array_merge( $active, array( 'wordpress-seo/wp-seo.php' ) ) );

		return $active;
	}

	/**
	 * Test that get_supported_plugins() returns the expected default plugins and can be filtered.
	 *
	 * @since 0.7.0
	 */
	public function test_get_supported_plugins() {
		$plugins = SEO_Integration::get_supported_plugins();

		$this->assertIsArray( $plugins, 'Supported plugins should be an array' );
		$this->assertArrayHasKey( 'yoast-seo', $plugins, 'Should include Yoast SEO' );
		$this->assertArrayHasKey( 'rank-math', $plugins, 'Should include Rank Math' );
		$this->assertArrayHasKey( 'all-in-one-seo', $plugins, 'Should include All in One SEO' );
		$this->assertArrayHasKey( 'seopress', $plugins, 'Should include SEOPress' );

		foreach ( $plugins as $slug => $info ) {
			$this->assertArrayHasKey( 'file', $info, "Plugin '{$slug}' should have a file key" );
			$this->assertArrayHasKey( 'meta_key', $info, "Plugin '{$slug}' should have a meta_key key" );
		}

		add_filter(
			'wpai_meta_description_seo_plugins',
			static function ( $plugins ) {
				$plugins['custom-seo'] = array(
					'file'     => 'custom-seo/custom-seo.php',
					'meta_key' => '_custom_seo_description',
				);
				return $plugins;
			}
		);

		$plugins = SEO_Integration::get_supported_plugins();

		$this->assertArrayHasKey( 'custom-seo', $plugins, 'Custom SEO plugin should be registered' );
		$this->assertEquals( '_custom_seo_description', $plugins['custom-seo']['meta_key'], 'Custom meta key should match' );
	}

	/**
	 * Test that get_meta_key() returns the key for known plugins, falls back otherwise, and can be filtered.
	 *
	 * @since 0.7.0
	 */
	public function test_get_meta_key() {
		$this->assertEquals( SEO_Integration::FALLBACK_META_KEY, SEO_Integration::get_meta_key(), 'Should return fallback meta key when no plugin is active' );
		$this->assertEquals( '_yoast_wpseo_metadesc', SEO_Integration::get_meta_key( 'yoast-seo' ), 'Should return Yoast meta key' );
		$this->assertEquals( 'rank_math_description', SEO_Integration::get_meta_key( 'rank-math' ), 'Should return Rank Math meta key' );
		$this->assertEquals( '_aioseo_description', SEO_Integration::get_meta_key( 'all-in-one-seo' ), 'Should return AIOSEO meta key' );
		$this->assertEquals( '_seopress_titles_desc', SEO_Integration::get_meta_key( 'seopress' ), 'Should return SEOPress meta key' );
		$this->assertEquals( SEO_Integration::FALLBACK_META_KEY, SEO_Integration::get_meta_key( 'unknown-plugin' ), 'Should return fallback for unknown plugin' );

		add_filter(
			'wpai_meta_description_meta_key',
			static function () {
				return '_custom_override_key';
			}
		);

		$this->assertEquals( '_custom_override_key', SEO_Integration::get_meta_key(), 'Meta key should be overridable via filter' );
	}

	/**
	 * Test that detect_active_plugin() returns and caches the active plugin's slug, which get_meta_key() auto-detects.
	 *
	 * @since 0.7.0
	 */
	public function test_detect_active_plugin_returns_and_caches_slug() {
		$active = $this->activate_yoast();

		// First call scans and caches the detected slug.
		$this->assertEquals( 'yoast-seo', SEO_Integration::detect_active_plugin(), 'Should return the slug of the active plugin' );
		$this->assertEquals( 'yoast-seo', get_transient( SEO_Integration::CACHE_KEY ), 'The detected slug should be cached.' );
		$this->assertEquals( '_yoast_wpseo_metadesc', SEO_Integration::get_meta_key(), 'Should return the meta key of the detected active plugin' );

		// Deactivating without clearing the cache still returns the cached slug.
		update_option( 'active_plugins', $active );
		$this->assertEquals( 'yoast-seo', SEO_Integration::detect_active_plugin(), 'Should return the cached slug until the cache is cleared.' );
	}

	/**
	 * Test that detect_active_plugin() returns null when no SEO plugin is active and caches that result until clear_cache().
	 *
	 * @since 1.4.0
	 */
	public function test_detect_active_plugin_caches_none_result() {
		// With no SEO plugin active, the "none" result is cached.
		$this->assertNull( SEO_Integration::detect_active_plugin(), 'Should return null when no SEO plugin is active' );
		$this->assertNotFalse( get_transient( SEO_Integration::CACHE_KEY ), 'The "none active" result should be cached.' );

		// Activating a plugin afterwards still returns null until the cache is cleared.
		$active = $this->activate_yoast();
		$this->assertNull( SEO_Integration::detect_active_plugin(), 'Should return the cached "none" result until cleared.' );

		// Clearing the cache lets a fresh scan pick up the newly active plugin.
		SEO_Integration::clear_cache();
		$this->assertFalse( get_transient( SEO_Integration::CACHE_KEY ), 'clear_cache() should delete the cached value.' );
		$this->assertEquals( 'yoast-seo', SEO_Integration::detect_active_plugin(), 'A fresh scan should find the newly active plugin.' );

		update_option( 'active_plugins', $active );
	}

	/**
	 * Test that register_cache_invalidation() clears the cache when a plugin is activated or deactivated.
	 *
	 * Core passes `activate_plugin()`'s `$network_wide` argument to `activated_plugin`
	 * unchanged, and WP-CLI before 2.9.0 passes null for it.
	 *
	 * @dataProvider data_plugin_changes
	 *
	 * @since 1.4.0
	 *
	 * @param string    $action       The plugin action.
	 * @param bool|null $network_wide The network flag.
	 */
	public function test_cache_is_cleared_on_plugin_change( string $action, ?bool $network_wide ) {
		SEO_Integration::register_cache_invalidation();
		set_transient( SEO_Integration::CACHE_KEY, 'yoast-seo', DAY_IN_SECONDS );

		do_action( $action, 'some-plugin/some-plugin.php', $network_wide ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Core hooks under test.

		$this->assertFalse( get_transient( SEO_Integration::CACHE_KEY ), "{$action} should clear the cache." );
	}

	/**
	 * Data provider for test_cache_is_cleared_on_plugin_change().
	 *
	 * @return array<string, array{0: string, 1: bool|null}>
	 */
	public function data_plugin_changes(): array {
		return array(
			'activation, false network flag'  => array( 'activated_plugin', false ),
			// WP-CLI before 2.9.0 fires activated_plugin with a null network flag (fixed in 1.6.0).
			'activation, null network flag'   => array( 'activated_plugin', null ),
			'deactivation, null network flag' => array( 'deactivated_plugin', null ),
		);
	}

	/**
	 * Test that a network-wide plugin change clears the per-site cache on every site, and a single-site change only the current one.
	 *
	 * @group ms-required
	 *
	 * @dataProvider data_network_flags
	 *
	 * @since 1.4.0
	 *
	 * @param bool $network_wide Whether the change is network-wide.
	 */
	public function test_plugin_change_clears_cache_across_sites( bool $network_wide ) {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'This test requires a multisite installation.' );
		}

		$second_blog_id = self::factory()->blog->create();

		SEO_Integration::register_cache_invalidation();

		// Cache a value on both sites.
		set_transient( SEO_Integration::CACHE_KEY, 'yoast-seo', DAY_IN_SECONDS );
		switch_to_blog( $second_blog_id );
		set_transient( SEO_Integration::CACHE_KEY, 'yoast-seo', DAY_IN_SECONDS );
		restore_current_blog();

		do_action( 'activated_plugin', 'wordpress-seo/wp-seo.php', $network_wide );

		$this->assertFalse( get_transient( SEO_Integration::CACHE_KEY ), 'The main site cache should be cleared.' );

		switch_to_blog( $second_blog_id );
		$second_site_cache = get_transient( SEO_Integration::CACHE_KEY );
		restore_current_blog();

		if ( $network_wide ) {
			$this->assertFalse( $second_site_cache, 'The other site cache should be cleared for a network-wide change.' );
		} else {
			$this->assertSame( 'yoast-seo', $second_site_cache, 'The other site cache should be untouched by a single-site change.' );
		}

		wp_delete_site( get_site( $second_blog_id ) );
	}

	/**
	 * Data provider for test_plugin_change_clears_cache_across_sites().
	 *
	 * @return array<string, array{0: bool}>
	 */
	public function data_network_flags(): array {
		return array(
			'network-wide' => array( true ),
			'single site'  => array( false ),
		);
	}
}
