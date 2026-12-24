<?php

namespace TKA\WPUtils\Features;

/**
 * Handles automatic image optimization, WebP conversion, and compression quality overrides.
 * 
 * ARCHITECTURAL NOTICE:
 * This engine uses a "database-first static delivery approach" for WebP delivery.
 * 
 * 1. Why We Do It:
 *    Instead of relying on fragile server-side rewrites inside .htaccess (Apache) or nginx.conf (Nginx)
 *    which often break across different host migrations, this class converts physical uploads to .webp
 *    and writes the new mime type directly to the attachment records in the database. WordPress outputs
 *    the static WebP URL natively on page render, providing 100% server-agnostic delivery and zero rewrite overhead.
 * 
 * 2. Developer Consequences & Reversibility:
 *    - Image conversion is permanent in the database record. Deactivating this plugin will NOT revert
 *      existing attachments back to their original JPEGs/PNGs.
 *    - To preserve backup copies, verify that the "Keep Original Images" ($this->options['webp_keep_original'])
 *      toggle is active. Original uncompressed versions are kept safely on disk under their respective directories.
 */
class ImageOptimizer
{
	/**
	 * Saved plugin options.
	 *
	 * @var array
	 */
	private array $options;

	/**
	 * Constructor.
	 *
	 * @param array $options Saved options.
	 */
	public function __construct(array $options)
	{
		$this->options = $options;
	}

	/**
	 * Register hooks if the feature is enabled.
	 */
	public function hook(): void
	{
		if (empty($this->options['image_optimization_enabled'])) {
			return;
		}

		// Hook image quality filter for generated thumbnails and sub-sizes
		add_filter('jpeg_quality', [$this, 'setImageQuality']);
		add_filter('wp_editor_set_quality', [$this, 'setImageEditorQuality'], 10, 2);

		// Filter original image path for WordPress image regeneration workflows
		add_filter('wp_get_original_image_path', [$this, 'filterOriginalImagePath'], 10, 2);

		// Hook upload pipeline to optimize original files and convert to WebP
		add_filter('wp_handle_upload', [$this, 'optimizeAndConvertUpload'], 10, 2);

		// Hook AJAX handlers for retroactive bulk optimization
		add_action('wp_ajax_tka_site_utilities_bulk_get_images', [$this, 'ajaxBulkGetImages']);
		add_action('wp_ajax_tka_site_utilities_bulk_optimize_image', [$this, 'ajaxBulkOptimizeImage']);
		add_action('wp_ajax_tka_site_utilities_bulk_get_image_list', [$this, 'ajaxBulkGetImageList']);

		// Media Library row actions & attachment edit fields for UI regeneration
		add_filter('media_row_actions', [$this, 'addMediaRowActions'], 10, 2);
		add_filter('attachment_fields_to_edit', [$this, 'addAttachmentRegenerateField'], 10, 2);

		// Keep responsive srcset working when _wp_attached_file is .webp but metadata still lists .jpg/.png
		add_filter('wp_calculate_image_srcset_meta', [$this, 'guardWebpSrcsetMeta'], 10, 4);
	}

	/**
	 * Ensure wp_calculate_image_srcset() returns valid WebP candidates when an attachment's
	 * _wp_attached_file was converted to .webp while _wp_attachment_metadata still references .jpg/.png.
	 *
	 * @param array  $image_meta    Attachment metadata.
	 * @param array  $size_array    Requested image dimensions.
	 * @param string $image_src     Image URL being rendered.
	 * @param int    $attachment_id Attachment post ID.
	 * @return array Adjusted metadata.
	 */
	public function guardWebpSrcsetMeta(array $image_meta, array $size_array, string $image_src, int $attachment_id): array
	{
		if (empty($image_meta['file']) || !str_ends_with(strtolower($image_src), '.webp')) {
			return $image_meta;
		}
		if (str_ends_with(strtolower($image_meta['file']), '.webp')) {
			return $image_meta;
		}

		$uploads_dir = wp_upload_dir()['basedir'];
		$webp_file = preg_replace('/\.(jpe?g|png)$/i', '.webp', $image_meta['file']);
		if ($webp_file && file_exists($uploads_dir . '/' . $webp_file)) {
			$dir = dirname($webp_file);
			$image_meta['file'] = $webp_file;
			if (!empty($image_meta['sizes']) && is_array($image_meta['sizes'])) {
				foreach ($image_meta['sizes'] as $size_key => $size_data) {
					$old = $size_data['file'] ?? '';
					$new = preg_replace('/\.(jpe?g|png)$/i', '.webp', $old);
					if ($new && file_exists($uploads_dir . '/' . $dir . '/' . $new)) {
						$image_meta['sizes'][$size_key]['file'] = $new;
						$image_meta['sizes'][$size_key]['mime-type'] = 'image/webp';
					} else {
						unset($image_meta['sizes'][$size_key]);
					}
				}
			}
		}

		return $image_meta;
	}

