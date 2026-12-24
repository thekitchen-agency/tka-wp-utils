# Changelog

All notable changes to the **TKA Site Utilities** WordPress plugin will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [1.24.1] - 2026-12-24

### Performance & Improved
- **Cached External Page Transitions CSS & JS (`includes/Features/PageTransitions.php`)**:
  - Generates a minified, content-hashed external stylesheet (`uploads/tka-site-utilities/page-transitions-<hash>.css`) containing `@view-transition { navigation: auto; }` and only active animations/direction `@keyframes` (deduplicating `@property` / `@keyframes`, replacing `wipe` `animation-name` in place instead of overriding, and fixing shorthand alias scoping for `slide`/`swipe`/`wipe`).
  - Automatically cleans up stale hash files on options save and gracefully falls back to inline `<style>` only if the uploads directory is not writable.
  - Enqueues `admin/js/page-transitions.js` as a cacheable external script with only the tiny `tkaInitPageTransitions({...})` JSON config inline.

## [1.24.0] - 2026-12-24

### Added
- **Redirect HTTP Status Codes (`includes/Features/RedirectManager.php`, `includes/Admin/Settings.php`)**:
  - Added per-rule HTTP status code support (`301`, `302`, `307`, `308`, defaulting to `301` for full backwards compatibility) in the URL Redirects manager and request handler.

### Performance & Fixed
- **Active-Only Page Transitions CSS (`includes/Features/PageTransitions.php`)**:
  - Emits inline `@keyframes` and scoped rules only for animations actively configured via `page_transitions_default_animation` and `page_transitions_rules` (plus `fade` only when used), cutting inline `<style id="tka-page-transitions-css">` from ~20 KB to ~1 KB on typical sites.
- **WebP Responsive `srcset` Guard (`includes/Features/ImageOptimizer.php`)**:
  - Added `wp_calculate_image_srcset_meta` guard so attachments whose `_wp_attached_file` was converted to `.webp` while `_wp_attachment_metadata` still references `.jpg`/`.png` continue to output valid responsive WebP `srcset` candidates.

## [1.23.1] - 2026-12-23

### Changed
- Added `composer.json` for TKA Satis Composer registry distribution.

## [1.23.0] - 2026-12-22

### Added
- **Disable Auto-Sizes on Lazy Images (`WP 6.7+`)** (`includes/Features/CoreFeaturesRegistry.php`):
  - Added a toggle under **Frontend Optimization → WordPress Core Defaults & Bloat** (`disable_auto_sizes`) hooking `wp_img_tag_add_auto_sizes` to `__return_false`.
  - Prevents WordPress 6.7+ from prepending `sizes="auto,"` to lazy-loaded images so explicit responsive `sizes` attributes (such as `object-fit: cover` full-bleed heroes and teasers on mobile) are respected cleanly.

## [1.22.0] - 2026-12-12

### Added
- **WordPress Core Defaults & Bloat Registry (`includes/Features/CoreFeaturesRegistry.php`, `includes/Features/VariousCleaner.php`, `includes/Admin/Settings.php`)**:
  - Added a declarative registry of built-in WordPress features and head/header outputs under **Frontend Optimization → WordPress Core Defaults & Bloat**:
    - **Disable Random Content Redirects (`WP 7.2+`)**: Disables `/random/` rewrite rules and random post redirect queries via `wp_enable_random_content_redirect`, with automatic one-time `flush_rewrite_rules()` on toggle.
    - **Disable Speculative Loading (`WP 6.8+`)**: Disables core Speculation Rules API prefetch/prerender via `wp_speculation_rules_configuration`.
    - **Disable Core XML Sitemaps**: Disables `/wp-sitemap.xml` via `wp_sitemaps_enabled`.
    - **Head & HTTP Header Cleanup**: Individual toggles to remove RSD & WLW Manifest links, Shortlink meta + `Link` HTTP header, REST API discovery links + `Link` HTTP header, and adjacent post `prev`/`next` rel links.
    - **Behavior & Media Toggles**: Disable Application Passwords (`wp_is_application_passwords_available`), Self-Pingbacks (`pre_ping`), `capital_P_dangit` auto-capitalization, and the 2560px Big Image Size Threshold (`big_image_size_threshold`).

## [1.21.0] - 2026-11-25

