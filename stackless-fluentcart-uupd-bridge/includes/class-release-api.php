<?php
/** Release publishing adapter for the shared UUPD deploy.sh protocol. */
defined('ABSPATH') || exit;

final class Stackless_FluentCart_UUPD_Release_API {
	const META = '_gtfc_sl_config';
	const RELEASES = '_gtfc_sl_releases';

	public static function boot() { add_action('rest_api_init', [__CLASS__, 'routes'], 31); }

	public static function routes() {
		register_rest_route('uupd/v1', '/products/(?P<slug>[a-z0-9_.-]+)/release', [
			'methods' => 'POST', 'callback' => [__CLASS__, 'release'], 'permission_callback' => [__CLASS__, 'permit'],
		]);
		register_rest_route('uupd/v1', '/package/(?P<slug>[a-z0-9_.-]+)/(?P<version>[A-Za-z0-9._+-]+)', [
			'methods' => 'GET', 'callback' => [__CLASS__, 'package'], 'permission_callback' => '__return_true',
		]);
	}

	private static function product($request) {
		$id = absint($request->get_param('product_id'));
		$slug = strtolower((string) $request['slug']);
		$class = 'GTExtensionsFluentCart\\Modules\\SoftwareLicensing\\ProductConfig';
		if (!class_exists($class)) return 0;
		// Release uploads are authenticated and may need to configure a product before
		// it is published. The public metadata/package lookup remains publish-only.
		if (!$id) {
			$query = new WP_Query([
				'post_type' => $class::POST_TYPE,
				'post_status' => ['publish', 'private', 'draft', 'pending', 'future'],
				'has_password' => false,
				'posts_per_page' => 1,
				'fields' => 'ids',
				'orderby' => 'ID',
				'order' => 'ASC',
				'no_found_rows' => true,
				'suppress_filters' => true,
				'meta_query' => [
					['key' => $class::SLUG_META, 'value' => $slug],
					['key' => $class::ENABLED_META, 'value' => 'yes'],
				],
			]);
			$id = $query->posts ? (int) $query->posts[0] : 0;
		}
		if (!$id || get_post_type($id) !== $class::POST_TYPE) return 0;
		$config = $class::read($id);
		if (empty($config['enabled']) || strtolower((string) $config['slug']) !== $slug) return 0;
		return $id;
	}

	public static function permit($request) {
		if (!is_user_logged_in()) return new WP_Error('fluent_release_auth', 'Use a WordPress Application Password.', ['status' => 401]);
		if (!class_exists('GTExtensionsFluentCart\\Modules\\SoftwareLicensing\\ProductConfig')) return new WP_Error('fluent_release_missing', 'Enable Stackless Software Licensing in FluentCart.', ['status' => 503]);
		$id = self::product($request);
		if (!$id) return new WP_Error('fluent_release_product', 'Unknown FluentCart product or licensing slug. Confirm licensing is enabled and the slug matches FLUENT_SOFTWARE_SLUG.', ['status' => 404]);
		if (!current_user_can('edit_post', $id) || !current_user_can('manage_options')) return new WP_Error('fluent_release_forbidden', 'Insufficient permissions.', ['status' => 403]);
		if ($request->get_param('publish') && !current_user_can('publish_post', $id)) return new WP_Error('fluent_release_publish_forbidden', 'Cannot publish product.', ['status' => 403]);
		return true;
	}

