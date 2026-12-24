<?php

namespace TKA\WPUtils\Features;

/**
 * Handles cross-document view transitions for page transitions.
 */
class PageTransitions {

	/**
	 * Active option settings array.
	 */
	private array $options;

	/**
	 * Constructor.
	 */
	public function __construct( array $options ) {
		$this->options = $options;
	}

	/**
	 * Hook actions into WordPress.
	 */
	public function hook(): void {
		add_action( 'wp_head', [ $this, 'renderGenerator' ] );
		add_action( 'after_setup_theme', [ $this, 'polyfillThemeSupport' ], PHP_INT_MAX );
		add_action( 'init', [ $this, 'sanitizeViewTransitionsThemeSupport' ], 1 );
		add_action( 'wp_enqueue_scripts', [ $this, 'loadViewTransitions' ] );
		add_action( 'admin_head', [ $this, 'printViewTransitionsAdminStyle' ] );
		add_action( 'update_option_tka_site_utilities_options', [ $this, 'clearCachedStylesheet' ], 10, 0 );
	}

	/**
	 * Render metadata generator tag.
	 */
	public function renderGenerator(): void {
		echo '<meta name="generator" content="tka-site-utilities-page-transitions ' . esc_attr( TKA_SITE_UTILITIES_VERSION ) . '">' . "\n";
	}

	/**
	 * Polyfills theme support for 'view-transitions'.
	 */
	public function polyfillThemeSupport(): void {
		global $tka_has_theme_support_with_args, $_wp_theme_features;

		if ( current_theme_supports( 'view-transitions' ) ) {
			if ( isset( $_wp_theme_features['view-transitions'] ) && true !== $_wp_theme_features['view-transitions'] ) {
				$tka_has_theme_support_with_args = true;
			}
			return;
		}

		add_theme_support( 'view-transitions' );
	}

	/**
	 * Sanitizes theme support arguments for 'view-transitions' feature.
	 */
	public function sanitizeViewTransitionsThemeSupport(): void {
		global $_wp_theme_features;

		if ( ! isset( $_wp_theme_features['view-transitions'] ) ) {
			return;
		}

		$args = $_wp_theme_features['view-transitions'];

		$defaults = [
			'post-selector'              => '.wp-block-post.post, article.post, body.single main',
			'global-transition-names'    => [
				'body > header, #app > header, header.banner, header.site-header, #masthead' => 'header',
				'main'   => 'main',
			],
			'post-transition-names'      => [
				'.wp-block-post-title, .entry-title'     => 'post-title',
				'.wp-post-image'                         => 'post-thumbnail',
				'.wp-block-post-content, .entry-content' => 'post-content',
			],
			'default-animation'          => 'fade',
			'default-animation-duration' => 400,
		];

		if ( true === $args ) {
			$args = $defaults;
		} else {
			if ( count( $args ) === 1 && isset( $args[0] ) && is_array( $args[0] ) ) {
				$args = $args[0];
			}
			$args = wp_parse_args( $args, $defaults );

			if ( ! is_array( $args['global-transition-names'] ) ) {
				$args['global-transition-names'] = [];
			}
			if ( ! is_array( $args['post-transition-names'] ) ) {
				$args['post-transition-names'] = [];
			}
		}

		// Apply our settings options over the theme support arguments if override is enabled.
		if ( ! empty( $this->options['page_transitions_override_theme'] ) ) {
			$args['default-animation']          = $this->options['page_transitions_default_animation'] ?? 'fade';
			$args['default-animation-duration'] = absint( $this->options['page_transitions_default_animation_duration'] ?? 400 );

			$selector_map = [
				'page_transitions_header_selector' => 'header',
				'page_transitions_main_selector'   => 'main',
			];
			foreach ( $selector_map as $opt_key => $target_name ) {
				if ( ! empty( $this->options[ $opt_key ] ) ) {
					$existing_key = array_search( $target_name, $args['global-transition-names'], true );
					if ( false !== $existing_key ) {
						unset( $args['global-transition-names'][ $existing_key ] );
					}
					$raw_sel = $this->options[ $opt_key ];
					if ( 'header' === trim( $raw_sel ) ) {
						$raw_sel = 'body > header, #app > header, header.banner, header.site-header, #masthead';
					} elseif ( 'main' === trim( $raw_sel ) ) {
						$raw_sel = 'body > main, #app > main, #main, main.main';
					}
					$args['global-transition-names'][ $raw_sel ] = $target_name;
				}
			}

			$post_selector_map = [
				'page_transitions_post_title_selector'     => 'post-title',
				'page_transitions_post_thumbnail_selector' => 'post-thumbnail',
				'page_transitions_post_content_selector'   => 'post-content',
			];
			foreach ( $post_selector_map as $opt_key => $target_name ) {
				if ( ! empty( $this->options[ $opt_key ] ) ) {
					$existing_key = array_search( $target_name, $args['post-transition-names'], true );
					if ( false !== $existing_key ) {
						unset( $args['post-transition-names'][ $existing_key ] );
					}
					$args['post-transition-names'][ $this->options[ $opt_key ] ] = $target_name;
				}
			}
		}

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$_wp_theme_features['view-transitions'] = $args;
	}