	/**
	 * Filter JPEG quality for WordPress enqueued editors.
	 *
	 * @param int $quality Default quality.
	 * @return int Optimized quality.
	 */
	public function setImageQuality(int $quality): int
	{
		return isset($this->options['image_compression_quality'])
			? max(50, min(100, intval($this->options['image_compression_quality'])))
			: $quality;
	}

	/**
	 * Filter overall editor quality for WP Image Editor (supports WebP, PNG, JPEG).
	 *
	 * @param int    $quality   Default quality.
	 * @param string $mime_type MIME type.
	 * @return int Optimized quality.
	 */
	public function setImageEditorQuality(int $quality, string $mime_type): int
	{
		return $this->setImageQuality($quality);
	}

	/**
	 * Adds a "Regenerate WebP" row action link in the Media Library list view (upload.php).
	 *
	 * @param array    $actions Action links.
	 * @param \WP_Post $post    Attachment post object.
	 * @return array Modified action links.
	 */
	public function addMediaRowActions(array $actions, \WP_Post $post): array
	{
		if (wp_attachment_is_image($post)) {
			$nonce = wp_create_nonce('tka_site_utilities_bulk_optimize');
			$actions['tka_regenerate'] = sprintf(
				'<a href="#" class="tka-regenerate-single-btn" data-id="%d" data-nonce="%s">%s</a>',
				$post->ID,
				esc_attr($nonce),
				esc_html__('Regenerate WebP', 'tka-site-utilities')
			);
		}
		return $actions;
	}

	/**
	 * Adds a "Regenerate WebP Image" button field in the Media Modal / Edit Attachment panel.
	 *
	 * @param array    $form_fields Form fields.
	 * @param \WP_Post $post        Attachment post object.
	 * @return array Modified form fields.
	 */
	public function addAttachmentRegenerateField(array $form_fields, \WP_Post $post): array
	{
		if (wp_attachment_is_image($post)) {
			$nonce = wp_create_nonce('tka_site_utilities_bulk_optimize');
			$btn_html = sprintf(
				'<div class="tka-regenerate-field-wrapper" style="margin-top: 5px;">' .
				'<button type="button" class="button button-secondary tka-regenerate-single-btn" data-id="%d" data-nonce="%s">%s</button>' .
				'<span class="tka-regenerate-status" id="tka-regen-status-%d" style="margin-left: 8px; font-size: 12px; vertical-align: middle;"></span>' .
				'</div>',
				$post->ID,
				esc_attr($nonce),
				esc_html__('Regenerate WebP Image', 'tka-site-utilities'),
				$post->ID
			);

			$form_fields['tka_regenerate_image'] = [
				'label' => __('Regenerate WebP', 'tka-site-utilities'),
				'input' => 'html',
				'html'  => $btn_html,
			];
		}
		return $form_fields;
	}

	/**
	 * Filters the original image path for WordPress image regeneration workflows.
	 *
	 * @param string $path          Default original image path.
	 * @param int    $attachment_id Attachment ID.
	 * @return string Original image path if available.
	 */
	public function filterOriginalImagePath(string $path, int $attachment_id): string
	{
		$original = $this->getOriginalFilePath($attachment_id);
		return ($original && file_exists($original)) ? $original : $path;
	}

