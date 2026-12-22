<?php

namespace TKA\WPUtils\Features;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Declarative registry of built-in WordPress core features and filters that can be disabled.
 *
 * Serves as the single source of truth for defaults, sanitization, UI rendering, and hook execution.
 */
class CoreFeaturesRegistry {

	/**
	 * Return all toggle definitions keyed by option key.
	 *
	 * @return array<string, array{label: string, description: string, badge?: string, flush_rewrites?: bool}>
	 */
	public static function getDefinitions(): array {
		return [
			'disable_random_content' => [
				'label'          => __( 'Disable Random Content Redirects', 'tka-site-utilities' ),
				'description'    => __( 'Disables WordPress 7.2+ /random/ rewrite rules and random post redirect queries. Automatically flushes rewrite rules when toggled.', 'tka-site-utilities' ),
				'badge'          => 'WP 7.2+',
				'flush_rewrites' => true,
			],
			'disable_speculative_loading' => [
				'label'       => __( 'Disable Speculative Loading', 'tka-site-utilities' ),
				'description' => __( 'Disables WordPress core Speculation Rules API prefetch/prerender script.', 'tka-site-utilities' ),
				'badge'       => 'WP 6.8+',
			],
			'disable_core_sitemaps' => [
				'label'       => __( 'Disable Core XML Sitemaps', 'tka-site-utilities' ),
				'description' => __( 'Disables the built-in /wp-sitemap.xml index (recommended when an SEO plugin generates sitemaps).', 'tka-site-utilities' ),
			],
			'disable_rsd_link' => [
				'label'       => __( 'Remove RSD & WLW Manifest Links', 'tka-site-utilities' ),
				'description' => __( 'Removes legacy EditURI (RSD) and Windows Live Writer discovery tags from <head>.', 'tka-site-utilities' ),
			],
			'disable_shortlink' => [
				'label'       => __( 'Remove Shortlink Meta & HTTP Header', 'tka-site-utilities' ),
				'description' => __( 'Removes ?p=123 shortlink tags from <head> and Link: rel=shortlink HTTP headers.', 'tka-site-utilities' ),
			],
			'disable_rest_link_header' => [
				'label'       => __( 'Remove REST API Discovery Links', 'tka-site-utilities' ),
				'description' => __( 'Removes <link rel="https://api.w.org/"> from <head> and the Link HTTP header without disabling the REST API.', 'tka-site-utilities' ),
			],
			'disable_adjacent_posts_rel' => [
				'label'       => __( 'Remove Adjacent Post Rel Links', 'tka-site-utilities' ),
				'description' => __( 'Removes prev/next relational post links from <head>.', 'tka-site-utilities' ),
			],
			'disable_application_passwords' => [
				'label'       => __( 'Disable Application Passwords', 'tka-site-utilities' ),
				'description' => __( 'Disables WordPress Application Passwords for external REST API authentication.', 'tka-site-utilities' ),
			],
			'disable_self_pingbacks' => [
				'label'       => __( 'Disable Self-Pingbacks', 'tka-site-utilities' ),
				'description' => __( 'Prevents WordPress from sending pingbacks to your own site when linking to internal posts.', 'tka-site-utilities' ),
			],
			'disable_capital_p_dangit' => [
				'label'       => __( 'Disable "WordPress" Auto-Capitalization', 'tka-site-utilities' ),
				'description' => __( 'Stops the capital_P_dangit filter from silently rewriting "Wordpress" in titles, content, and comments.', 'tka-site-utilities' ),
			],
			'disable_big_image_threshold' => [
				'label'       => __( 'Disable Big Image Threshold (2560px)', 'tka-site-utilities' ),
				'description' => __( 'Prevents WordPress from automatically downscaling uploaded images larger than 2560px.', 'tka-site-utilities' ),
			],
			'disable_auto_sizes' => [
				'label'       => __( 'Disable Auto-Sizes on Lazy Images', 'tka-site-utilities' ),
				'description' => __( 'Stops WordPress 6.7+ from prepending sizes="auto," to lazy-loaded images so custom responsive sizes attributes are respected (prevents blurry object-fit: cover images on mobile).', 'tka-site-utilities' ),
				'badge'       => 'WP 6.7+',
			],
		];
	}