	/**
	 * Enqueue and register view transitions configurations on front-end.
	 */
	public function loadViewTransitions(): void {
		if ( ! current_theme_supports( 'view-transitions' ) ) {
			return;
		}

		$theme_support = get_theme_support( 'view-transitions' );

		// Enqueue generated transition stylesheet (includes @view-transition { navigation: auto; })
		$css      = $this->buildTransitionStyles( true );
		$css_file = $this->writeCachedStylesheet( $css );
		if ( null !== $css_file ) {
			wp_enqueue_style( 'tka-page-transitions', $css_file['url'], [], null );
		} else {
			add_action(
				'wp_head',
				static function () use ( $css ): void {
					// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
					echo '<style id="tka-page-transitions-css">' . $css . '</style>' . "\n";
				}
			);
		}

		$default_animation = $this->options['page_transitions_default_animation'] ?? 'fade';

		$registry = new PageTransitionAnimationRegistry();
		$this->registerViewTransitionAnimations( $registry );

		$animations_config = [];
		$animations_config['fade'] = [
			'useGlobalTransitionNames' => $registry->useAnimationGlobalTransitionNames( 'fade' ),
			'usePostTransitionNames'   => $registry->useAnimationPostTransitionNames( 'fade' ),
		];

		$variants = [
			'slide', 'slide-from-right', 'slide-from-left', 'slide-from-bottom', 'slide-from-top',
			'swipe', 'swipe-from-right', 'swipe-from-left', 'swipe-from-bottom', 'swipe-from-top',
			'wipe', 'wipe-from-right', 'wipe-from-left', 'wipe-from-bottom', 'wipe-from-top'
		];
		foreach ( $variants as $variant ) {
			$animations_config[ $variant ] = [
				'useGlobalTransitionNames' => $registry->useAnimationGlobalTransitionNames( $variant ),
				'usePostTransitionNames'   => $registry->useAnimationPostTransitionNames( $variant ),
			];
		}

		// Format rules list for frontend matching
		$client_rules = [];
		$rules = $this->options['page_transitions_rules'] ?? [];
		if ( is_array( $rules ) ) {
			foreach ( $rules as $rule ) {
				if ( empty( $rule['animation'] ) ) {
					continue;
				}
				$client_rules[] = [
					'from_type'    => sanitize_key( $rule['from_type'] ?? 'any' ),
					'from_url'     => sanitize_text_field( $rule['from_url'] ?? '' ),
					'to_type'      => sanitize_key( $rule['to_type'] ?? 'any' ),
					'to_url'       => sanitize_text_field( $rule['to_url'] ?? '' ),
					'animation'    => sanitize_key( $rule['animation'] ),
					'custom_class' => sanitize_html_class( $rule['custom_class'] ?? '' ),
				];
			}
		}

		$config = [
			'postSelector'          => $theme_support['post-selector'] ?? '',
			'globalTransitionNames' => $theme_support['global-transition-names'] ?? [],
			'postTransitionNames'   => $theme_support['post-transition-names'] ?? [],
			'defaultAnimation'      => $default_animation,
			'animations'            => $animations_config,
			'rules'                 => $client_rules,
		];

		// Enqueue external cached script in <head> so pagereveal can be intercepted without inlining JS every request
		$js_path = TKA_SITE_UTILITIES_PATH . 'admin/js/page-transitions.js';
		if ( ! file_exists( $js_path ) ) {
			return;
		}
		$js_url = TKA_SITE_UTILITIES_URL . 'admin/js/page-transitions.js';
		$js_ver = (string) filemtime( $js_path );

		$init_script = sprintf(
			'window.tkaInitPageTransitions&&window.tkaInitPageTransitions(%s);',
			wp_json_encode( $config, JSON_FORCE_OBJECT | JSON_HEX_TAG | JSON_UNESCAPED_SLASHES )
		);

		wp_enqueue_script( 'tka-view-transitions', $js_url, [], $js_ver, false );
		wp_add_inline_script( 'tka-view-transitions', $init_script, 'after' );
	}