### Added
- **Gutenberg Block, Embed & Design System Curation (`includes/Features/GutenbergManager.php`, `includes/Admin/Settings.php`)**:
  - Added a dedicated **Gutenberg Curation** settings tab that automatically appears when Gutenberg is active (hidden when Classic Editor is enabled or Gutenberg is set to *Disable Completely*).
  - **Granular Block & Embed Allowlist**: Categorized block selector across 7 groups (*Text & Editorial*, *Media*, *Design & Layout*, *Embeds (Fine-Grained)*, *Custom & Plugin Blocks*, *Widgets & Advanced*, *Theme & FSE*) with live search, category select-all/none toggles, and 1-click presets (*Recommended*, *Minimal*).
  - **Fine-Grained oEmbed Provider Curation**: Control 35 individual embed providers (YouTube, Vimeo, Spotify, SoundCloud, Twitter/X, Bluesky, TikTok, etc.) both on the PHP `oembed_providers` backend and via live client-side `core/embed` block variation filtering, with an *Administrator Bypass* option.
  - **Editor Library & Pattern Controls**: Individual toggles to disable core/theme block patterns, WordPress.org remote pattern directory, Block Directory plugin search, and Openverse media library, plus a defensive `UploadProgressSnackbar` `getFailureCount` private-API safeguard.
  - **Design System & `theme.json` Guardrails**: Lock custom color/gradient pickers, enforce a configurable Brand Color Palette (with interactive swatch repeater and `tka_site_utilities_gutenberg_color_palette` filter), lock custom font sizes with an explicit `H1–H6` scale (`tka_site_utilities_gutenberg_typography` filter), lock custom spacing/borders, clean unsupported core block styles, and optionally register a `Lead Paragraph` (`is-style-lead`) style.

## [1.20.3] - 2026-11-25

### Fixed
- **Admin Script Cache Busting (`disable_version_strings`)**:
  - Prevented `VariousCleaner::removeVersionQuery()` from stripping `?ver=` cache-busting query strings inside `is_admin()`, which had caused browsers to serve the cached `1.20.0` `focal-point.js` file (where preset buttons worked but drag-and-drop failed to trigger save).
  - Appended `?v=<filemtime>` to `focal-point.js` script URL to force immediate browser cache invalidation.

## [1.20.2] - 2026-11-25

### Fixed
- **Media Focal Point Selector Direct AJAX Save & Backbone Cache Sync**:
  - Added dedicated `wp_ajax_tka_save_focal_point` AJAX endpoint so focal point coordinates save directly to `wp_postmeta` on pointer release without depending on Backbone's hidden-input form serialization.
  - Synced updated `compat.item` HTML and `focal_point` attributes directly onto `wp.media.model.Attachments.all` models and added a `MutationObserver` session cache so switching between images in the Media Modal never resets the reticle back to `50%, 50%`.

## [1.20.1] - 2026-11-25

### Fixed
- **Media Focal Point Selector Persistence**:
  - Fixed an issue where clicking or dragging the focal point reticle updated input values on `mousedown`/`mousemove` with `triggerChange = false`, preventing the `change` event (and WordPress Backbone `AttachmentCompat` AJAX save) from firing on `mouseup`/`touchend`.
  - Added `jQuery(inputX).trigger('change')` support for reliable Backbone delegation in the WordPress Media Modal and `filemtime` cache-busting on `focal-point.js`.

## [1.20.0] - 2026-10-23

### Added
- **User-Specific Menu Organizer Views**:
  - Assign tailored admin menu visibility, item ordering, and page permissions per specific user or role.
  - Dedicated view selector tabs, user/role assignment dropdowns, and instant layout switching.
- **Strict Direct URL Access Enforcement**:
  - Optionally block direct URL/query access to administrative screens matching hidden menu items, with automatic safe fallback redirect for `index.php` and whitelist exemption for superadmins/installers.

### Enhanced
- **Menu Organizer Drag-and-Drop UX**:
  - Redesigned compact menu pills to make dragging and moving items over long lists faster and more comfortable.
  - Automatically sort disabled/hidden menu items to the bottom of the list upon saving.

## [1.19.2] - 2026-10-19

### Fixed
- **Page Transitions**:
  - Fixed wipe, swipe, and slide CSS animations and selector scoping for View Transitions API.
  - Bumped version declaration across plugin files to `1.19.2`.

## [1.19.0] - 2026-10-08

### Added
- **.env License Key Validation**:
  - Automatically detect and extract license keys configured via `.env` file or environment variables (`TKA_SITE_UTILITIES_LICENSE_KEY`, `TKA_LICENSE_KEY`).
  - Validate `.env` license keys against the licensing server, ensuring proper seat activation and status tracking.
  - License management screen detects environment-configured keys, displays real-time server validation status, makes the input field read-only, and provides a "Re-validate .env License" action.