	/**
	 * Locates the original JPEG/PNG source file for an attachment if preserved on disk.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return string|null Absolute file path to original source image, or null.
	 */
	public function getOriginalFilePath(int $attachment_id): ?string
	{
		// Check explicit meta if stored
		$meta_original = get_post_meta($attachment_id, '_tka_original_file', true);
		if (!empty($meta_original)) {
			$upload_dir = wp_get_upload_dir();
			$full_path = $upload_dir['basedir'] . '/' . ltrim($meta_original, '/');
			if (file_exists($full_path)) {
				return $full_path;
			}
		}

		// Infer original file from attached file path on disk
		$attached_file = get_attached_file($attachment_id, true);
		if (empty($attached_file)) {
			return null;
		}

		$ext = strtolower(pathinfo($attached_file, PATHINFO_EXTENSION));

		// If attached file is already JPEG/PNG, it IS the original
		if (in_array($ext, ['jpg', 'jpeg', 'png'], true)) {
			if (file_exists($attached_file)) {
				return $attached_file;
			}
			return null;
		}

		// If attached file is WebP, check for matching .jpg, .jpeg, or .png in the same directory
		if ($ext === 'webp') {
			$dir = pathinfo($attached_file, PATHINFO_DIRNAME);
			$filename = pathinfo($attached_file, PATHINFO_FILENAME);

			$candidate_filenames = [$filename];
			if (str_ends_with($filename, '-scaled')) {
				$candidate_filenames[] = substr($filename, 0, -7);
			}

			$possible_exts = ['jpg', 'jpeg', 'png'];

			foreach ($candidate_filenames as $name) {
				foreach ($possible_exts as $possible_ext) {
					$candidate_path = $dir . '/' . $name . '.' . $possible_ext;
					if (file_exists($candidate_path)) {
						$upload_dir = wp_get_upload_dir();
						$rel_path = ltrim(str_replace($upload_dir['basedir'], '', $candidate_path), '/');
						update_post_meta($attachment_id, '_tka_original_file', $rel_path);
						return $candidate_path;
					}
				}
			}
		}

		return null;
	}

	/**
	 * Strips EXIF metadata from the given image file.
	 *
	 * @param string $file_path Absolute path to the file.
	 */
	public function stripMetadata(string $file_path): void
	{
		if (empty($this->options['strip_image_metadata']) || empty($file_path) || !file_exists($file_path)) {
			return;
		}

		if (class_exists('\Imagick')) {
			try {
				$imagick = new \Imagick($file_path);
				$imagick->stripImage();
				$imagick->writeImage($file_path);
				$imagick->clear();
				$imagick->destroy();
			} catch (\Throwable $e) {
				// Fail silently if there's an Imagick issue
			}
		}
		// Note: GD automatically strips EXIF profile metadata upon save in all versions.
	}

	/**
	 * Intercepts media uploads to convert JPEG/PNG to WebP and/or compress original uploads.
	 *
	 * @param array  $upload  Upload details array.
	 * @param string $context The upload context.
	 * @return array Modified upload details.
	 */
	public function optimizeAndConvertUpload(array $upload, string $context = 'upload'): array
	{
		// If upload failed, skip
		if (!empty($upload['error'])) {
			return $upload;
		}

		$file_path = $upload['file'] ?? '';
		$mime_type = $upload['type'] ?? '';

		if (empty($file_path) || !file_exists($file_path)) {
			return $upload;
		}

		// Only optimize and convert standard JPEG and PNG files
		$allowed_mimes = ['image/jpeg', 'image/jpg', 'image/png'];
		if (!in_array($mime_type, $allowed_mimes, true)) {
			return $upload;
		}

		$quality = isset($this->options['image_compression_quality'])
			? max(50, min(100, intval($this->options['image_compression_quality'])))
			: 82;

		$webp_enabled = !empty($this->options['webp_conversion_enabled']);
		$compress_original = !empty($this->options['compress_original_images']);

		// Check if server supports WebP and WebP conversion is enabled
		$server_supports_webp = wp_image_editor_supports(['mime_type' => 'image/webp']);

		if ($webp_enabled && $server_supports_webp) {
			$editor = wp_get_image_editor($file_path);

			if (!is_wp_error($editor)) {
				$editor->set_quality($quality);

				$dir = pathinfo($file_path, PATHINFO_DIRNAME);
				$filename = pathinfo($file_path, PATHINFO_FILENAME);
				$webp_file_path = $dir . '/' . $filename . '.webp';

				// Ensure unique WebP filename
				if (file_exists($webp_file_path)) {
					$suffix = 1;
					while (file_exists($dir . '/' . $filename . '-' . $suffix . '.webp')) {
						$suffix++;
					}
					$webp_file_path = $dir . '/' . $filename . '-' . $suffix . '.webp';
				}

				// Save as WebP
				$saved = $editor->save($webp_file_path, 'image/webp');

				if (!is_wp_error($saved)) {
					$original_file_path = $file_path;

					// Update upload meta
					$upload['file'] = $webp_file_path;
					$upload['type'] = 'image/webp';
					$upload['url']  = dirname($upload['url']) . '/' . basename($webp_file_path);

					// Strip metadata from the newly created WebP file
					$this->stripMetadata($webp_file_path);

					$keep_original = !empty($this->options['webp_keep_original']);

					if ($keep_original) {
						if ($compress_original) {
							$original_editor = wp_get_image_editor($original_file_path);
							if (!is_wp_error($original_editor)) {
								$original_editor->set_quality($quality);
								$original_editor->save($original_file_path);
								$this->stripMetadata($original_file_path);
							}
						} else {
							// Strip metadata even if original is not compressed
							$this->stripMetadata($original_file_path);
						}
					} else {
						wp_delete_file($original_file_path);
					}
				}
			}
		} elseif ($compress_original) {
			// WebP is disabled/unsupported, but we want to compress the original JPEGs/PNGs in-place
			$editor = wp_get_image_editor($file_path);
			if (!is_wp_error($editor)) {
				$editor->set_quality($quality);
				$editor->save($file_path);
				$this->stripMetadata($file_path);
			}
		} else {
			// No compression or WebP, but strip EXIF if requested
			$this->stripMetadata($file_path);
		}

		return $upload;
	}

