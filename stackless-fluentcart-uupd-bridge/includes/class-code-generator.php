<?php
/** UUPD client code generator attached to Stackless FluentCart products. */
defined('ABSPATH') || exit;

final class Stackless_FluentCart_UUPD_Code_Generator {
	const AJAX = 'stackless_fluentcart_uupd_preview';
	const META = '_stackless_fluentcart_uupd_generator_settings';

	public static function boot() {
		add_action('admin_enqueue_scripts', [__CLASS__, 'enqueueScripts']);
		add_filter('gtfc_sl_product_tabs', [__CLASS__, 'addProductTab'], 20, 2);
		add_action('gtfc_sl_product_tab', [__CLASS__, 'renderProductTab'], 20, 3);
		add_action('gtfc_sl_product_saved', [__CLASS__, 'saveProductSettings'], 20, 3);
		add_filter('gtfc_sl_product_save_problems', [__CLASS__, 'saveProblems'], 20, 2);
		add_action('wp_ajax_' . self::AJAX, [__CLASS__, 'preview']);
	}

	public static function enqueueScripts() {
		$page = isset($_GET['page']) && is_string($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
		$product_id = absint($_GET['product_id'] ?? 0);
		if ($page !== 'gtfc-software-licensing' || !self::can($product_id)) return;
		$asset_file = dirname(__DIR__) . '/assets/js/code-generator-admin.js';
		wp_enqueue_script(
			'stackless-fluentcart-uupd-generator',
			plugins_url('assets/js/code-generator-admin.js', dirname(__DIR__) . '/stackless-fluentcart-uupd-bridge.php'),
			['jquery'],
			file_exists($asset_file) ? (string) filemtime($asset_file) : '1.0.4',
			true
		);
		wp_localize_script('stackless-fluentcart-uupd-generator', 'stacklessFluentCartUupd', ['action' => self::AJAX]);
	}

	private static function can($product_id) {
		$can_manage = current_user_can('manage_options')
			|| (class_exists('FluentCart\\App\\Services\\Permission\\PermissionManager')
				&& \FluentCart\App\Services\Permission\PermissionManager::hasPermission('products/edit'));
		$config_class = 'GTExtensionsFluentCart\\Modules\\SoftwareLicensing\\ProductConfig';
		$is_product = class_exists($config_class)
			? $config_class::isProduct($product_id)
			: ($product_id > 0 && get_post_type($product_id) === 'fluent-products');
		// Match the Software Licensing page permission; FluentCart product
		// managers need not also have WordPress's edit_post capability.
		return $is_product && $can_manage;
	}

	public static function addProductTab($tabs, $product_id) {
		$tabs = is_array($tabs) ? $tabs : [];
		if (self::can(absint($product_id))) $tabs['uupd'] = __('UUPD code', 'stackless-fluentcart-uupd-bridge');
		return $tabs;
	}

	public static function renderProductTab($key, $product_id, $config) {
		if ($key === 'uupd' && self::can(absint($product_id))) self::render(absint($product_id), $config);
	}

	public static function saveProductSettings($product_id, $config, $posted) {
		$posted = is_array($posted) ? $posted : [];
		$input = isset($posted['uupd']) && is_array($posted['uupd']) ? $posted['uupd'] : [];
		$defaults = self::defaults(absint($product_id), $config);
		// GT passes this form unslashed already.
		$settings = self::sanitizeSettings($input, $defaults);
		unset($settings['slug'], $settings['version'], $settings['type']);
		// WordPress unslashes metadata on write; preserve PHP namespace separators.
		update_post_meta(absint($product_id), self::META, wp_slash($settings));
	}

	public static function saveProblems($problems, $product_id) {
		$problems = is_array($problems) ? $problems : [];
		if (!isset($_POST['uupd']) || !is_array($_POST['uupd'])) {
			$problems[] = __('UUPD settings were not received. Reload the product licensing page before saving again.', 'stackless-fluentcart-uupd-bridge');
		} else {
			$input = wp_unslash($_POST['uupd']);
			foreach (Stackless_FluentCart_UUPD_Settings::identityDefaults() as $field => $default) {
				if (array_key_exists($field, $input) && Stackless_FluentCart_UUPD_Settings::sanitizeIdentityValue($field, $input[$field]) === null) {
					$problems[] = Stackless_FluentCart_UUPD_Settings::identityError($field);
				}
			}
			if (array_key_exists('append_previous_releases', $input) && Stackless_FluentCart_UUPD_Settings::sanitizeRetentionLimit($input['append_previous_releases'], true) === null) {
				$problems[] = Stackless_FluentCart_UUPD_Settings::retentionError();
			}
			if (($input['menu_placement'] ?? '') === 'submenu' && ($input['mode'] ?? '') !== 'inline'
				&& ($input['menu_parent'] ?? '') === 'custom' && !self::validCustomParent($input['menu_parent_custom'] ?? '')) {
				$problems[] = __('Enter a valid custom parent admin menu slug in the UUPD code generator.', 'stackless-fluentcart-uupd-bridge');
			}
		}
		return $problems;
	}

	private static function parentMenuOptions() {
		return ['options-general.php' => 'Settings', 'tools.php' => 'Tools', 'plugins.php' => 'Plugins', 'themes.php' => 'Appearance', 'index.php' => 'Dashboard', 'upload.php' => 'Media', 'edit.php' => 'Posts', 'custom' => 'Custom…'];
	}

	private static function parentMenuChoice($value) {
		// sanitize_key() strips the dot from built-in parent names such as tools.php.
		$value = is_string($value) ? $value : '';
		return array_key_exists($value, self::parentMenuOptions()) ? $value : 'options-general.php';
	}

	private static function validCustomParent($value) {
		if (!is_string($value)) return false;
		$value = trim($value);
		// A menu slug or relative admin identifier, e.g. edit.php?post_type=book.
		// No URL, traversal, whitespace, fragments, or the UUPD top-level sentinel.
		return strlen($value) <= 180 && $value !== 'top_level' && strpos($value, '..') === false
			&& preg_match('~^[A-Za-z0-9_.-]+(?:/[A-Za-z0-9_.-]+)*(?:\?[A-Za-z0-9_-]+=[A-Za-z0-9_.-]+(?:&[A-Za-z0-9_-]+=[A-Za-z0-9_.-]+)*)?$~D', $value);
	}

	private static function defaults($product_id, $product_config = []) {
		$config_class = 'GTExtensionsFluentCart\\Modules\\SoftwareLicensing\\ProductConfig';
		$config = class_exists($config_class) ? $config_class::read($product_id) : [];
		if (is_array($product_config)) $config = array_merge($config, $product_config);
		$name = (string) get_the_title($product_id);
		$slug = (string) ($config['slug'] ?? '');
		// Keep inherited fields empty in product metadata. Never persist a copy
		// of the global value, so later global edits reach inheriting products.
		$defaults = array_fill_keys(array_keys(Stackless_FluentCart_UUPD_Settings::identityDefaults()), '') + [
			'append_previous_releases' => '',
			'slug' => $slug,
			'version' => (string) (($config['version'] ?? '') ?: '1.0.0'),
			'license_key_transport' => class_exists('Stackless_FluentCart_UUPD_Settings') && Stackless_FluentCart_UUPD_Settings::get('generator_transport') === 'header' ? 'header' : 'query',
			'type' => (string) (($config['software_type'] ?? '') ?: 'plugin'),
			'mode' => 'both',
			'menu_placement' => 'submenu',
			'menu_parent' => 'options-general.php',
			'menu_parent_custom' => '',
			'menu_slug' => sanitize_title($slug ?: $name) . '-license',
			'menu_title' => $name . ' License',
			'page_title' => $name . ' License Settings',
			'return_path' => '',
			'updater_path' => 'inc/updater.php',
			'ui_path' => 'inc/class-uupd-license-ui.php',
		];
		$saved = get_post_meta($product_id, self::META, true);
		if (is_array($saved)) {
			unset($saved['slug'], $saved['version'], $saved['type']);
			return array_merge($defaults, self::sanitizeSettings($saved, $defaults));
		}
		return $defaults;
	}

	public static function render($product_id, $product_config = []) {
		$product_id = absint($product_id);
		if (!self::can($product_id)) wp_die(esc_html__('You cannot generate code for this FluentCart product.', 'stackless-fluentcart-uupd-bridge'), '', ['response' => 403]);
		$values = self::defaults($product_id, $product_config);
		$nonce = wp_create_nonce(self::AJAX . '_' . $product_id);
		$global = Stackless_FluentCart_UUPD_Settings::get();
		$identity_fields = Stackless_FluentCart_UUPD_Settings::identityLabels();
		$fields = $identity_fields + [
			'slug' => __('GT Extensions software slug', 'stackless-fluentcart-uupd-bridge'),
			'version' => __('Current version', 'stackless-fluentcart-uupd-bridge'),
			'license_key_transport' => __('Updater license-key transport', 'stackless-fluentcart-uupd-bridge'),
			'type' => __('Software type', 'stackless-fluentcart-uupd-bridge'),
			'mode' => __('License UI', 'stackless-fluentcart-uupd-bridge'),
			'menu_placement' => __('License page placement', 'stackless-fluentcart-uupd-bridge'),
			'menu_parent' => __('Parent admin menu', 'stackless-fluentcart-uupd-bridge'),
			'menu_parent_custom' => __('Custom parent menu slug', 'stackless-fluentcart-uupd-bridge'),
			'menu_slug' => __('License menu slug', 'stackless-fluentcart-uupd-bridge'),
			'menu_title' => __('Menu title', 'stackless-fluentcart-uupd-bridge'),
			'page_title' => __('Page title', 'stackless-fluentcart-uupd-bridge'),
			'return_path' => __('Existing page return path', 'stackless-fluentcart-uupd-bridge'),
			'updater_path' => __('Updater include path', 'stackless-fluentcart-uupd-bridge'),
			'ui_path' => __('License UI include path', 'stackless-fluentcart-uupd-bridge'),
		];
		echo '<div class="gtfc-admin-panel gtfc-uupd-panel">';
		echo '<p>' . esc_html(sprintf(__('Generate client-side UUPD code for %s. Its software slug, version, and type are read from GT Extensions Software Licensing settings.', 'stackless-fluentcart-uupd-bridge'), get_the_title($product_id))) . '</p>';
		if (empty($values['slug'])) echo '<div class="notice notice-warning"><p>' . esc_html__('Set and save the Software slug in GT Extensions → Software Licensing → Updates before generating code.', 'stackless-fluentcart-uupd-bridge') . '</p></div>';
		echo '<h2>' . esc_html__('Append-mode release retention', 'stackless-fluentcart-uupd-bridge') . '</h2>';
		echo '<table class="form-table"><tbody><tr><th scope="row"><label for="stackless-fc-uupd-append-previous-releases">' . esc_html__('Previous releases to retain', 'stackless-fluentcart-uupd-bridge') . '</label></th><td>';
		echo '<input class="regular-text" name="uupd[append_previous_releases]" id="stackless-fc-uupd-append-previous-releases" type="text" value="' . esc_attr($values['append_previous_releases']) . '" placeholder="' . esc_attr($global['append_previous_releases']) . '" spellcheck="false" aria-describedby="stackless-fc-uupd-retention-help">';
		echo '<p class="description" id="stackless-fc-uupd-retention-help">' . esc_html(sprintf(__('Leave blank to inherit the global limit (%s), enter all to retain every release, or enter a whole number of previous releases to keep alongside the new one (0 = new version only).', 'stackless-fluentcart-uupd-bridge'), $global['append_previous_releases'])) . '</p>';
		echo '<p class="description">' . esc_html__('Only takes effect after a successful append-mode ZIP publish. Older managed downloads may no longer be available to customers. Manual or protected downloads and stored ZIP files are preserved. This setting does not change the generated client code.', 'stackless-fluentcart-uupd-bridge') . '</p>';
		echo '</td></tr></tbody></table>';
		echo '<div id="stackless-fluentcart-uupd-generator" data-product-id="' . esc_attr((string) $product_id) . '" data-nonce="' . esc_attr($nonce) . '"><table class="form-table"><tbody>';
		foreach ($fields as $field => $label) {
			$id = 'stackless-fc-uupd-' . $field;
			$value = $values[$field];
			$show_custom = $values['menu_parent'] === 'custom' && $values['menu_placement'] === 'submenu' && $values['mode'] !== 'inline';
			$row_attributes = $field === 'menu_parent_custom' ? ' id="stackless-fc-uupd-custom-parent-row"' . ($show_custom ? '' : ' hidden') : '';
			echo '<tr' . $row_attributes . '><th><label for="' . esc_attr($id) . '">' . esc_html($label) . '</label></th><td>';
			if (isset($identity_fields[$field])) {
				echo '<input class="regular-text code" name="uupd[' . esc_attr($field) . ']" id="' . esc_attr($id) . '" type="text" data-field="' . esc_attr($field) . '" value="' . esc_attr($value) . '" placeholder="' . esc_attr($global[$field]) . '" spellcheck="false">';
				echo '<p class="description">' . esc_html__('Leave blank to inherit the global default:', 'stackless-fluentcart-uupd-bridge') . ' <code>' . esc_html($global[$field]) . '</code></p>';
			} elseif ($field === 'type') {
				echo '<select id="' . esc_attr($id) . '" data-field="' . esc_attr($field) . '" disabled><option value="plugin"' . selected($value, 'plugin', false) . '>Plugin</option><option value="theme"' . selected($value, 'theme', false) . '>Theme</option></select>';
			} elseif ($field === 'mode') {
				echo '<select name="uupd[' . esc_attr($field) . ']" id="' . esc_attr($id) . '" data-field="' . esc_attr($field) . '"><option value="both"' . selected($value, 'both', false) . '>Admin page and inline box</option><option value="menu"' . selected($value, 'menu', false) . '>Admin page only</option><option value="inline"' . selected($value, 'inline', false) . '>Inline box only</option></select>';
			} elseif ($field === 'license_key_transport') {
				echo '<select name="uupd[' . esc_attr($field) . ']" id="' . esc_attr($id) . '" data-field="' . esc_attr($field) . '"><option value="query"' . selected($value, 'query', false) . '>Request parameter (key in URL)</option><option value="header"' . selected($value, 'header', false) . '>Authorization header (Bearer)</option></select>';
			} elseif ($field === 'menu_placement') {
				echo '<select name="uupd[' . esc_attr($field) . ']" id="' . esc_attr($id) . '" data-field="' . esc_attr($field) . '"><option value="submenu"' . selected($value, 'submenu', false) . '>Submenu</option><option value="top"' . selected($value, 'top', false) . '>Top-level menu</option><option value="existing"' . selected($value, 'existing', false) . '>Use an existing page</option></select>';
			} elseif ($field === 'menu_parent') {
				echo '<select name="uupd[' . esc_attr($field) . ']" id="' . esc_attr($id) . '" data-field="' . esc_attr($field) . '">';
				foreach (self::parentMenuOptions() as $key => $option) echo '<option value="' . esc_attr($key) . '"' . selected($value, $key, false) . '>' . esc_html($option) . '</option>';
				echo '</select>';
			} elseif ($field === 'slug' || $field === 'version') {
				echo '<input class="regular-text" id="' . esc_attr($id) . '" type="text" data-field="' . esc_attr($field) . '" value="' . esc_attr($value) . '" readonly aria-readonly="true">';
			} else {
				echo '<input class="regular-text" name="uupd[' . esc_attr($field) . ']" id="' . esc_attr($id) . '" type="text" data-field="' . esc_attr($field) . '" value="' . esc_attr($value) . '">';
			}
			if ($field === 'slug') echo '<p class="description">Automatically read from this product’s GT Extensions Software Licensing → Updates settings.</p>';
			if ($field === 'license_key_transport') echo '<p class="description">Controls how the updater sends the license key when requesting update metadata. It does not change the license UI activation requests.</p>';
			if ($field === 'menu_parent') echo '<p class="description">Used when the license page placement is Submenu. Select Custom to nest under another plugin menu.</p>';
			if ($field === 'menu_parent_custom') echo '<p class="description">Enter the parent menu slug from add_menu_page(), for example post-access-expiry-settings, or an admin identifier such as edit.php?post_type=book. Do not enter a full URL.</p>';
			if ($field === 'return_path') echo '<p class="description">For existing-page mode, use a complete admin-relative URL such as admin.php?page=my-settings#license.</p>';
			if ($field === 'updater_path' || $field === 'ui_path') echo '<p class="description">Path relative to the main plugin file directory.</p>';
			echo '</td></tr>';
		}
		echo '</tbody></table><p id="stackless-fc-uupd-help" class="description"></p>';
		foreach (['constants' => 'Part 1: constants', 'bootloader' => 'Part 2: includes and registration', 'inline' => 'Part 3: inline license box'] as $key => $label) {
			echo '<h2>' . esc_html($label) . '</h2><p><button type="button" class="button stackless-fc-uupd-copy" data-target="stackless-fc-uupd-output-' . esc_attr($key) . '">Copy</button> <span class="stackless-fc-uupd-status" aria-live="polite"></span></p><textarea readonly class="large-text code" id="stackless-fc-uupd-output-' . esc_attr($key) . '" rows="' . ($key === 'bootloader' ? '24' : '8') . '"></textarea>';
		}
		echo '</div>';
		echo '</div>';
	}

	public static function preview() {
		$product_id = absint($_POST['product_id'] ?? 0);
		check_ajax_referer(self::AJAX . '_' . $product_id, 'nonce');
		if (!self::can($product_id)) wp_send_json_error(__('Not permitted.', 'stackless-fluentcart-uupd-bridge'), 403);
		$config_class = 'GTExtensionsFluentCart\\Modules\\SoftwareLicensing\\ProductConfig';
		if (!class_exists($config_class)) wp_send_json_error(__('GT Extensions Software Licensing is not active.', 'stackless-fluentcart-uupd-bridge'), 503);
		$native = $config_class::read($product_id);
		$slug = sanitize_title((string) ($native['slug'] ?? ''));
		if ($slug === '') wp_send_json_error(__('Set and save the Software slug in GT Extensions → Software Licensing → Updates before generating code.', 'stackless-fluentcart-uupd-bridge'), 400);
		$global = Stackless_FluentCart_UUPD_Settings::get();
		$local = self::defaults($product_id, $native);
		$identity = [];
		foreach (Stackless_FluentCart_UUPD_Settings::identityDefaults() as $field => $default) {
			$raw = array_key_exists($field, $_POST) ? wp_unslash($_POST[$field]) : $local[$field];
			$value = Stackless_FluentCart_UUPD_Settings::sanitizeIdentityValue($field, $raw);
			if ($value === null) wp_send_json_error(Stackless_FluentCart_UUPD_Settings::identityError($field), 400);
			$identity[$field] = $value === '' ? $global[$field] : $value;
		}
		$vendor = $identity['vendor'];
		$updater_class = '\\' . $identity['updater_namespace'] . '\\' . $identity['updater_class'];
		$ui_class = '\\' . $identity['ui_namespace'] . '\\' . $identity['ui_class'];
		$type = ($native['software_type'] ?? 'plugin') === 'theme' ? 'theme' : 'plugin';
		$mode = sanitize_key(wp_unslash($_POST['mode'] ?? 'both'));
		$license_key_transport = sanitize_key(wp_unslash($_POST['license_key_transport'] ?? 'query')) === 'header' ? 'header' : 'query';
		$placement = sanitize_key(wp_unslash($_POST['menu_placement'] ?? 'submenu'));
		$parent = self::parentMenuChoice(wp_unslash($_POST['menu_parent'] ?? 'options-general.php'));
		$custom_parent = wp_unslash($_POST['menu_parent_custom'] ?? '');
		if (!in_array($mode, ['both', 'menu', 'inline'], true)) $mode = 'both';
		if (!in_array($placement, ['submenu', 'top', 'existing'], true)) $placement = 'submenu';
		if ($parent === 'custom' && $placement === 'submenu' && $mode !== 'inline') {
			if (!self::validCustomParent($custom_parent)) {
				wp_send_json_error(__('Enter a valid custom parent admin menu slug, for example post-access-expiry-settings.', 'stackless-fluentcart-uupd-bridge'), 400);
			}
			$parent = trim($custom_parent);
		}
		$menu_slug = sanitize_key(wp_unslash($_POST['menu_slug'] ?? ($slug . '-license')));
		$menu_title = sanitize_text_field(wp_unslash($_POST['menu_title'] ?? ''));
		$page_title = sanitize_text_field(wp_unslash($_POST['page_title'] ?? ''));
		$updater_path = self::safePath(wp_unslash($_POST['updater_path'] ?? 'inc/updater.php'), 'inc/updater.php');
		$ui_path = self::safePath(wp_unslash($_POST['ui_path'] ?? 'inc/class-uupd-license-ui.php'), 'inc/class-uupd-license-ui.php');
		$return_path = trim(sanitize_text_field(wp_unslash($_POST['return_path'] ?? '')));
		if ($mode === 'inline' || $placement === 'existing') {
			if (!preg_match('~^(?:admin|options-general|tools|plugins|themes|users|index|upload|edit)\.php\?page=[a-zA-Z0-9_-]+(?:#[a-zA-Z0-9_-]+)?$~', $return_path) || strpos($return_path, '..') !== false) wp_send_json_error(__('Enter a valid admin-relative return path for existing-page mode.', 'stackless-fluentcart-uupd-bridge'), 400);
			$placement = 'existing';
		}
		$client_version = sanitize_text_field((string) ($native['version'] ?? ''));
		if ($client_version === '') $client_version = '1.0.0';
		$base = 'UUPD_STACKLESS_' . strtoupper(preg_replace('/[^A-Za-z0-9_]/', '_', $vendor . '_' . $slug . '_' . $product_id));
		$base = preg_replace('/_+/', '_', $base);
		$q = static function($value) { return var_export($value, true); };
		$store = untrailingslashit(home_url('/'));
		$metadata = $store . '/wp-json/uupd/v1/metadata';
		$constants = "// Configuration: paste into the client plugin's main PHP file.\n";
		foreach (['VENDOR' => $vendor, 'VERSION' => $client_version, 'ITEM_ID' => max(1, $product_id), 'NAME' => (string) get_the_title($product_id), 'SLUG' => $slug, 'SERVER_BASE' => $store, 'METADATA_URL' => $metadata, 'MENU_SLUG' => ($menu_slug ?: $slug . '-license')] as $key => $value) $constants .= 'define( ' . $q($base . '_' . $key) . ', ' . $q($value) . " );\n";
		$constants .= "define( '" . $base . "_MAIN_FILE', __FILE__ );\n";
		$creates_menu = $placement !== 'existing' && $mode !== 'inline';
		$boot = "// Add after the generated constants in the client plugin's main PHP file.\n";
		$boot .= "add_action( 'plugins_loaded', static function () {\n";
		$boot .= "    require_once __DIR__ . " . $q('/' . $updater_path) . ";\n";
		$boot .= "    require_once __DIR__ . " . $q('/' . $ui_path) . ";\n\n";
		$boot .= "    " . $ui_class . "::register( [\n";
		foreach (['vendor' => 'VENDOR', 'slug' => 'SLUG', 'item_id' => 'ITEM_ID', 'plugin_name' => 'NAME', 'license_server' => 'SERVER_BASE', 'metadata_base' => 'METADATA_URL', 'menu_slug' => 'MENU_SLUG'] as $field => $key) $boot .= "        '" . $field . "' => " . $base . '_' . $key . ",\n";
		$boot .= "        'menu_parent' => " . ($creates_menu ? ($placement === 'top' ? "'top_level'" : $q($parent)) : 'false') . ",\n";
		if (!$creates_menu) $boot .= "        'return_url' => admin_url( " . $q($return_path) . " ),\n";
		$boot .= "        'page_title' => " . ($page_title !== '' ? $q($page_title) : $base . "_NAME . ' License Settings'") . ",\n";
		$boot .= "        'menu_title' => " . ($menu_title !== '' ? $q($menu_title) : $base . "_NAME . ' License'") . ",\n";
		$boot .= "        'capability' => 'manage_options',\n    ] );\n\n";
		$boot .= "    " . $updater_class . "::register( [\n";
		$boot .= "        'vendor' => " . $base . "_VENDOR,\n        'slug' => " . $base . "_SLUG,\n        'name' => " . $base . "_NAME,\n        'version' => " . $base . "_VERSION,\n        'mode' => 'json',\n        'server' => " . $base . "_METADATA_URL,\n        'license_key_transport' => " . var_export($license_key_transport, true) . ",\n";
		if ($type === 'theme') $boot .= "        'real_slug' => " . $base . "_SLUG,\n";
		else $boot .= "        'plugin_file' => plugin_basename( " . $base . "_MAIN_FILE ),\n";
		$boot .= "    ] );\n}, 1 );\n";
		$inline = $ui_class . '::render_box_for( ' . $base . "_SLUG, " . $base . "_VENDOR );\n";
		wp_send_json_success(['constants' => $constants, 'bootloader' => $boot, 'inline' => $inline, 'help' => 'Constants go in the client plugin main file. The bootloader loads the two include files and registers licensing/updates. The selected key transport applies to updater metadata requests. Put the inline snippet inside the settings-page callback where the license box should appear.']);
	}

	private static function sanitizeSettings($input, $defaults) {
		$input = is_array($input) ? $input : [];
		$parent = self::parentMenuChoice($input['menu_parent'] ?? $defaults['menu_parent']);
		$custom_parent = $input['menu_parent_custom'] ?? ($defaults['menu_parent_custom'] ?? '');
		$identity = [];
		foreach (Stackless_FluentCart_UUPD_Settings::identityDefaults() as $field => $default) {
			$value = Stackless_FluentCart_UUPD_Settings::sanitizeIdentityValue($field, array_key_exists($field, $input) ? $input[$field] : ($defaults[$field] ?? ''));
			$identity[$field] = $value === null ? ($defaults[$field] ?? '') : $value;
		}
		$limit = Stackless_FluentCart_UUPD_Settings::sanitizeRetentionLimit(array_key_exists('append_previous_releases', $input) ? $input['append_previous_releases'] : ($defaults['append_previous_releases'] ?? ''), true);
		return $identity + [
			'append_previous_releases' => $limit ?? ($defaults['append_previous_releases'] ?? ''),
			'slug' => sanitize_title(sanitize_text_field($input['slug'] ?? $defaults['slug'])),
			'version' => sanitize_text_field($input['version'] ?? $defaults['version']),
			'license_key_transport' => ($input['license_key_transport'] ?? $defaults['license_key_transport']) === 'header' ? 'header' : 'query',
			'type' => ($input['type'] ?? $defaults['type']) === 'theme' ? 'theme' : 'plugin',
			'mode' => in_array(($input['mode'] ?? $defaults['mode']), ['both', 'menu', 'inline'], true) ? ($input['mode'] ?? $defaults['mode']) : $defaults['mode'],
			'menu_placement' => in_array(($input['menu_placement'] ?? $defaults['menu_placement']), ['submenu', 'top', 'existing'], true) ? ($input['menu_placement'] ?? $defaults['menu_placement']) : $defaults['menu_placement'],
			'menu_parent' => $parent,
			'menu_parent_custom' => is_string($custom_parent) ? substr(trim(sanitize_text_field($custom_parent)), 0, 180) : '',
			'menu_slug' => sanitize_key($input['menu_slug'] ?? $defaults['menu_slug']),
			'menu_title' => sanitize_text_field($input['menu_title'] ?? $defaults['menu_title']),
			'page_title' => sanitize_text_field($input['page_title'] ?? $defaults['page_title']),
			'return_path' => trim(sanitize_text_field($input['return_path'] ?? $defaults['return_path'])),
			'updater_path' => self::safePath($input['updater_path'] ?? $defaults['updater_path'], $defaults['updater_path']),
			'ui_path' => self::safePath($input['ui_path'] ?? $defaults['ui_path'], $defaults['ui_path']),
		];
	}

	private static function safePath($path, $fallback) {
		$path = trim(str_replace('\\', '/', (string) $path));
		if ($path === '' || strpos($path, '/') === 0 || strpos($path, '..') !== false || !preg_match('~^[A-Za-z0-9_./-]+\.php$~', $path)) return $fallback;
		return $path;
	}
}