	/**
	 * Default option values (all 0 = keep WordPress default).
	 *
	 * @return array<string, int>
	 */
	public static function getDefaults(): array {
		$defaults = [];
		foreach ( array_keys( self::getDefinitions() ) as $key ) {
			$defaults[ $key ] = 0;
		}
		return $defaults;
	}

	/**
	 * Hook active core feature disablers based on saved options.
	 */
	public static function hookActive( array $options ): void {
		if ( ! empty( $options['disable_random_content'] ) ) {
			add_filter( 'wp_enable_random_content_redirect', '__return_false' );
		}
		if ( ! empty( $options['disable_speculative_loading'] ) ) {
			add_filter( 'wp_speculation_rules_configuration', '__return_null' );
		}
		if ( ! empty( $options['disable_core_sitemaps'] ) ) {
			add_filter( 'wp_sitemaps_enabled', '__return_false' );
		}
		if ( ! empty( $options['disable_rsd_link'] ) ) {
			remove_action( 'wp_head', 'rsd_link' );
			remove_action( 'wp_head', 'wlwmanifest_link' );
		}
		if ( ! empty( $options['disable_shortlink'] ) ) {
			remove_action( 'wp_head', 'wp_shortlink_wp_head', 10 );
			remove_action( 'template_redirect', 'wp_shortlink_header', 11 );
		}
		if ( ! empty( $options['disable_rest_link_header'] ) ) {
			remove_action( 'wp_head', 'rest_output_link_wp_head', 10 );
			remove_action( 'template_redirect', 'rest_output_link_header', 11 );
		}
		if ( ! empty( $options['disable_adjacent_posts_rel'] ) ) {
			remove_action( 'wp_head', 'adjacent_posts_rel_link_wp_head', 10 );
		}
		if ( ! empty( $options['disable_application_passwords'] ) ) {
			add_filter( 'wp_is_application_passwords_available', '__return_false' );
		}
		if ( ! empty( $options['disable_self_pingbacks'] ) ) {
			add_action( 'pre_ping', [ self::class, 'stripSelfPingbacks' ] );
		}
		if ( ! empty( $options['disable_capital_p_dangit'] ) ) {
			remove_filter( 'the_title', 'capital_P_dangit', 11 );
			remove_filter( 'the_content', 'capital_P_dangit', 11 );
			remove_filter( 'comment_text', 'capital_P_dangit', 31 );
		}
		if ( ! empty( $options['disable_big_image_threshold'] ) ) {
			add_filter( 'big_image_size_threshold', '__return_false' );
		}
		if ( ! empty( $options['disable_auto_sizes'] ) ) {
			add_filter( 'wp_img_tag_add_auto_sizes', '__return_false' );
		}

		// Flush rewrite rules on init after options update if flagged.
		if ( get_transient( 'tka_utils_flush_rewrites' ) ) {
			add_action( 'init', [ self::class, 'flushRewriteRulesOnce' ], 999 );
		}
	}

	/**
	 * Remove internal URLs from pingback targets.
	 *
	 * @param array<int, string> $links Pingback URLs passed by reference.
	 */
	public static function stripSelfPingbacks( array &$links ): void {
		$home = home_url();
		foreach ( $links as $key => $link ) {
			if ( str_starts_with( $link, $home ) ) {
				unset( $links[ $key ] );
			}
		}
	}

	/**
	 * Flush rewrite rules once after a rewrite-affecting toggle changes.
	 */
	public static function flushRewriteRulesOnce(): void {
		delete_transient( 'tka_utils_flush_rewrites' );
		flush_rewrite_rules();
	}
}