	/**
	 * AJAX endpoint to retrieve all eligible attachments for retroactive optimization.
	 */
	public function ajaxBulkGetImages(): void
	{
		if (!check_ajax_referer('tka_site_utilities_bulk_optimize', 'nonce', false)) {
			wp_send_json_error(['message' => __('Invalid security token. Please refresh the page.', 'tka-site-utilities')]);
		}
		if (!current_user_can('manage_options')) {
			wp_send_json_error(['message' => __('Insufficient permissions.', 'tka-site-utilities')]);
		}

		$query = new \WP_Query([
			'post_type'        => 'attachment',
			'post_mime_type'   => ['image/jpeg', 'image/png', 'image/webp'],
			'post_status'      => 'inherit',
			'posts_per_page'   => -1,
			'fields'           => 'ids',
			'suppress_filters' => false,
		]);

		$eligible_ids = [];
		foreach ($query->posts as $id) {
			$mime = get_post_mime_type($id);
			if (in_array($mime, ['image/jpeg', 'image/png'], true)) {
				$eligible_ids[] = $id;
			} else {
				// If it's WebP, check if an original JPEG/PNG source exists on disk
				if ($this->getOriginalFilePath($id) !== null) {
					$eligible_ids[] = $id;
				}
			}
		}

		wp_send_json_success(['ids' => $eligible_ids]);
	}