	/**
	 * Build minified CSS containing only active transition animations and keyframes.
	 */
	private function buildTransitionStyles( bool $include_navigation_rule = true ): string {
		$registry = new PageTransitionAnimationRegistry();
		$this->registerViewTransitionAnimations( $registry );

		$supported_animations = [
			'slide', 'slide-from-right', 'slide-from-left', 'slide-from-bottom', 'slide-from-top',
			'swipe', 'swipe-from-right', 'swipe-from-left', 'swipe-from-bottom', 'swipe-from-top',
			'wipe', 'wipe-from-right', 'wipe-from-bottom', 'wipe-from-left', 'wipe-from-top',
		];

		$active_animations = [];
		$default_animation = sanitize_key( (string) ( $this->options['page_transitions_default_animation'] ?? 'fade' ) );
		if ( $default_animation !== '' ) {
			$active_animations[ $default_animation ] = true;
		}
		$rules = $this->options['page_transitions_rules'] ?? [];
		if ( is_array( $rules ) ) {
			foreach ( $rules as $rule ) {
				if ( ! empty( $rule['animation'] ) ) {
					$active_animations[ sanitize_key( (string) $rule['animation'] ) ] = true;
				}
			}
		}

		$animations = array_values( array_filter(
			$supported_animations,
			static fn( string $anim ): bool => isset( $active_animations[ $anim ] )
		) );

		$duration = absint( $this->options['page_transitions_default_animation_duration'] ?? 400 );
		$css      = $include_navigation_rule ? '@view-transition{navigation:auto}' : '';

		// Collect active wipe keyframe names so unused directional @keyframes can be stripped
		$active_wipe_keyframes = [];
		foreach ( $animations as $anim ) {
			if ( 'wipe' === $anim ) {
				$active_wipe_keyframes['tka-view-transition-wipe-from-top'] = true;
			} elseif ( str_starts_with( $anim, 'wipe-from-' ) ) {
				$active_wipe_keyframes[ 'tka-view-transition-' . $anim ] = true;
			}
		}

		$seen_properties = [];
		$seen_keyframes  = [];

		foreach ( $animations as $anim ) {
			$anim_css = $registry->getAnimationStylesheet( $anim );
			if ( empty( $anim_css ) ) {
				continue;
			}

			// Strip unused wipe directional @keyframes using proper brace-depth parsing
			if ( str_starts_with( $anim, 'wipe' ) ) {
				$anim_css = $this->filterAtRuleBlocks(
					$anim_css,
					'@keyframes',
					static function ( string $header ) use ( $active_wipe_keyframes ): bool {
						if ( preg_match( '/@keyframes\s+(tka-view-transition-wipe-from-[a-z]+)/', $header, $m ) ) {
							return isset( $active_wipe_keyframes[ $m[1] ] );
						}
						return true;
					}
				);
			}

			// Deduplicate @property and @keyframes across multiple configured animations
			$anim_css = $this->filterAtRuleBlocks(
				$anim_css,
				'@property',
				static function ( string $header ) use ( &$seen_properties ): bool {
					if ( preg_match( '/@property\s+(--[a-zA-Z0-9_-]+)/', $header, $m ) ) {
						if ( isset( $seen_properties[ $m[1] ] ) ) {
							return false;
						}
						$seen_properties[ $m[1] ] = true;
					}
					return true;
				}
			);
			$anim_css = $this->filterAtRuleBlocks(
				$anim_css,
				'@keyframes',
				static function ( string $header ) use ( &$seen_keyframes ): bool {
					if ( preg_match( '/@keyframes\s+([a-zA-Z0-9_-]+)/', $header, $m ) ) {
						if ( isset( $seen_keyframes[ $m[1] ] ) ) {
							return false;
						}
						$seen_keyframes[ $m[1] ] = true;
					}
					return true;
				}
			);

			$anim_css = $this->injectAnimationDuration( $anim_css, $duration );
			$css     .= $this->scopeStylesheet( $anim_css, 'tka-transition-' . $anim );
		}

		if ( isset( $active_animations['fade'] ) ) {
			$fade_seconds = $duration / 1000;
			$css         .= "html.tka-transition-fade::view-transition-group(*){animation-duration:{$fade_seconds}s}";
		}

		// Keep header persistent and static across all page loads
		$header_selector = ! empty( $this->options['page_transitions_header_selector'] ) ? $this->options['page_transitions_header_selector'] : 'header';
		if ( 'header' === trim( $header_selector ) ) {
			$header_selector = 'body > header, #app > header, header.banner, header.site-header, #masthead';
		}
		$css .= "{$header_selector}{view-transition-name:header}";
		$css .= 'main header,section header,article header,[class*="block-"] header,header header{view-transition-name:none !important}';
		$css .= '::view-transition-old(header),::view-transition-new(header){animation:none;mix-blend-mode:normal}';

		if ( ! empty( $this->options['page_transitions_custom_css'] ) ) {
			$css .= "\n" . $this->options['page_transitions_custom_css'];
		}

		return $this->minifyCss( $css );
	}