	public static function release($request) {
		$id = self::product($request);
		$slug = strtolower((string) $request['slug']);
		$class = 'GTExtensionsFluentCart\\Modules\\SoftwareLicensing\\ProductConfig';
		$config = $class::read($id);
		$version = preg_replace('/^v/i', '', trim((string) $request->get_param('version')));
		if (!$version || strlen($version) > 64 || !preg_match('/^[0-9][A-Za-z0-9._+\-]*$/', $version)) return new WP_Error('fluent_release_version', 'Invalid version.', ['status' => 400]);
		$mode = sanitize_key((string) ($request->get_param('download_mode') ?: 'append'));
		if (!in_array($mode, ['append', 'replace'], true)) return new WP_Error('fluent_release_mode', 'download_mode must be append or replace.', ['status' => 400]);
		foreach (['requires_wp', 'tested_wp', 'requires_php'] as $field) if ($request->has_param($field) && !preg_match('/^[0-9.]*$/', (string) $request->get_param($field))) return new WP_Error('fluent_release_field', 'Invalid ' . $field . '.', ['status' => 400]);
		$file = $request->get_file_params()['package'] ?? null;
		$external = trim((string) $request->get_param('download_url'));
		if ($file && $external) return new WP_Error('fluent_release_package', 'Use package OR download_url.', ['status' => 400]);
		$package_url = $external;
		if ($external && (!wp_http_validate_url($external) || stripos($external, 'https://') !== 0 || !preg_match('/\.zip(?:\?.*)?$/i', $external))) return new WP_Error('fluent_release_url', 'Use a valid HTTPS ZIP URL.', ['status' => 400]);
		if ($file) {
			if (($file['error'] ?? -1) !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'] ?? '') || strtolower(pathinfo($file['name'] ?? '', PATHINFO_EXTENSION)) !== 'zip' || !class_exists('ZipArchive')) return new WP_Error('fluent_release_upload', 'A valid ZIP upload is required.', ['status' => 400]);
			$zip = new ZipArchive();
			if ($zip->open($file['tmp_name'], ZipArchive::CHECKCONS) !== true) return new WP_Error('fluent_release_zip', 'Corrupt ZIP.', ['status' => 400]);
			$roots = [];
			$has_software_entry = false;
			for ($i = 0; $i < $zip->numFiles; $i++) {
				$member = $zip->getNameIndex($i);
				if (strpos($member, '../') !== false || strpos($member, '..\\') !== false || substr($member, 0, 1) === '/' || preg_match('/^[A-Za-z]:/', $member)) { $zip->close(); return new WP_Error('fluent_release_zip', 'Unsafe ZIP.', ['status' => 400]); }
				$parts = explode('/', trim($member, '/'));
				if (count($parts) > 1 && $parts[0] !== '') {
					$roots[$parts[0]] = true;
					$relative = implode('/', array_slice($parts, 1));
					if ($relative !== '' && (($config['software_type'] ?? 'plugin') === 'theme'
						? strcasecmp($relative, 'style.css') === 0
						: strtolower(pathinfo($relative, PATHINFO_EXTENSION)) === 'php')) {
						$has_software_entry = true;
					}
				}
			}
			$zip->close();
			if (count($roots) !== 1 || !$has_software_entry) return new WP_Error('fluent_release_layout', 'ZIP must contain one plugin or theme directory with its main PHP file or style.css. Its folder name may differ from the software slug.', ['status' => 400]);
			$uploads = wp_upload_dir();
			if (!empty($uploads['error'])) return new WP_Error('fluent_release_storage', 'Uploads unavailable.', ['status' => 500]);
			$dir = trailingslashit($uploads['basedir']) . 'stackless-fluentcart-uupd-releases/';
			if (!wp_mkdir_p($dir)) return new WP_Error('fluent_release_storage', 'Cannot create release storage.', ['status' => 500]);
			$deny = "Options -Indexes\n<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n";
			if (!is_file($dir . '.htaccess') && file_put_contents($dir . '.htaccess', $deny) === false) return new WP_Error('fluent_release_storage', 'Cannot protect release storage.', ['status' => 500]);
			if (!is_file($dir . 'index.html')) file_put_contents($dir . 'index.html', '');
			$name = wp_unique_filename($dir, $slug . '-' . $version . '-' . wp_generate_password(8, false) . '.zip');
			$path = $dir . $name;
			if (!move_uploaded_file($file['tmp_name'], $path)) return new WP_Error('fluent_release_storage', 'Cannot store ZIP.', ['status' => 500]);
			@chmod($path, 0640);
			$token = wp_generate_password(48, false, false);
			$tokens = get_post_meta($id, '_gtfc_uupd_package_tokens', true);
			$tokens = is_array($tokens) ? $tokens : [];
			$tokens[$version] = ['hash' => hash('sha256', $token), 'file' => $name];
			update_post_meta($id, '_gtfc_uupd_package_tokens', $tokens);
			$package_url = rest_url('uupd/v1/package/' . rawurlencode($slug) . '/' . rawurlencode($version)) . '?token=' . rawurlencode($token);
		}
		if (!$package_url && !$class::package($id)) return new WP_Error('fluent_release_package', 'First release requires a ZIP or HTTPS download_url.', ['status' => 400]);
		$config['enabled'] = 'yes';
		$config['slug'] = $slug;
		$config['version'] = $version;
		$config['package_source'] = $package_url ? 'custom' : $config['package_source'];
		$config['package_url'] = $package_url ?: $config['package_url'];
		$config['rollout'] = '100';
		foreach (['requires_wp', 'tested_wp', 'requires_php', 'upgrade_notice', 'author', 'author_url', 'homepage', 'details_description', 'installation', 'faq', 'requires_plugins', 'software_type'] as $field) {
			if ($request->has_param($field)) $config[$field] = in_array($field, ['details_description', 'installation', 'faq', 'upgrade_notice'], true) ? wp_kses_post((string) $request->get_param($field)) : sanitize_text_field((string) $request->get_param($field));
		}
		if ($request->has_param('changelog')) {
			$entry = wp_kses_post((string) $request->get_param('changelog'));
			$config['changelog'] = $entry;
		}
		$class::save($id, $config, $class::variationOverrides($id));
		$history = $class::releases($id);
		$history = $class::recordRelease($history, $version, gmdate('Y-m-d'));
		if ($package_url) {
			$history[$version]['url'] = $package_url;
			$history[$version]['channel'] = 'stable';
		}
		update_post_meta($id, $class::RELEASES_META, $history);
		if ($request->get_param('publish')) wp_update_post(['ID' => $id, 'post_status' => 'publish']);
		clean_post_cache($id);
		$response = new WP_REST_Response(['success' => true, 'id' => $id, 'product_id' => $id, 'slug' => $slug, 'version' => $version, 'download_mode' => $mode, 'package' => (bool) ($package_url || $class::package($id)), 'last_updated' => current_time('mysql')], 200);
		$response->header('Cache-Control', 'no-store');
		return $response;
	}

	public static function package($request) {
		$slug = strtolower((string) $request['slug']);
		$version = (string) $request['version'];
		$product_id = \GTExtensionsFluentCart\Modules\SoftwareLicensing\ProductConfig::productIdForSlug($slug);
		$tokens = $product_id ? get_post_meta($product_id, '_gtfc_uupd_package_tokens', true) : [];
		$record = is_array($tokens) ? ($tokens[$version] ?? null) : null;
		$provided = (string) $request->get_param('token');
		if (!$record || !$provided || !hash_equals((string) $record['hash'], hash('sha256', $provided))) return new WP_Error('package_not_found', 'Package not found.', ['status' => 404]);
		$uploads = wp_upload_dir();
		$base = realpath(trailingslashit($uploads['basedir']) . 'stackless-fluentcart-uupd-releases');
		$path = $base ? realpath($base . DIRECTORY_SEPARATOR . basename((string) $record['file'])) : false;
		if (!$path || strpos($path, $base . DIRECTORY_SEPARATOR) !== 0 || !is_file($path)) return new WP_Error('package_not_found', 'Package not found.', ['status' => 404]);
		nocache_headers();
		header('Content-Type: application/zip');
		header('Content-Length: ' . filesize($path));
		header('Content-Disposition: attachment; filename="' . basename($path) . '"');
		readfile($path);
		exit;
	}
}