	/**
	 * AJAX endpoint to retrieve paginated image list with optimization status and sizes.
	 */
	public function ajaxBulkGetImageList(): void
	{
		if (!check_ajax_referer('tka_site_utilities_bulk_optimize', 'nonce', false)) {
			wp_send_json_error(['message' => __('Invalid security token. Please refresh the page.', 'tka-site-utilities')]);
		}
		if (!current_user_can('manage_options')) {
			wp_send_json_error(['message' => __('Insufficient permissions.', 'tka-site-utilities')]);
		}

		$page = isset($_POST['page']) ? max(1, intval(wp_unslash($_POST['page']))) : 1;
		$per_page = isset($_POST['per_page']) ? max(1, intval(wp_unslash($_POST['per_page']))) : 50;
		$status = isset($_POST['status']) ? sanitize_text_field(wp_unslash($_POST['status'])) : 'all';

		$args = [
			'post_type'      => 'attachment',
			'post_status'    => 'inherit',
			'posts_per_page' => $per_page,
			'paged'          => $page,
		];

		// Base mime types
		$mimes = ['image/jpeg', 'image/png', 'image/webp'];

		if ($status === 'pending') {
			$args['post_mime_type'] = ['image/jpeg', 'image/png'];
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
			$args['meta_query'] = [
				'relation' => 'OR',
				[
					'key'     => '_tka_image_savings',
					'compare' => 'NOT EXISTS',
				],
				[
					'key'     => '_tka_image_savings',
					'value'   => '',
					'compare' => '=',
				]
			];
		} elseif ($status === 'optimized') {
			$args['post_mime_type'] = $mimes;
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
			$args['meta_query'] = [
				'relation' => 'OR',
				[
					'key'     => '_tka_image_savings',
					'value'   => '0',
					'compare' => '>=',
					'type'    => 'NUMERIC'
				]
			];
		} else {
			$args['post_mime_type'] = $mimes;
		}

		$query = new \WP_Query($args);

		$rows = [];
		foreach ($query->posts as $post) {
			$att_id = $post->ID;
			$file_path = get_attached_file($att_id);
			$filename = $file_path ? basename($file_path) : get_the_title($post);
			$mime = get_post_mime_type($att_id);
			$savings = get_post_meta($att_id, '_tka_image_savings', true);

			$format_class = 'tka-badge-format-jpeg';
			$format_label = 'JPEG';
			if ($mime === 'image/png') {
				$format_class = 'tka-badge-format-png';
				$format_label = 'PNG';
			} elseif ($mime === 'image/webp') {
				$format_class = 'tka-badge-format-webp';
				$format_label = 'WebP';
			}

			$is_optimized = ($mime === 'image/webp' || $savings !== '');
			$status_class = $is_optimized ? 'status-optimized' : 'status-pending';
			$status_label = $is_optimized ? __('Optimized', 'tka-site-utilities') : __('Pending', 'tka-site-utilities');
			
			$savings_text = '';
			if ($is_optimized) {
				$savings_text = ($savings !== '' && intval($savings) > 0) ? size_format(intval($savings)) : __('0 KB', 'tka-site-utilities');
			}

			$thumbnail_url = wp_get_attachment_image_url($att_id, [40, 40]);
			if (!$thumbnail_url) {
				$thumbnail_url = includes_url('images/media/default.png');
			}

			// Get sizes
			$metadata = wp_get_attachment_metadata($att_id);
			$sizes = [];
			if (!empty($metadata['sizes'])) {
				foreach ($metadata['sizes'] as $size_key => $size_info) {
					$sizes[] = $size_key;
				}
			}

			$has_original = ($this->getOriginalFilePath($att_id) !== null);
			$current_hash = $this->getSettingsHash();
			$opt_hash = get_post_meta($att_id, '_tka_optimized_hash', true);
			$is_up_to_date = ($is_optimized && $opt_hash === $current_hash);

			$rows[] = [
				'id'            => $att_id,
				'filename'      => $filename,
				'file_path'     => $file_path,
				'thumbnail_url' => $thumbnail_url,
				'format_class'  => $format_class,
				'format_label'  => $format_label,
				'status_class'  => $status_class,
				'status_label'  => $status_label,
				'is_optimized'  => $is_optimized,
				'is_up_to_date'  => $is_up_to_date,
				'has_original'  => $has_original,
				'savings_text'  => $savings_text,
				'sizes'         => $sizes,
			];
		}

		wp_send_json_success([
			'rows'         => $rows,
			'total_items'  => $query->found_posts,
			'total_pages'  => $query->max_num_pages,
			'current_page' => $page,
		]);
	}