	/**
	 * Safely filter top-level CSS at-rule blocks (e.g. @keyframes, @property) using brace depth.
	 *
	 * @param callable(string):bool $keep Callback receiving the at-rule header before '{'.
	 */
	private function filterAtRuleBlocks( string $css, string $at_rule, callable $keep ): string {
		$len    = strlen( $css );
		$out    = '';
		$offset = 0;

		while ( $offset < $len ) {
			$pos = strpos( $css, $at_rule, $offset );
			if ( false === $pos ) {
				$out .= substr( $css, $offset );
				break;
			}

			$brace = strpos( $css, '{', $pos );
			if ( false === $brace ) {
				$out .= substr( $css, $offset );
				break;
			}

			$out   .= substr( $css, $offset, $pos - $offset );
			$header = trim( substr( $css, $pos, $brace - $pos ) );

			$depth = 0;
			$end   = $brace;
			for ( $i = $brace; $i < $len; $i++ ) {
				if ( '{' === $css[ $i ] ) {
					$depth++;
				} elseif ( '}' === $css[ $i ] ) {
					$depth--;
					if ( 0 === $depth ) {
						$end = $i;
						break;
					}
				}
			}

			$block = substr( $css, $pos, ( $end - $pos ) + 1 );
			if ( $keep( $header ) ) {
				$out .= $block;
			}

			$offset = $end + 1;
		}

		return $out;
	}

	/**
	 * Minify CSS safely without touching string contents.
	 */
	private function minifyCss( string $css ): string {
		$css = (string) preg_replace( '#/\*.*?\*/#s', '', $css );
		$css = (string) preg_replace( '/\s+/', ' ', $css );
		$css = (string) preg_replace( '/\s*([{}:;,>+~])\s*/', '$1', $css );
		$css = str_replace( ';}', '}', $css );
		return trim( $css );
	}

