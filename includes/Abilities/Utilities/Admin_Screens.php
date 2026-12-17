<?php
/**
 * The curated map of core admin screens behind the `ai/find-admin-screens` ability.
 *
 * @package WordPress\AI\Abilities\Utilities
 */

declare( strict_types=1 );

namespace WordPress\AI\Abilities\Utilities;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Supplies the core admin screens the `ai/find-admin-screens` ability searches.
 *
 * @internal This class should not be used outside the plugin and there is no guarantee of backwards compatibility.
 *
 * @since 1.6.0
 */
final class Admin_Screens {

	/**
	 * Splits a translated, comma-separated keyword string into a list.
	 *
	 * @since 1.6.0
	 *
	 * @param string $keywords The comma-separated keywords.
	 * @return list<string> The keywords.
	 */
	private static function keywords( string $keywords ): array {
		return array_values(
			array_filter(
				array_map( 'trim', explode( ',', $keywords ) ),
				static function ( string $keyword ): bool {
					return '' !== $keyword;
				}
			)
		);
	}

	/**
	 * Returns the curated map of core admin screens, before the `wpai_admin_screens` filter.
	 *
	 * Order breaks ties between equally good matches.
	 *
	 * @since 1.6.0
	 *
	 * @return list<array{title: string, section?: string, path: string, keywords: list<string>, capability: string}> The screens.
	 */
	public static function get_screens(): array {
		$settings   = __( 'Settings', 'ai' );
		$appearance = __( 'Appearance', 'ai' );
		$tools      = __( 'Tools', 'ai' );

		$screens = array(
			array(
				'title'      => __( 'Dashboard', 'ai' ),
				'path'       => 'index.php',
				/* translators: Comma-separated words people search with to find this admin screen. Use words in your language. */
				'keywords'   => self::keywords( _x( 'home, overview, at a glance, activity, welcome', 'admin screen search keywords', 'ai' ) ),
				'capability' => 'read',
			),
			array(
				'title'      => __( 'Updates', 'ai' ),
				'section'    => __( 'Dashboard', 'ai' ),
				'path'       => 'update-core.php',
				/* translators: Comma-separated words people search with to find this admin screen. Use words in your language. */
				'keywords'   => self::keywords( _x( 'update, upgrade, new version, wordpress version, auto updates', 'admin screen search keywords', 'ai' ) ),
				'capability' => 'update_core',
			),
			array(
				'title'      => __( 'Posts', 'ai' ),
				'path'       => 'edit.php',
				/* translators: Comma-separated words people search with to find this admin screen. Use words in your language. */
				'keywords'   => self::keywords( _x( 'all posts, blog posts, articles, drafts, published, scheduled, edit post, delete post, trash', 'admin screen search keywords', 'ai' ) ),
				'capability' => 'edit_posts',
			),
			array(
				'title'      => __( 'Add New Post', 'ai' ),
				'section'    => __( 'Posts', 'ai' ),
				'path'       => 'post-new.php',
				/* translators: Comma-separated words people search with to find this admin screen. Use words in your language. */
				'keywords'   => self::keywords( _x( 'new post, write, create post, blog post, article, publish', 'admin screen search keywords', 'ai' ) ),
				'capability' => 'edit_posts',
			),
			array(
				'title'      => __( 'Categories', 'ai' ),
				'section'    => __( 'Posts', 'ai' ),
				'path'       => 'edit-tags.php?taxonomy=category',
				/* translators: Comma-separated words people search with to find this admin screen. Use words in your language. */
				'keywords'   => self::keywords( _x( 'category, taxonomy, organize posts', 'admin screen search keywords', 'ai' ) ),
				'capability' => 'manage_categories',
			),
			array(
				'title'      => __( 'Tags', 'ai' ),
				'section'    => __( 'Posts', 'ai' ),
				'path'       => 'edit-tags.php?taxonomy=post_tag',
				/* translators: Comma-separated words people search with to find this admin screen. Use words in your language. */
				'keywords'   => self::keywords( _x( 'tag, taxonomy, post tags', 'admin screen search keywords', 'ai' ) ),
				'capability' => 'manage_categories',
			),
			array(
				'title'      => __( 'Media Library', 'ai' ),
				'section'    => __( 'Media', 'ai' ),
				'path'       => 'upload.php',
				/* translators: Comma-separated words people search with to find this admin screen. Use words in your language. */
				'keywords'   => self::keywords( _x( 'media, images, photos, files, uploads, video, audio, pdf, attachments', 'admin screen search keywords', 'ai' ) ),
				'capability' => 'upload_files',
			),
			array(
				'title'      => __( 'Pages', 'ai' ),
				'path'       => 'edit.php?post_type=page',
				/* translators: Comma-separated words people search with to find this admin screen. Use words in your language. */
				'keywords'   => self::keywords( _x( 'all pages, static pages, about page, contact page, edit page', 'admin screen search keywords', 'ai' ) ),
				'capability' => 'edit_pages',
			),
			array(
				'title'      => __( 'Add New Page', 'ai' ),
				'section'    => __( 'Pages', 'ai' ),
				'path'       => 'post-new.php?post_type=page',
				/* translators: Comma-separated words people search with to find this admin screen. Use words in your language. */
				'keywords'   => self::keywords( _x( 'new page, create page', 'admin screen search keywords', 'ai' ) ),
				'capability' => 'edit_pages',
			),
			array(
				'title'      => __( 'Comments', 'ai' ),
				'path'       => 'edit-comments.php',
				/* translators: Comma-separated words people search with to find this admin screen. Use words in your language. */
				'keywords'   => self::keywords( _x( 'approve, reply, pending, moderate, delete comment', 'admin screen search keywords', 'ai' ) ),
				'capability' => 'edit_posts',
			),
			array(
				'title'      => __( 'Themes', 'ai' ),
				'section'    => $appearance,
				'path'       => 'themes.php',
				/* translators: Comma-separated words people search with to find this admin screen. Use words in your language. */
				'keywords'   => self::keywords( _x( 'theme, appearance, look, design, switch theme, install theme, activate theme', 'admin screen search keywords', 'ai' ) ),
				'capability' => 'switch_themes',
			),
		);

		if ( wp_is_block_theme() ) {
			$screens[] = array(
				'title'      => __( 'Editor', 'ai' ),
				'section'    => $appearance,
				'path'       => 'site-editor.php',
				/* translators: Comma-separated words people search with to find this admin screen. Use words in your language. */
				'keywords'   => self::keywords( _x( 'site editor, full site editing, templates, template parts, header, footer, navigation, menus, styles, colors, fonts, typography, layout, patterns, design', 'admin screen search keywords', 'ai' ) ),
				'capability' => 'edit_theme_options',
			);
		} else {
			$screens[] = array(
				'title'      => __( 'Customize', 'ai' ),
				'section'    => $appearance,
				'path'       => 'customize.php',
				/* translators: Comma-separated words people search with to find this admin screen. Use words in your language. */
				'keywords'   => self::keywords( _x( 'customizer, header, footer, colors, background, logo, site icon, favicon, menus, widgets, additional css, design', 'admin screen search keywords', 'ai' ) ),
				'capability' => 'customize',
			);
		}

		$screens = array_merge(
			$screens,
			array(
				array(
					'title'      => __( 'Plugins', 'ai' ),
					'path'       => 'plugins.php',
					/* translators: Comma-separated words people search with to find this admin screen. Use words in your language. */
					'keywords'   => self::keywords( _x( 'plugin, extensions, addons, activate, deactivate, installed plugins', 'admin screen search keywords', 'ai' ) ),
					'capability' => 'activate_plugins',
				),
				array(
					'title'      => __( 'Add New Plugin', 'ai' ),
					'section'    => __( 'Plugins', 'ai' ),
					'path'       => 'plugin-install.php',
					/* translators: Comma-separated words people search with to find this admin screen. Use words in your language. */
					'keywords'   => self::keywords( _x( 'install plugin, new plugin, plugin directory, upload plugin', 'admin screen search keywords', 'ai' ) ),
					'capability' => 'install_plugins',
				),
				array(
					'title'      => __( 'Users', 'ai' ),
					'path'       => 'users.php',
					/* translators: Comma-separated words people search with to find this admin screen. Use words in your language. */
					'keywords'   => self::keywords( _x( 'all users, accounts, members, authors, editors, roles, delete user, people', 'admin screen search keywords', 'ai' ) ),
					'capability' => 'list_users',
				),
				array(
					'title'      => __( 'Add New User', 'ai' ),
					'section'    => __( 'Users', 'ai' ),
					'path'       => 'user-new.php',
					/* translators: Comma-separated words people search with to find this admin screen. Use words in your language. */
					'keywords'   => self::keywords( _x( 'new user, invite, create account, add author', 'admin screen search keywords', 'ai' ) ),
					'capability' => 'create_users',
				),
				array(
					'title'      => __( 'Profile', 'ai' ),
					'section'    => __( 'Users', 'ai' ),
					'path'       => 'profile.php',
					/* translators: Comma-separated words people search with to find this admin screen. Use words in your language. */
					'keywords'   => self::keywords( _x( 'my profile, my account, password, email address, display name, nickname, bio, application passwords, admin color scheme, toolbar', 'admin screen search keywords', 'ai' ) ),
					'capability' => 'read',
				),
				array(
					'title'      => __( 'Site Health', 'ai' ),
					'section'    => $tools,
					'path'       => 'site-health.php',
					/* translators: Comma-separated words people search with to find this admin screen. Use words in your language. */
					'keywords'   => self::keywords( _x( 'health check, status, diagnostics, debug, performance, security, php version, server info, problems', 'admin screen search keywords', 'ai' ) ),
					'capability' => 'view_site_health_checks',
				),
				array(
					'title'      => __( 'Export', 'ai' ),
					'section'    => $tools,
					'path'       => 'export.php',
					/* translators: Comma-separated words people search with to find this admin screen. Use words in your language. */
					'keywords'   => self::keywords( _x( 'backup content, download content, wxr, xml, migrate', 'admin screen search keywords', 'ai' ) ),
					'capability' => 'export',
				),
				array(
					'title'      => __( 'Import', 'ai' ),
					'section'    => $tools,
					'path'       => 'import.php',
					/* translators: Comma-separated words people search with to find this admin screen. Use words in your language. */
					'keywords'   => self::keywords( _x( 'importer, upload content, wxr, migrate, move from blogger, rss import', 'admin screen search keywords', 'ai' ) ),
					'capability' => 'import',
				),
				array(
					'title'      => __( 'Export Personal Data', 'ai' ),
					'section'    => $tools,
					'path'       => 'export-personal-data.php',
					/* translators: Comma-separated words people search with to find this admin screen. Use words in your language. */
					'keywords'   => self::keywords( _x( 'gdpr, privacy request, data request, personal data, user data', 'admin screen search keywords', 'ai' ) ),
					'capability' => 'export_others_personal_data',
				),
				array(
					'title'      => __( 'Erase Personal Data', 'ai' ),
					'section'    => $tools,
					'path'       => 'erase-personal-data.php',
					/* translators: Comma-separated words people search with to find this admin screen. Use words in your language. */
					'keywords'   => self::keywords( _x( 'gdpr, privacy request, delete personal data, right to be forgotten, erasure, user data', 'admin screen search keywords', 'ai' ) ),
					'capability' => 'erase_others_personal_data',
				),
				array(
					'title'      => __( 'General', 'ai' ),
					'section'    => $settings,
					'path'       => 'options-general.php',
					/* translators: Comma-separated words people search with to find this admin screen. Use words in your language. */
					'keywords'   => self::keywords( _x( 'site title, tagline, site name, timezone, time zone, language, locale, date format, time format, week starts on, admin email, site address, url, membership, registration, new user default role', 'admin screen search keywords', 'ai' ) ),
					'capability' => 'manage_options',
				),
				array(
					'title'      => __( 'Writing', 'ai' ),
					'section'    => $settings,
					'path'       => 'options-writing.php',
					/* translators: Comma-separated words people search with to find this admin screen. Use words in your language. */
					'keywords'   => self::keywords( _x( 'default post category, default post format, post via email, update services, ping, editor', 'admin screen search keywords', 'ai' ) ),
					'capability' => 'manage_options',
				),
				array(
					'title'      => __( 'Reading', 'ai' ),
					'section'    => $settings,
					'path'       => 'options-reading.php',
					/* translators: Comma-separated words people search with to find this admin screen. Use words in your language. */
					'keywords'   => self::keywords( _x( 'search engine visibility, discourage search engines, google, bing, indexing, noindex, hide, seo, homepage, home page, front page, posts page, blog page, posts per page, blog pages show at most, feed, rss, syndication', 'admin screen search keywords', 'ai' ) ),
					'capability' => 'manage_options',
				),
				array(
					'title'      => __( 'Discussion', 'ai' ),
					'section'    => $settings,
					'path'       => 'options-discussion.php',
					/* translators: Comma-separated words people search with to find this admin screen. Use words in your language. */
					'keywords'   => self::keywords( _x( 'comments, spam, stop, block, prevent, moderation, comment approval, blocklist, disallowed keys, pingbacks, trackbacks, avatars, gravatar, close comments, disable comments, notifications', 'admin screen search keywords', 'ai' ) ),
					'capability' => 'manage_options',
				),
				array(
					'title'      => __( 'Media', 'ai' ),
					'section'    => $settings,
					'path'       => 'options-media.php',
					/* translators: Comma-separated words people search with to find this admin screen. Use words in your language. */
					'keywords'   => self::keywords( _x( 'image sizes, thumbnail size, medium size, large size, crop, uploads folder, organize uploads', 'admin screen search keywords', 'ai' ) ),
					'capability' => 'manage_options',
				),
				array(
					'title'      => __( 'Permalinks', 'ai' ),
					'section'    => $settings,
					'path'       => 'options-permalink.php',
					/* translators: Comma-separated words people search with to find this admin screen. Use words in your language. */
					'keywords'   => self::keywords( _x( 'url structure, pretty urls, slugs, links, category base, tag base, 404', 'admin screen search keywords', 'ai' ) ),
					'capability' => 'manage_options',
				),
				array(
					'title'      => __( 'Privacy', 'ai' ),
					'section'    => $settings,
					'path'       => 'options-privacy.php',
					/* translators: Comma-separated words people search with to find this admin screen. Use words in your language. */
					'keywords'   => self::keywords( _x( 'privacy policy, policy page, gdpr, cookies', 'admin screen search keywords', 'ai' ) ),
					'capability' => 'manage_privacy_options',
				),
			)
		);

		return $screens;
	}
}