- **License Server Domain Whitelist Support**:
  - Support automatic activation and feature unlocking when the hosted domain is on the license server's whitelist, even without a license key.
  - Added "Check Whitelist Status" button and prominent whitelist status indicators in the admin panel.

### Enhanced
- **Plugin Updater & WordPress Core Compatibility**:
  - Enhanced `check_update` payload to include complete WordPress update metadata (`id`, `slug`, `plugin`, `new_version`, `package`, `url`, `requires`, `tested`, `requires_php`).
  - Added support for `$transient->no_update` to inform WordPress core when the plugin is up-to-date.
  - Set `$res->download_link` and `$res->trunk` on `plugins_api` response so the "Install Update Now" action inside the WordPress version details modal functions properly.
  - Dynamically resolved plugin basename to support custom directory structures or symlinks.

## [1.18.2] - 2026-10-08

### Changed
- **Media Library Styling**:
  - Set `.media-toolbar` and `.attachments-browser .media-toolbar` CSS height to `68px !important` across all media library modal and grid interfaces.

## [1.18.1] - 2026-10-08

### Fixed
- **Virtual Media Folders & Media Grid Layout**:
  - Fixed images being hidden under the right attachment details sidebar by preserving WordPress Core's right sidebar boundary (`right: 300px`) and properly offsetting left margins.
  - Fixed "+ Add Folder" button displaying as a truncated circular button in the minimized/collapsed sidebar; now correctly hidden in collapsed state.
  - Prevented native browser image drag (`-webkit-user-drag: none`) from interfering with HTML5 media folder drag-and-drop.
  - Added robust dragover/drop event delegation and instant visual navigation when moving media files between folders.

## [1.18.0] - 2026-10-08

### Added & Enhanced
- **ACF Media & Video Content Support**:
  - Enhanced `AcfManager` video support to reliably permit `.mp4`, `.webm`, and `.mov` uploads and selection in ACF Gallery and Image fields.
  - Automatically bypasses ACF and WordPress false-positive upload errors when uploading video files through the media modal.
  - Added fallback support for AJAX media library queries (`ajax_query_attachments_args`) ensuring videos are selectable even when field key lookups miss.
  - Relaxed parameter type constraints on ACF validation filter callbacks (`acf/validate_value`, `acf/validate_rest_value`, `acf/validate_attachment`) to ensure complete PHP 8 compatibility without fatal TypeErrors.

## [1.17.0] - 2026-10-08

### Added
- **Interactive Media Focal Point Selector**:
  - Adds an interactive visual reticle picker to the WordPress Media Library and ACF image fields.
  - Allows editors to specify exact focal point coordinates (X% and Y%) with quick preset buttons (Face, Center).
  - Automatically calculates and provides CSS `object-position` rules for responsive cover cropping.
  - Integrates seamlessly with ACF Image format values (`$image['focal_point']`), REST API attachment schemas, and `wp_get_attachment_image_attributes`.
  - Added global helper functions: `get_attachment_focal_point(int $attachment_id)` and `get_attachment_focal_point_style(int $attachment_id)`.
  - Added toggle setting under **Settings -> Media** (`Enable Media Focal Point`).

## [1.16.1] - 2026-09-26

### Fixed
- **Virtual Media Folders**:
  - Resolved batch upload folder assignment ensuring all files in a multi-file upload batch are assigned directly to the selected folder on the server.
  - Enabled multi-item drag and drop organization into and out of folders in standard and bulk select views.
  - Fixed media deletion issues after navigating to "All Files", supporting proper library re-queries, media trash, and real-time sidebar count updates.
- **Admin Columns**: Resolved ACF gallery and image thumbnail preview rendering in custom columns.
- **SMTP**: Fixed SMTP From Email and From Name header and envelope filters.

## [1.16.0] - 2026-07-30

### Added
- **ACF Dynamic Table Field**: Introduced custom ACF table field type featuring locked rows/columns, prepopulated data, multi-level headers, and custom styling.
- **ACF SVG Picker Enhancements**: Enhanced grid layout, search padding, custom card sizes, dark background preview, and hover animations.
- **Virtual Media Folders Custom Tables**: Dedicated database tables for virtual folders avoiding term pollution and speeding up media queries.
- **Custom Confirmation Modal**: Replaced browser-native confirm dialogs with an accessible, branded modal.
- **Single Regeneration Actions**: Direct WebP/image regeneration buttons in media list and edit screens with settings-hash validation.

## [1.15.1] - 2026-07-15

### Added
- SVG Picker Field type for ACF.

## [1.15.0] - 2026-07-10

### Added
- ACF Flexible Content Layout Location Rules extension for restricting block layouts by post type, page template, parent, and user role.