	/**
	 * Write generated transition CSS to a content-hashed file in uploads for immutable caching.
	 *
	 * @return array{path:string,url:string}|null
	 */
	private function writeCachedStylesheet( string $css ): ?array {
		$upload_dir = wp_upload_dir();
		if ( ! empty( $upload_dir['error'] ) || empty( $upload_dir['basedir'] ) || empty( $upload_dir['baseurl'] ) ) {
			return null;
		}

		$cache_dir = trailingslashit( $upload_dir['basedir'] ) . 'tka-site-utilities';
		$cache_url = trailingslashit( $upload_dir['baseurl'] ) . 'tka-site-utilities';

		if ( ! is_dir( $cache_dir ) && ! wp_mkdir_p( $cache_dir ) ) {
			return null;
		}
		if ( ! wp_is_writable( $cache_dir ) ) {
			return null;
		}

		$hash     = substr( md5( $css ), 0, 12 );
		$filename = "page-transitions-{$hash}.css";
		$path     = trailingslashit( $cache_dir ) . $filename;
		$url      = trailingslashit( $cache_url ) . $filename;

		if ( ! file_exists( $path ) ) {
			// Remove stale hash files so only the active stylesheet remains on disk
			$old_files = glob( trailingslashit( $cache_dir ) . 'page-transitions-*.css' );
			if ( is_array( $old_files ) ) {
				foreach ( $old_files as $old_file ) {
					@unlink( $old_file );
				}
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			if ( false === @file_put_contents( $path, $css ) ) {
				return null;
			}
		}

		return [
			'path' => $path,
			'url'  => $url,
		];
	}

	/**
	 * Remove cached transition stylesheets whenever plugin options are updated.
	 */
	public function clearCachedStylesheet(): void {
		$upload_dir = wp_upload_dir();
		if ( empty( $upload_dir['basedir'] ) ) {
			return;
		}
		$cache_dir = trailingslashit( $upload_dir['basedir'] ) . 'tka-site-utilities';
		$old_files = glob( trailingslashit( $cache_dir ) . 'page-transitions-*.css' );
		if ( is_array( $old_files ) ) {
			foreach ( $old_files as $old_file ) {
				@unlink( $old_file );
			}
		}
	}

	/**
	 * Print page transitions styles inline (kept for backwards compatibility / admin).
	 */
	public function printTransitionStyles(): void {
		if ( ! is_admin() && ! current_theme_supports( 'view-transitions' ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '<style id="tka-page-transitions-css">' . $this->buildTransitionStyles( false ) . '</style>' . "\n";
	}

	/**
	 * Output custom view transition styles for WP Admin.
	 */
	public function printViewTransitionsAdminStyle(): void {
		if ( empty( $this->options['page_transitions_enable_admin'] ) ) {
			return;
		}
		
		// In admin area, print transition styles
		$this->printTransitionStyles();
		?>
		<style>
			@view-transition { navigation: auto; }
			#adminmenu > .menu-top { view-transition-name: attr(id type(<custom-ident>), none); }
		</style>
		<?php
	}

	/**
	 * Register built-in transitions in the registry.
	 */
	private function registerViewTransitionAnimations( PageTransitionAnimationRegistry $animation_registry ): void {
		$is_specific_target_name = static function ( string $alias, array $args ): bool {
			return '*' === $args['target-name'] ? false : true;
		};

		$get_hv_offsets_based_on_alias = static function ( string $alias ): array {
			if ( str_ends_with( $alias, 'left' ) ) {
				return [ -1, 0 ];
			}
			if ( str_ends_with( $alias, 'top' ) ) {
				return [ 0, -1 ];
			}
			if ( str_ends_with( $alias, 'bottom' ) ) {
				return [ 0, 1 ];
			}
			if ( str_ends_with( $alias, 'right' ) ) {
				return [ 1, 0 ];
			}
			return [ null, null ];
		};

		$animation_registry->registerAnimation(
			'fade',
			[
				'use_stylesheet'              => false,
				'use_global_transition_names' => true,
				'use_post_transition_names'   => true,
			]
		);
		$animation_registry->registerAnimation(
			'slide',
			[
				'aliases'                     => [
					'slide-from-right',
					'slide-from-bottom',
					'slide-from-left',
					'slide-from-top',
				],
				'use_stylesheet'              => true,
				'use_global_transition_names' => $is_specific_target_name,
				'use_post_transition_names'   => $is_specific_target_name,
				'get_stylesheet_callback'     => static function ( string $css, string $alias, array $args ) use ( $get_hv_offsets_based_on_alias ) {
					list( $horizontal_offset, $vertical_offset ) = $get_hv_offsets_based_on_alias( $alias );
					if ( null !== $horizontal_offset && null !== $vertical_offset ) {
						$args['horizontal-offset'] = $horizontal_offset;
						$args['vertical-offset']   = $vertical_offset;
					}

					$css .= sprintf(
						'::view-transition-old(*), ::view-transition-new(*) { --tka-vt-view-transition-animation-slide-horizontal-offset: %d; --tka-vt-view-transition-animation-slide-vertical-offset: %d; }',
						$args['horizontal-offset'],
						$args['vertical-offset']
					);

					if ( '*' !== $args['target-name'] ) {
						$css = str_replace( '(*)', "({$args['target-name']})", $css );
					}

					return $css;
				},
			],
			[
				'horizontal-offset' => 1,
				'vertical-offset'   => 0,
				'target-name'       => 'root',
			]
		);
		$animation_registry->registerAnimation(
			'swipe',
			[
				'aliases'                     => [
					'swipe-from-right',
					'swipe-from-bottom',
					'swipe-from-left',
					'swipe-from-top',
				],
				'use_stylesheet'              => true,
				'use_global_transition_names' => $is_specific_target_name,
				'use_post_transition_names'   => $is_specific_target_name,
				'get_stylesheet_callback'     => static function ( string $css, string $alias, array $args ) use ( $get_hv_offsets_based_on_alias ) {
					list( $horizontal_offset, $vertical_offset ) = $get_hv_offsets_based_on_alias( $alias );
					if ( null !== $horizontal_offset && null !== $vertical_offset ) {
						$args['horizontal-offset'] = $horizontal_offset;
						$args['vertical-offset']   = $vertical_offset;
					}

					$css .= sprintf(
						'::view-transition-old(*), ::view-transition-new(*) { --tka-vt-view-transition-animation-swipe-horizontal-offset: %d; --tka-vt-view-transition-animation-swipe-vertical-offset: %d; }',
						$args['horizontal-offset'],
						$args['vertical-offset']
					);

					if ( '*' !== $args['target-name'] ) {
						$css = str_replace( '(*)', "({$args['target-name']})", $css );
					}

					return $css;
				},
			],
			[
				'horizontal-offset' => 1,
				'vertical-offset'   => 0,
				'target-name'       => 'root',
			]
		);
		$animation_registry->registerAnimation(
			'wipe',
			[
				'aliases'                     => [
					'wipe-from-right',
					'wipe-from-bottom',
					'wipe-from-left',
					'wipe-from-top',
				],
				'use_stylesheet'              => true,
				'use_global_transition_names' => false,
				'use_post_transition_names'   => true,
				'get_stylesheet_callback'     => static function ( string $css, string $alias, array $args ) {
					$keyframe_name = ( ! empty( $alias ) && 'wipe' !== $alias ) ? 'tka-view-transition-' . $alias : 'tka-view-transition-wipe-from-top';
					if ( str_contains( $css, 'animation-name: tka-view-transition-wipe-from-top;' ) ) {
						$css = str_replace( 'animation-name: tka-view-transition-wipe-from-top;', "animation-name: {$keyframe_name};", $css );
					} else {
						$css .= sprintf( '::view-transition-new(root) { animation-name: %s; }', $keyframe_name );
					}

					return $css;
				},
			]
		);
	}

	/**
	 * Prepend selector rules with transition classes for scoping.
	 */
	private function scopeStylesheet( string $css, string $class_name ): string {
		return str_replace( '::view-transition-', "html.{$class_name}::view-transition-", $css );
	}

	/**
	 * Injects animation duration to keyframe styles.
	 */
	private function injectAnimationDuration( string $css, int $animation_duration ): string {
		$seconds = $animation_duration / 1000;
		$css .= sprintf(
			'::view-transition-group(*) { --tka-vt-view-transition-animation-duration: %ss; }',
			$seconds
		);
		return $css;
	}
}
