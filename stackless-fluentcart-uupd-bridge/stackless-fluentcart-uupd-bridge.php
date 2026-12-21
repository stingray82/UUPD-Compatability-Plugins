<?php
/**
 * Plugin Name: Stackless FluentCart UUPD Bridge
 * Description: Exposes the UUPD license and release routes for Stackless FluentCart licensing.
 * Version: 1.1.1
 * Requires PHP: 8.1
 * License: GPL-2.0-or-later
 */
defined('ABSPATH') || exit;

final class Stackless_FluentCart_UUPD_Bridge {

	public static function boot() {
		add_action('rest_api_init', [__CLASS__, 'routes'], 30);
		require_once __DIR__ . '/includes/class-code-generator.php';
		Stackless_FluentCart_UUPD_Code_Generator::boot();
		require_once __DIR__ . '/includes/class-bridge-settings.php';
		Stackless_FluentCart_UUPD_Settings::boot();
		require_once __DIR__ . '/includes/class-release-api.php';
		Stackless_FluentCart_UUPD_Release_API::boot();
	}

	public static function routes() {
		register_rest_route('uupd/v1', '/license/(?P<action>activate|deactivate|check)', [
			'methods' => 'POST', 'callback' => [__CLASS__, 'license'], 'permission_callback' => '__return_true',
		]);
		register_rest_route('uupd/v1', '/metadata', [
			'methods' => 'GET', 'callback' => [__CLASS__, 'metadata'], 'permission_callback' => '__return_true',
		]);
	}

	private static function params($request, $metadata_request = false) {
		$site = (string) ($request->get_param('domain') ?: $request->get_param('site_url') ?: '');
		if ($site && !preg_match('~^https?://~i', $site)) $site = 'https://' . $site;
		$authorization = (string) $request->get_header('authorization');
		$header_key = preg_match('/^Bearer\s+(.+)$/i', trim($authorization), $matches) ? trim($matches[1]) : '';
		$header_key = $header_key ?: (string) $request->get_header('x-uupd-license-key');
		$parameter_key = $request->get_param('license_key') ?: $request->get_param('key');
		$key = $header_key ?: $parameter_key;
		if ($metadata_request) {
			$transport = class_exists('Stackless_FluentCart_UUPD_Settings') ? Stackless_FluentCart_UUPD_Settings::get('metadata_transport') : 'both';
			if ($transport === 'header') $key = $header_key;
			if ($transport === 'parameter') $key = $parameter_key;
		}
		$params = [
			'license_key' => is_scalar($key) ? trim((string) $key) : '',
			'slug' => sanitize_text_field((string) $request->get_param('slug')),
			'site_url' => esc_url_raw($site),
		];
		if ($request->get_param('installed_version') ?: $request->get_param('version')) {
			$params['version'] = sanitize_text_field((string) ($request->get_param('installed_version') ?: $request->get_param('version')));
		}
		return $params;
	}

	private static function dispatch($action, $params, $method = 'POST') {
		if (!class_exists('GTExtensionsFluentCart\\Modules\\SoftwareLicensing\\RestApi')) {
			return new WP_Error('fluentcart_licensing_missing', 'Enable Stackless Software Licensing in FluentCart.', ['status' => 503]);
		}
		$request = new WP_REST_Request($method, '/gtfc/v1/licenses/' . $action);
		if ($method === 'GET') $request->set_query_params($params); else $request->set_body_params($params);
		return rest_do_request($request);
	}

	public static function license($request) {
		$params = self::params($request);
		$action = sanitize_key((string) $request['action']);
		if (!$params['license_key'] || !$params['slug'] || !$params['site_url']) {
			return new WP_Error('missing_parameters', 'license_key, slug and domain are required.', ['status' => 400]);
		}
		$response = self::dispatch($action, $params);
		if (is_wp_error($response)) return $response;
		if ($action === 'deactivate' && $response->get_status() === 404 && ($response->get_data()['code'] ?? '') === 'site_not_active') {
			$response = new WP_REST_Response(['success' => true, 'status' => 'inactive', 'code' => 'already_deactivated'], 200);
		}
		$data = (array) $response->get_data();
		if (isset($data['license']) && is_array($data['license'])) $data += $data['license'];
		$status = (string) ($data['status'] ?? 'inactive');
		$success = !empty($data['success']);
		if ($action === 'check') $success = !empty($data['valid']) && (!array_key_exists('site_active', $data) || !empty($data['site_active']));
		if ($action === 'deactivate' && $success) $status = 'inactive';
		$data['success'] = $success;
		$data['status'] = $status;
		$data['license_status'] = $status;
		$data['license'] = $success && $status === 'active' ? 'valid' : 'invalid';
		if (isset($data['expires_at'])) { $data['date_expires'] = $data['expires_at']; $data['expiry'] = $data['expires_at']; }
		if (isset($data['activation_limit'])) $data['max_activations'] = $data['activation_limit'];
		if (isset($data['activations_used'])) $data['activations'] = $data['activations_used'];
		$response->set_data($data);
		$response->header('Cache-Control', 'private, no-store');
		return $response;
	}

	public static function metadata($request) {
		$params = self::params($request, true);
		if (!$params['slug']) return new WP_Error('missing_slug', 'slug is required.', ['status' => 400]);
		$info = self::dispatch('info', $params, 'GET');
		$version = $params['license_key'] !== '' ? self::dispatch('version', $params, 'GET') : null;
		$details = $info instanceof WP_REST_Response && $info->get_status() === 200 ? (array) $info->get_data() : [];
		$updates = $version instanceof WP_REST_Response && $version->get_status() === 200 ? (array) $version->get_data() : [];
		if (!$details && !$updates) return $info;
		$data = array_merge($details, $updates);
		$data['sections'] = array_merge((array) ($updates['sections'] ?? []), (array) ($details['sections'] ?? []));
		$version_number = (string) ($data['new_version'] ?? $data['version'] ?? '');
		// If the license version response describes a different version, never reuse
		// the info response's date for it when no matching release date is available.
		if (isset($details['version']) && (string) $details['version'] !== $version_number && !isset($updates['last_updated'])) {
			unset($data['last_updated']);
		}
		$package = (string) ($updates['package'] ?? $updates['download_link'] ?? '');
		$data['success'] = true;
		$data['version'] = $version_number;
		$data['new_version'] = $version_number;
		$data['download_url'] = $package;
		$data['download_link'] = $package;
		$data['package'] = $package;
		$data['license_required'] = true;
		$data['license_status'] = (string) ($updates['license']['status'] ?? 'inactive');
		foreach (['sections', 'icons', 'banners'] as $field) $data[$field] = (array) ($data[$field] ?? []);
		$response = new WP_REST_Response($data, 200);
		$response->header('Cache-Control', 'private, no-store');
		return $response;
	}
}

Stackless_FluentCart_UUPD_Bridge::boot();
