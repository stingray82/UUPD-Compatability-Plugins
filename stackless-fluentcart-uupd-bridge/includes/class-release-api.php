<?php
/** Release publishing adapter for the shared UUPD deploy.sh protocol. */
defined('ABSPATH') || exit;

final class Stackless_FluentCart_UUPD_Release_API {
	const META = '_gtfc_sl_config';
	const RELEASES = '_gtfc_sl_releases';
	const DOWNLOADS = '_gtfc_uupd_native_downloads';
	const TOKENS = '_gtfc_uupd_package_tokens';
	// Separate from the original release date, which controls licensing/history.
	const UPDATED_AT = '_gtfc_uupd_release_updated_at';

	public static function boot() {
		add_action('rest_api_init', [__CLASS__, 'routes'], 31);
		// Stackless supplies the resolved product and offered version after its access checks.
		add_filter('gtfc_sl_info_payload', [__CLASS__, 'infoUpdatedAt'], 20, 2);
		add_filter('gtfc_sl_version_payload', [__CLASS__, 'versionUpdatedAt'], 20, 3);
	}

	public static function routes() {
		// The generic publish route is the original universal deploy.sh contract.
		// Keep the provider-specific route as an optional compatibility alias.
		foreach (['/products/', '/fluent/products/'] as $prefix) {
			register_rest_route('uupd/v1', $prefix . '(?P<slug>[a-z0-9_.-]+)/release', [
				'methods' => 'POST', 'callback' => [__CLASS__, 'release'], 'permission_callback' => [__CLASS__, 'permit'],
			]);
		}
		register_rest_route('uupd/v1', '/fluent/package/(?P<slug>[a-z0-9_.-]+)/(?P<version>[A-Za-z0-9._+-]+)/(?P<filename>[A-Za-z0-9._+-]+\.zip)', [
			'methods' => 'GET', 'callback' => [__CLASS__, 'package'], 'permission_callback' => '__return_true',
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

	/** Use the installed FluentCart storage driver, not a second upload directory. */
	private static function downloadReady($product_id) {
		if (!class_exists('\FluentCart\App\Services\FileSystem\FileManager')
			|| !class_exists('\FluentCart\App\Services\FileSystem\StorageBucketResolver')
			|| !class_exists('\FluentCart\App\Services\FileSystem\StoragePath')
			|| !class_exists('\FluentCart\Framework\Http\Request\File')
			|| !class_exists('\FluentCart\App\Models\ProductDownload')
			|| !class_exists('\FluentCart\App\Models\ProductDetail')) {
			return new WP_Error('fluent_release_download_driver', 'FluentCart native storage is unavailable. Update or enable FluentCart.', ['status' => 503]);
		}
		$bucket = \FluentCart\App\Services\FileSystem\StorageBucketResolver::resolve('local');
		if (is_wp_error($bucket)) return $bucket;
		if (!\FluentCart\App\Models\ProductDetail::query()->where('post_id', $product_id)->first()) {
			return new WP_Error('fluent_release_product_detail', 'FluentCart product details not found.', ['status' => 409]);
		}
		return true;
	}

	/** Match only a download row owned by this bridge (including v1.0.3 External URL rows). */
	private static function ownedDownload($id, $version) {
		$model = '\FluentCart\App\Models\ProductDownload';
		$map = get_post_meta($id, self::DOWNLOADS, true);
		$map = is_array($map) ? $map : [];
		$entry = $map[$version] ?? [];
		$row = !empty($entry['id']) ? $model::query()->where('post_id', $id)->where('id', (int) $entry['id'])->first() : null;
		if ($row) {
			$native = $row->driver === 'local' && !empty($entry['path']) && (string) $row->file_path === $entry['path'];
			$legacy = $row->driver === 'gtfc_external_url' && !empty($entry['registry_id'])
				&& basename((string) $row->file_path) === $entry['registry_id'];
			if (!$native && !$legacy) {
				return new WP_Error('fluent_release_download_changed', 'This version is attached to a manually changed file. No file was overwritten.', ['status' => 409]);
			}
		}
		return ['row' => $row, 'map' => $map];
	}

	/** Attach a file already uploaded by FluentCart's own FileManager/LocalDriver. */
	private static function registerDownload($id, $version, $name, $path, $size, $config, $owned) {
		$model = '\FluentCart\App\Models\ProductDownload';
		$map = $owned['map'];
		$row = $owned['row'];
		try {
			$detail = \FluentCart\App\Models\ProductDetail::query()->where('post_id', $id)->first();
			$detail->manage_downloadable = 1;
			if ($detail->save() === false) throw new \RuntimeException('Product details not saved.');
			if (!$row) {
				$previous = !empty($config['download_id']) ? $model::query()->where('post_id', $id)->where('id', (int) $config['download_id'])->first() : null;
				$row = new $model();
				$row->post_id = $id;
				$row->download_identifier = wp_generate_uuid4();
				$row->product_variation_id = $previous && is_array($previous->product_variation_id) ? $previous->product_variation_id : [];
				$row->settings = $previous && is_array($previous->settings) ? $previous->settings : [];
				$row->serial = (int) $model::query()->where('post_id', $id)->max('serial') + 1;
			}
			// The native write paths resolve the storage bucket on the server, not from the client.
			$settings = is_array($row->settings) ? $row->settings : [];
			$settings['bucket'] = '';
			$row->settings = $settings;
			$row->title = $name;
			$row->type = 'zip';
			$row->driver = 'local';
			$row->file_name = $name;
			$row->file_path = $path;
			$row->file_url = $path;
			$row->file_size = (int) $size;
			if ($row->save() === false || !$row->id) throw new \RuntimeException('Download not saved.');
		} catch (\Throwable $e) {
			return new WP_Error('fluent_release_download_save', 'Native upload succeeded but the product download could not be saved. Check the FluentCart and PHP logs.', ['status' => 500]);
		}
		$map[$version] = ['id' => (int) $row->id, 'path' => $path];
		update_post_meta($id, self::DOWNLOADS, $map);
		if (get_post_meta($id, self::DOWNLOADS, true) != $map) {
			return new WP_Error('fluent_release_download_mapping', 'Download attached but its version mapping could not be saved.', ['status' => 500]);
		}
		// Do not delete physical uploads or registry entries: previous signed/native links or
		// merchant-managed assets may still use them. An identical-version retry keeps its row id.
		return (string) $row->id;
	}

	/** Delegate file movement, extension checks, private naming and storage protection to FluentCart. */
	private static function nativeUpload($file, $filename) {
		$tmp = (string) $file['tmp_name'];
		$size = (int) filesize($tmp);
		if ($size <= 0) return new WP_Error('fluent_release_upload', 'Uploaded ZIP is empty or unreadable.', ['status' => 400]);
		try {
			$native_file = new \FluentCart\Framework\Http\Request\File($tmp, $filename, 'application/zip', $size, UPLOAD_ERR_OK);
			$manager = new \FluentCart\App\Services\FileSystem\FileManager('local');
			$result = $manager->uploadFile($tmp, $filename, $native_file, []);
			if (is_wp_error($result)) return $result;
			$path = is_array($result) ? (string) ($result['path'] ?? '') : '';
			if ($path === '' || !\FluentCart\App\Services\FileSystem\StoragePath::isSafe($path)
				|| ($result['file']['driver'] ?? '') !== 'local') {
				return new WP_Error('fluent_release_storage', 'FluentCart did not return a valid local upload path.', ['status' => 500]);
			}
			$stored = $manager->getFilePath($path);
			if (!$stored || !is_file($stored) || (int) filesize($stored) !== $size) {
				return new WP_Error('fluent_release_storage', 'FluentCart could not verify the uploaded ZIP.', ['status' => 500]);
			}
			return ['path' => $path, 'size' => $size];
		} catch (\Throwable $e) {
			return new WP_Error('fluent_release_storage', 'FluentCart native upload failed. Check local storage settings and PHP logs.', ['status' => 500]);
		}
	}

	/** Recover the old bridge's version-keyed records missing an explicit version field. */
	private static function releaseHistory($id) {
		$stored = get_post_meta($id, self::RELEASES, true);
		$records = [];
		foreach (is_array($stored) ? $stored : [] as $key => $record) {
			if (!is_array($record)) continue;
			if (empty($record['version']) && is_string($key) && preg_match('/^[0-9][A-Za-z0-9._+-]*$/', $key)) $record['version'] = $key;
			$records[] = $record;
		}
		return \GTExtensionsFluentCart\Modules\SoftwareLicensing\Releases::merge($records, '');
	}

	/** Protect version/download references in variation overrides (including nested settings). */
	private static function referencesRelease($value, $version, $download_id) {
		if (is_array($value)) {
			foreach ($value as $child) if (self::referencesRelease($child, $version, $download_id)) return true;
			return false;
		}
		return (is_string($value) || is_int($value)) && ((string) $value === $version || (string) $value === (string) $download_id);
	}

	/** Replace metadata only if the value we inspected is still the current value. */
	private static function retentionSave($id, $key, $previous, $next) {
		if ($previous === $next) return true;
		if (get_post_meta($id, $key, true) !== $previous) return false;
		update_post_meta($id, $key, wp_slash($next), $previous);
		return get_post_meta($id, $key, true) === $next;
	}

	/** Highest previous versions first; always keep the version just published. */
	private static function previousVersionsToPrune($versions, $current, $limit) {
		if ($limit === 'all') return [];
		$versions = array_values(array_filter(array_map('strval', $versions), static function ($version) use ($current) {
			return $version !== $current;
		}));
		usort($versions, static function ($a, $b) {
			return version_compare($b, $a) ?: strcmp($b, $a);
		});
		return array_slice($versions, (int) $limit);
	}

	/**
	 * Retire only tracked, unshared rows. Never unlink a stored ZIP or remove a
	 * legacy registry/token entry. A missing row can be reconciled on retry.
	 */
	private static function retireRelease($id, $version, $published_version, $published_download) {
		$class = 'GTExtensionsFluentCart\Modules\SoftwareLicensing\ProductConfig';
		$model = '\FluentCart\App\Models\ProductDownload';
		$current = $class::read($id);
		if ((string) ($current['version'] ?? '') !== $published_version
			|| (string) ($current['download_id'] ?? '') !== $published_download) return 'The selected release changed during retention; publish again to retry.';
		$owned = self::ownedDownload($id, $version);
		if (is_wp_error($owned)) return 'protected';
		$map = $owned['map'];
		$entry = $map[$version] ?? [];
		$row_id = (int) ($entry['id'] ?? 0);
		if (!$row_id || (string) $row_id === $published_download || $version === $published_version) return 'protected';
		foreach ($map as $other_version => $other) {
			if ((string) $other_version !== $version && (int) ($other['id'] ?? 0) === $row_id) return 'protected';
		}
		if (self::referencesRelease($class::variationOverrides($id), $version, $row_id)) return 'protected';

		$raw_tags = get_post_meta($id, $class::FILE_VERSIONS_META, true);
		$tags = is_array($raw_tags) ? $raw_tags : [];
		$row = $owned['row'];
		// Manually retagged rows and externally sourced release records are not ours to retire.
		if (($row || array_key_exists($row_id, $tags)) && (string) ($tags[$row_id] ?? '') !== $version) return 'protected';
		$raw_history = get_post_meta($id, $class::RELEASES_META, true);
		$history = self::releaseHistory($id);
		if (!empty($history[$version]['url'])) return 'protected';
		// Without a row or tag, a surviving history record could be manual.
		if (!$row && !array_key_exists($row_id, $tags) && isset($history[$version])) return 'protected';
		// A second tagged download for this version may be a manually managed fallback.
		foreach ($tags as $tag_id => $tag_version) {
			if ((string) $tag_id !== (string) $row_id && (string) $tag_version === $version) return 'protected';
		}

		if ($row) {
			// A scoped query removes only the verified product-download record, not the
			// underlying storage object or other rows pointing at the same file path.
			$model::query()->where('post_id', $id)->where('id', $row_id)
				->where('driver', (string) $row->driver)->where('file_path', (string) $row->file_path)->delete();
			if ($model::query()->where('post_id', $id)->where('id', $row_id)->first()) {
				return 'Could not retire the tracked product download.';
			}
		}

		if (isset($history[$version])) {
			unset($history[$version]);
			if (!self::retentionSave($id, $class::RELEASES_META, $raw_history, array_values($history))) {
				return 'Could not save the pruned release history. Retry the ZIP publish.';
			}
		}
		if (array_key_exists($row_id, $tags)) {
			unset($tags[$row_id]);
			if (!self::retentionSave($id, $class::FILE_VERSIONS_META, $raw_tags, $tags)) {
				return 'Could not save the pruned file-version tags. Retry the ZIP publish.';
			}
		}
		// Remove ownership last so interrupted metadata cleanup can be retried.
		$next_map = $map;
		unset($next_map[$version]);
		if (!self::retentionSave($id, self::DOWNLOADS, $map, $next_map)) {
			return 'Could not save the pruned download mapping. Retry the ZIP publish.';
		}
		return 'pruned';
	}

	/** Run only after a verified ZIP publish, and fail closed on ambiguous ownership. */
	private static function retainPreviousReleases($id, $version, $download_id) {
		$limit = Stackless_FluentCart_UUPD_Settings::releaseRetention($id);
		$result = ['previous_limit' => $limit, 'pruned_versions' => [], 'protected_versions' => [], 'warnings' => []];
		if ($limit === 'all') return $result;
		$class = 'GTExtensionsFluentCart\Modules\SoftwareLicensing\ProductConfig';
		try {
			$map = get_post_meta($id, self::DOWNLOADS, true);
			if (!is_array($map)) return $result;
			$history = self::releaseHistory($id);
			$tags = get_post_meta($id, $class::FILE_VERSIONS_META, true);
			$tags = is_array($tags) ? $tags : [];
			$versions = [];
			$missing = [];
			foreach ($map as $key => $entry) {
				$previous = (string) $key;
				if ($previous === $version || !preg_match('/^[0-9][A-Za-z0-9._+\-]*$/D', $previous)) continue;
				$owned = self::ownedDownload($id, $previous);
				$row_id = (int) ($entry['id'] ?? 0);
				if (!$row_id || is_wp_error($owned) || !empty($history[$previous]['url'])
					|| ((!empty($owned['row']) || array_key_exists($row_id, $tags)) && (string) ($tags[$row_id] ?? '') !== $previous)) {
					$result['protected_versions'][] = $previous;
					continue;
				}
				if (empty($owned['row'])) $missing[] = $previous;
				else $versions[] = $previous;
			}
			// Missing tracked rows do not consume a retention slot; clean up stale records.
			$candidates = array_merge(self::previousVersionsToPrune($versions, $version, $limit), $missing);
			foreach ($candidates as $previous) {
				$status = self::retireRelease($id, $previous, $version, $download_id);
				if ($status === 'pruned') $result['pruned_versions'][] = $previous;
				elseif ($status === 'protected') $result['protected_versions'][] = $previous;
				else {
					$result['warnings'][] = $previous . ': ' . $status;
					break;
				}
			}
			$class::flush($id);
			$saved = $class::releases($id);
			foreach ($result['pruned_versions'] as $previous) {
				if (isset($saved[$previous])) $result['warnings'][] = $previous . ': Stackless still reports this release. Check its licensing configuration.';
			}
			if (!isset($saved[$version]) || (string) ($class::package($id)['id'] ?? '') !== $download_id) {
				$result['warnings'][] = 'Could not verify the selected release after retention. Check product licensing settings.';
			}
		} catch (\Throwable $e) {
			// The new release has already been verified; do not report it as failed.
			$result['warnings'][] = 'Release saved, but retention could not finish. Check the FluentCart and PHP logs and retry the ZIP publish.';
			$class::flush($id);
		}
		return $result;
	}

	/** Store the time of a successful publish, independently for each offered version. */
	private static function recordUpdatedAt($id, $version, $timestamp) {
		$dates = get_post_meta($id, self::UPDATED_AT, true);
		$dates = is_array($dates) ? $dates : [];
		$dates[$version] = $timestamp;
		update_post_meta($id, self::UPDATED_AT, $dates);
		$saved = get_post_meta($id, self::UPDATED_AT, true);
		return is_array($saved) && isset($saved[$version]) && (int) $saved[$version] === $timestamp;
	}

	/** Read a FluentCart DATETIME explicitly as UTC, without relying on the server timezone. */
	private static function utcTimestamp($date) {
		if (!is_string($date) || $date === '') return null;
		$parsed = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $date, new \DateTimeZone('UTC'));
		return $parsed && $parsed->format('Y-m-d H:i:s') === $date && $parsed->getTimestamp() > 0
			? $parsed->getTimestamp() : null;
	}

	/** Prefer the recorded publish time; reconstruct legacy releases without dating them as today. */
	private static function updatedAt($id, $version) {
		if (!$id || $version === '') return null;
		$dates = get_post_meta($id, self::UPDATED_AT, true);
		$stored = is_array($dates) ? ($dates[$version] ?? null) : null;
		if ((is_int($stored) || (is_string($stored) && preg_match('/^[0-9]+$/D', $stored))) && (int) $stored > 0) {
			return (int) $stored;
		}

		// v1.1 and older: the bridge maps exact versions to their own native download rows.
		// Validate ownership before trusting the row; do not use a different version's upload date.
		if (class_exists('\FluentCart\App\Models\ProductDownload')) {
			try {
				$owned = self::ownedDownload($id, $version);
				if (!is_wp_error($owned) && !empty($owned['row'])) {
					$timestamp = self::utcTimestamp($owned['row']->getRawOriginal('updated_at'));
					if ($timestamp !== null) return $timestamp;
				}
			} catch (\Throwable $e) {
				// Date lookup is best-effort for older releases and must not break update checks.
			}
		}

		$class = 'GTExtensionsFluentCart\Modules\SoftwareLicensing\ProductConfig';
		$history = self::releaseHistory($id);
		return $class::releasedAt((string) ($history[$version]['date'] ?? ''));
	}

	/** Match Stackless/WordPress.org's explicitly GMT-labelled plugin-information format. */
	private static function withUpdatedAt($data, $id, $version) {
		$timestamp = self::updatedAt($id, $version);
		if ($timestamp !== null) $data['last_updated'] = gmdate('Y-m-d g:ia', $timestamp) . ' GMT';
		return $data;
	}

	public static function infoUpdatedAt($data, $id) {
		return self::withUpdatedAt($data, $id, (string) ($data['version'] ?? ''));
	}

	public static function versionUpdatedAt($data, $license, $id) {
		// Without an eligible offer, Stackless's version route can echo the client's
		// requested version. Do not expose another channel's dates for that fallback.
		$ids = \GTExtensionsFluentCart\Modules\SoftwareLicensing\ProductConfig::licenseProduct($license);
		if (!$ids || (int) $ids[0] !== (int) $id) return $data;
		$offer = \GTExtensionsFluentCart\Modules\SoftwareLicensing\Service::offer($license, (int) $id, (int) $ids[1]);
		$version = (string) ($data['new_version'] ?? '');
		if (!$offer || (string) $offer['version'] !== $version) return $data;
		return self::withUpdatedAt($data, $id, $version);
	}

	public static function release($request) {
		$id = self::product($request);
		$slug = strtolower((string) $request['slug']);
		$class = 'GTExtensionsFluentCart\\Modules\\SoftwareLicensing\\ProductConfig';
		$config = $class::read($id);
		$version = preg_replace('/^v/i', '', trim((string) $request->get_param('version')));
		if (!$version || strlen($version) > 64 || !preg_match('/^[0-9][A-Za-z0-9._+\-]*$/', $version)) return new WP_Error('fluent_release_version', 'Invalid version.', ['status' => 400]);
		$mode = sanitize_key((string) ($request->get_param('download_mode') ?: 'append'));
		if ($mode !== 'append') return new WP_Error('fluent_release_mode', 'Use append for FluentCart releases. Other download modes are not supported.', ['status' => 400]);
		foreach (['requires_wp', 'tested_wp', 'requires_php'] as $field) if ($request->has_param($field) && !preg_match('/^[0-9.]*$/', (string) $request->get_param($field))) return new WP_Error('fluent_release_field', 'Invalid ' . $field . '.', ['status' => 400]);
		$file = $request->get_file_params()['package'] ?? null;
		$external = trim((string) $request->get_param('download_url'));
		if ($external !== '') return new WP_Error('fluent_release_native_upload', 'Upload a ZIP package to FluentCart native storage instead of supplying download_url.', ['status' => 400]);
		$filename = sanitize_file_name($slug . '-' . $version . '.zip');
		$download_id = '';
		if ($file) {
			if (strlen($filename) > 150 || !preg_match('/^[A-Za-z0-9._+-]+\.zip$/', $filename)) return new WP_Error('fluent_release_filename', 'Software slug and version create an unsupported filename.', ['status' => 400]);
			$ready = self::downloadReady($id);
			if (is_wp_error($ready)) return $ready;
			$owned = self::ownedDownload($id, $version);
			if (is_wp_error($owned)) return $owned;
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
			$uploaded = self::nativeUpload($file, $filename);
			if (is_wp_error($uploaded)) return $uploaded;
			$download_id = self::registerDownload($id, $version, $filename, $uploaded['path'], $uploaded['size'], $config, $owned);
			if (is_wp_error($download_id)) return $download_id;
			$tags = get_post_meta($id, $class::FILE_VERSIONS_META, true);
			$tags = is_array($tags) ? $tags : [];
			$tags[$download_id] = $version;
			update_post_meta($id, $class::FILE_VERSIONS_META, $tags);
		} elseif ($version !== (string) $config['version'] || !$class::package($id)) {
			return new WP_Error('fluent_release_package', 'A new version requires a ZIP upload.', ['status' => 400]);
		}
		$config['enabled'] = 'yes';
		$config['slug'] = $slug;
		$config['version'] = $version;
		if ($download_id !== '') {
			$config['package_source'] = 'download';
			$config['download_id'] = $download_id;
			$config['package_url'] = '';
		}
		$config['rollout'] = '100';
		foreach (['requires_wp', 'tested_wp', 'requires_php', 'upgrade_notice', 'author', 'author_url', 'homepage', 'details_description', 'installation', 'faq', 'requires_plugins', 'software_type'] as $field) {
			if ($request->has_param($field)) $config[$field] = in_array($field, ['details_description', 'installation', 'faq', 'upgrade_notice'], true) ? wp_kses_post((string) $request->get_param($field)) : sanitize_text_field((string) $request->get_param($field));
		}
		if ($request->has_param('changelog')) {
			$entry = wp_kses_post((string) $request->get_param('changelog'));
			$config['changelog'] = $entry;
		}
		$class::save($id, $config, $class::variationOverrides($id));
		$history = self::releaseHistory($id);
		$history = $class::recordRelease($history, $version, gmdate('Y-m-d'));
		$history[$version]['version'] = $version;
		$history[$version]['channel'] = \GTExtensionsFluentCart\Modules\SoftwareLicensing\Releases::channelOf($version, (string) ($history[$version]['channel'] ?? ''));
		if ($download_id !== '') $history[$version]['url'] = ''; // Native tagged/versioned file, not a raw URL.
		$history[$version]['changelog'] = (string) ($config['changelog'] ?? '');
		$history = array_values(\GTExtensionsFluentCart\Modules\SoftwareLicensing\Releases::merge($history, ''));
		update_post_meta($id, $class::RELEASES_META, $history);
		$class::flush($id);
		if ((string) $class::read($id)['version'] !== $version || !isset($class::releases($id)[$version])) {
			return new WP_Error('fluent_release_record_save', 'Could not verify the saved version and release history.', ['status' => 500]);
		}
		if ($download_id !== '' && (string) ($class::package($id)['id'] ?? '') !== $download_id) {
			return new WP_Error('fluent_release_package_save', 'The ZIP was attached but the native update package could not be selected.', ['status' => 500]);
		}
		if ($request->get_param('publish')) {
			$published = wp_update_post(['ID' => $id, 'post_status' => 'publish'], true);
			if (is_wp_error($published) || !$published || get_post_status($id) !== 'publish') {
				return new WP_Error('fluent_release_publish_save', 'Release saved but the product could not be published.', ['status' => 500]);
			}
		}
		// Only advance the timestamp after the version, release record and selected package
		// have passed verification. Same-version uploads and details-only releases count too.
		$updated_at = time();
		if (!self::recordUpdatedAt($id, $version, $updated_at)) {
			return new WP_Error('fluent_release_date_save', 'Release saved but its last updated timestamp could not be verified. Retry the release.', ['status' => 500]);
		}
		// A details-only publish must not remove existing customer downloads.
		$retention = $download_id !== '' ? self::retainPreviousReleases($id, $version, $download_id) : null;
		clean_post_cache($id);
		$response = new WP_REST_Response(['success' => true, 'id' => $id, 'product_id' => $id, 'slug' => $slug, 'version' => $version, 'download_mode' => $mode, 'package' => (bool) $class::package($id), 'download_id' => $download_id, 'storage_driver' => $download_id !== '' ? 'local' : '', 'filename' => $download_id !== '' ? $filename : '', 'last_updated' => get_date_from_gmt(gmdate('Y-m-d H:i:s', $updated_at))], 200);
		if ($retention !== null) {
			$data = $response->get_data();
			$data['retention'] = $retention;
			$response->set_data($data);
		}
		$response->header('Cache-Control', 'no-store');
		return $response;
	}

	public static function package($request) {
		$slug = strtolower((string) $request['slug']);
		$version = (string) $request['version'];
		$product_id = \GTExtensionsFluentCart\Modules\SoftwareLicensing\ProductConfig::productIdForSlug($slug);
		$tokens = $product_id ? get_post_meta($product_id, self::TOKENS, true) : [];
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
		$download_name = (string) ($record['filename'] ?? ($slug . '-' . $version . '.zip'));
		if (!preg_match('/^[A-Za-z0-9._+-]+\.zip$/', $download_name)) $download_name = 'package.zip';
		header('Content-Disposition: attachment; filename="' . $download_name . '"');
		header('X-Robots-Tag: noindex, nofollow', true);
		header('Referrer-Policy: no-referrer', true);
		header('X-Content-Type-Options: nosniff', true);
		readfile($path);
		exit;
	}
}