	/**
	 * AJAX endpoint to process, convert, and optimize a single existing attachment.
	 */
	public function ajaxBulkOptimizeImage(): void
	{
		if (!check_ajax_referer('tka_site_utilities_bulk_optimize', 'nonce', false)) {
			wp_send_json_error(['message' => __('Invalid security token. Please refresh the page.', 'tka-site-utilities')]);
		}
		if (!current_user_can('manage_options')) {
			wp_send_json_error(['message' => __('Insufficient permissions.', 'tka-site-utilities')]);
		}

		$attachment_id = isset($_POST['attachment_id']) ? intval(wp_unslash($_POST['attachment_id'])) : 0;
		if (!$attachment_id) {
			wp_send_json_error(['message' => __('Invalid attachment ID.', 'tka-site-utilities')]);
		}

		// Try to locate original source file (.jpg / .png) first if preserved
		$original_file = $this->getOriginalFilePath($attachment_id);
		$file_path = $original_file ?: get_attached_file($attachment_id);

		if (empty($file_path) || !file_exists($file_path)) {
			/* translators: %s: name of the missing file */
			wp_send_json_error(['message' => sprintf(__('File not found: %s', 'tka-site-utilities'), basename($file_path))]);
		}

		$ext = strtolower(pathinfo($file_path, PATHINFO_EXTENSION));
		$mime_type = match ($ext) {
			'jpg', 'jpeg' => 'image/jpeg',
			'png'        => 'image/png',
			'webp'       => 'image/webp',
			default      => get_post_mime_type($attachment_id),
		};

		// If source file is JPEG/PNG, save its relative path for future reference
		if (in_array($ext, ['jpg', 'jpeg', 'png'], true)) {
			$upload_dir = wp_get_upload_dir();
			$rel_path = ltrim(str_replace($upload_dir['basedir'], '', $file_path), '/');
			update_post_meta($attachment_id, '_tka_original_file', $rel_path);
		}

		// Calculate old total storage footprint (main + thumbnails)
		$old_size = filesize($file_path);
		$old_metadata = wp_get_attachment_metadata($attachment_id);
		$path_dir = dirname($file_path);

		if (!empty($old_metadata['sizes'])) {
			foreach ($old_metadata['sizes'] as $size) {
				$thumb_path = $path_dir . '/' . $size['file'];
				if (file_exists($thumb_path) && $thumb_path !== $file_path) {
					$old_size += filesize($thumb_path);
					// Delete old thumbnail sizes so they are overwritten cleanly
					wp_delete_file($thumb_path);
				}
			}
		}

		// Prepare mock upload details for pipeline
		$url = wp_get_attachment_url($attachment_id);
		$upload = [
			'file' => $file_path,
			'url'  => $url,
			'type' => $mime_type,
		];

		// Run through existing optimization hook
		$optimized = $this->optimizeAndConvertUpload($upload);

		// If conversion to WebP occurred, update attachment parameters in DB
		if ($optimized['type'] === 'image/webp') {
			wp_update_post([
				'ID'             => $attachment_id,
				'post_mime_type' => 'image/webp',
				'guid'           => $optimized['url'],
			]);

			// Compute relative path from WordPress upload base dir
			$relative_path = ltrim(str_replace(wp_get_upload_dir()['basedir'], '', $optimized['file']), '/');
			update_post_meta($attachment_id, '_wp_attached_file', $relative_path);
		}

		// Regenerate compressed and optimized sub-sizes (thumbnails, mediums, etc.)
		require_once ABSPATH . 'wp-admin/includes/image.php';
		$new_metadata = wp_generate_attachment_metadata($attachment_id, $optimized['file']);
		wp_update_attachment_metadata($attachment_id, $new_metadata);

		// Calculate new storage footprint
		$new_size = filesize($optimized['file']);
		$affected_sizes = [];
		if (!empty($new_metadata['sizes'])) {
			foreach ($new_metadata['sizes'] as $size_key => $size) {
				$affected_sizes[] = $size_key;
				$thumb_path = $path_dir . '/' . $size['file'];
				if (file_exists($thumb_path)) {
					$new_size += filesize($thumb_path);
				}
			}
		}

		$bytes_saved = max(0, $old_size - $new_size);

		// Save the exact storage savings and settings hash in attachment post meta
		update_post_meta($attachment_id, '_tka_image_savings', $bytes_saved);
		update_post_meta($attachment_id, '_tka_optimized_hash', $this->getSettingsHash());

		// Purge page caches so the optimized image URL is reflected
		\TKA\WPUtils\Core\Plugin::purgePageCaches();

		wp_send_json_success([
			'filename'       => basename($optimized['file']),
			'bytes_saved'    => $bytes_saved,
			'mime_type'      => $optimized['type'],
			'affected_sizes' => $affected_sizes,
			'settings_hash'  => $this->getSettingsHash(),
			/* translators: %s: name of the optimized file */
			'message'        => sprintf(__('Successfully optimized %s.', 'tka-site-utilities'), basename($optimized['file'])),
		]);
	}

	/**
	 * Compute MD5 hash of current image optimizer settings.
	 */
	public function getSettingsHash(): string
	{
		$quality = isset($this->options['image_compression_quality']) ? intval($this->options['image_compression_quality']) : 82;
		$convert_webp = !empty($this->options['webp_conversion_enabled']);
		$compress_original = !empty($this->options['compress_original_images']);
		$keep_original = !empty($this->options['webp_keep_original']);
		return md5($quality . '_' . ($convert_webp ? '1' : '0') . '_' . ($compress_original ? '1' : '0') . '_' . ($keep_original ? '1' : '0'));
	}
}

