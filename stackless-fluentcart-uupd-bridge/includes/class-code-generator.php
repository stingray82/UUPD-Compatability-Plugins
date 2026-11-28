<?php
/** UUPD client code generator attached to Stackless FluentCart products. */
defined('ABSPATH') || exit;

final class Stackless_FluentCart_UUPD_Code_Generator {
	const PAGE = 'stackless-fluentcart-uupd-generator';
	const AJAX = 'stackless_fluentcart_uupd_preview';

	public static function boot() {
		add_filter('fluent_cart/product_admin_items', [__CLASS__, 'productMenu'], 40, 2);
		add_action('admin_menu', [__CLASS__, 'adminPage']);
		add_action('wp_ajax_' . self::AJAX, [__CLASS__, 'preview']);
	}

	private static function can($product_id) {
		return $product_id > 0 && get_post_type($product_id) === 'fluent-products'
			&& current_user_can('manage_options') && current_user_can('edit_post', $product_id);
	}

	public static function url($product_id) {
		return add_query_arg(['page' => self::PAGE, 'product_id' => absint($product_id)], admin_url('admin.php'));
	}

	public static function productMenu($items, $context = []) {
		$items = is_array($items) ? $items : [];
		$product_id = absint(is_array($context) ? ($context['product_id'] ?? 0) : 0);
		if (self::can($product_id)) {
			$items['stackless_uupd_generator'] = [
				'label' => __('UUPD code generator', 'stackless-fluentcart-uupd-bridge'),
				'link' => self::url($product_id),
			];
		}
		return $items;
	}

	public static function adminPage() {
		$hook = add_submenu_page(null, __('UUPD code generator', 'stackless-fluentcart-uupd-bridge'), __('UUPD code generator', 'stackless-fluentcart-uupd-bridge'), 'read', self::PAGE, [__CLASS__, 'render']);
		if ($hook) add_action('load-' . $hook, static function () {
			$product_id = absint($_GET['product_id'] ?? 0); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			if (!self::can($product_id)) wp_die(esc_html__('You cannot generate code for this FluentCart product.', 'stackless-fluentcart-uupd-bridge'), '', ['response' => 403]);
			global $title;
			$title = __('UUPD code generator', 'stackless-fluentcart-uupd-bridge');
		});
	}

	private static function defaults($product_id) {
		$config_class = 'GTExtensionsFluentCart\\Modules\\SoftwareLicensing\\ProductConfig';
		$config = class_exists($config_class) ? $config_class::read($product_id) : [];
		$name = (string) get_the_title($product_id);
		$slug = (string) ($config['slug'] ?? '');
		return [
			'vendor' => 'fluentcart',
			'slug' => $slug,
			'version' => (string) (($config['version'] ?? '') ?: '1.0.0'),
			'license_key_transport' => class_exists('Stackless_FluentCart_UUPD_Settings') && Stackless_FluentCart_UUPD_Settings::get('generator_transport') === 'header' ? 'header' : 'query',
			'type' => (string) (($config['software_type'] ?? '') ?: 'plugin'),
			'mode' => 'both',
			'menu_placement' => 'submenu',
			'menu_parent' => 'options-general.php',
			'menu_slug' => sanitize_title($slug ?: $name) . '-license',
			'menu_title' => $name . ' License',
			'page_title' => $name . ' License Settings',
			'return_path' => '',
			'updater_path' => 'inc/updater.php',
			'ui_path' => 'inc/class-uupd-license-ui.php',
		];
	}

	public static function render() {
		$product_id = absint($_GET['product_id'] ?? 0); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if (!self::can($product_id)) wp_die(esc_html__('You cannot generate code for this FluentCart product.', 'stackless-fluentcart-uupd-bridge'), '', ['response' => 403]);
		$values = self::defaults($product_id);
		$nonce = wp_create_nonce(self::AJAX . '_' . $product_id);
		$fields = [
			'vendor' => __('Vendor / namespace', 'stackless-fluentcart-uupd-bridge'),
			'slug' => __('UUPD software slug', 'stackless-fluentcart-uupd-bridge'),
			'version' => __('Current version', 'stackless-fluentcart-uupd-bridge'),
			'license_key_transport' => __('Updater license-key transport', 'stackless-fluentcart-uupd-bridge'),
			'type' => __('Software type', 'stackless-fluentcart-uupd-bridge'),
			'mode' => __('License UI', 'stackless-fluentcart-uupd-bridge'),
			'menu_placement' => __('License page placement', 'stackless-fluentcart-uupd-bridge'),
			'menu_parent' => __('Parent admin menu', 'stackless-fluentcart-uupd-bridge'),
			'menu_slug' => __('License menu slug', 'stackless-fluentcart-uupd-bridge'),
			'menu_title' => __('Menu title', 'stackless-fluentcart-uupd-bridge'),
			'page_title' => __('Page title', 'stackless-fluentcart-uupd-bridge'),
			'return_path' => __('Existing page return path', 'stackless-fluentcart-uupd-bridge'),
			'updater_path' => __('Updater include path', 'stackless-fluentcart-uupd-bridge'),
			'ui_path' => __('License UI include path', 'stackless-fluentcart-uupd-bridge'),
		];
		echo '<div class="wrap"><h1>' . esc_html__('FluentCart UUPD code generator', 'stackless-fluentcart-uupd-bridge') . '</h1>';
		echo '<p>' . esc_html(sprintf(__('Generate client-side UUPD code for %s. The software slug must match this FluentCart product.', 'stackless-fluentcart-uupd-bridge'), get_the_title($product_id))) . '</p>';
		if (empty($values['slug'])) echo '<div class="notice notice-warning"><p>' . esc_html__('Set and save the product software slug in its Software Licensing settings before copying generated code.', 'stackless-fluentcart-uupd-bridge') . '</p></div>';
		echo '<div id="stackless-fluentcart-uupd-generator" data-product-id="' . esc_attr((string) $product_id) . '" data-nonce="' . esc_attr($nonce) . '"><table class="form-table"><tbody>';
		foreach ($fields as $field => $label) {
			$id = 'stackless-fc-uupd-' . $field;
			$value = $values[$field];
			echo '<tr><th><label for="' . esc_attr($id) . '">' . esc_html($label) . '</label></th><td>';
			if ($field === 'type') {
				echo '<select id="' . esc_attr($id) . '" data-field="' . esc_attr($field) . '"><option value="plugin"' . selected($value, 'plugin', false) . '>Plugin</option><option value="theme"' . selected($value, 'theme', false) . '>Theme</option></select>';
			} elseif ($field === 'mode') {
				echo '<select id="' . esc_attr($id) . '" data-field="' . esc_attr($field) . '"><option value="both">Admin page and inline box</option><option value="menu">Admin page only</option><option value="inline">Inline box only</option></select>';
			} elseif ($field === 'license_key_transport') {
				echo '<select id="' . esc_attr($id) . '" data-field="' . esc_attr($field) . '"><option value="query"' . selected($value, 'query', false) . '>Request parameter (key in URL)</option><option value="header"' . selected($value, 'header', false) . '>Authorization header (Bearer)</option></select>';
			} elseif ($field === 'menu_placement') {
				echo '<select id="' . esc_attr($id) . '" data-field="' . esc_attr($field) . '"><option value="submenu">Submenu</option><option value="top">Top-level menu</option><option value="existing">Use an existing page</option></select>';
			} elseif ($field === 'menu_parent') {
				echo '<select id="' . esc_attr($id) . '" data-field="' . esc_attr($field) . '">';
				foreach (['options-general.php' => 'Settings', 'tools.php' => 'Tools', 'plugins.php' => 'Plugins', 'themes.php' => 'Appearance', 'index.php' => 'Dashboard', 'upload.php' => 'Media', 'edit.php' => 'Posts'] as $key => $option) echo '<option value="' . esc_attr($key) . '"' . selected($value, $key, false) . '>' . esc_html($option) . '</option>';
				echo '</select>';
			} else {
				echo '<input class="regular-text" id="' . esc_attr($id) . '" type="text" data-field="' . esc_attr($field) . '" value="' . esc_attr($value) . '">';
			}
			if ($field === 'slug') echo '<p class="description">Use the exact slug saved in the FluentCart product licensing settings.</p>';
			if ($field === 'license_key_transport') echo '<p class="description">Controls how the updater sends the license key when requesting update metadata. It does not change the license UI activation requests.</p>';
			if ($field === 'return_path') echo '<p class="description">For existing-page mode, use a complete admin-relative URL such as admin.php?page=my-settings#license.</p>';
			if ($field === 'updater_path' || $field === 'ui_path') echo '<p class="description">Path relative to the main plugin file directory.</p>';
			echo '</td></tr>';
		}
		echo '</tbody></table><p id="stackless-fc-uupd-help" class="description"></p>';
		foreach (['constants' => 'Part 1: constants', 'bootloader' => 'Part 2: includes and registration', 'inline' => 'Part 3: inline license box'] as $key => $label) {
			echo '<h2>' . esc_html($label) . '</h2><p><button type="button" class="button stackless-fc-uupd-copy" data-target="stackless-fc-uupd-output-' . esc_attr($key) . '">Copy</button> <span class="stackless-fc-uupd-status" aria-live="polite"></span></p><textarea readonly class="large-text code" id="stackless-fc-uupd-output-' . esc_attr($key) . '" rows="' . ($key === 'bootloader' ? '24' : '8') . '"></textarea>';
		}
		echo '</div><p><a class="button" href="' . esc_url(admin_url('admin.php?page=gtfc-software-licensing&product_id=' . $product_id)) . '">' . esc_html__('Back to product licensing settings', 'stackless-fluentcart-uupd-bridge') . '</a></p>';
		?>
		<script>
		jQuery(function($){
			const root=$('#stackless-fluentcart-uupd-generator'), fields=root.find('[data-field]');
			function refresh(){
				const data={action:<?php echo wp_json_encode(self::AJAX); ?>,product_id:root.data('product-id'),nonce:root.data('nonce')};
				fields.each(function(){data[$(this).data('field')]=$(this).val()});
				$.post(ajaxurl,data,function(response){
					if(!response||!response.success){$('#stackless-fc-uupd-help').text(response&&response.data?response.data:'Code preview failed.');return}
					['constants','bootloader','inline'].forEach(function(key){$('#stackless-fc-uupd-output-'+key).val(response.data[key]||'')});
					$('#stackless-fc-uupd-help').text(response.data.help||'');
				}).fail(function(){$('#stackless-fc-uupd-help').text('Code preview failed. Reload the page and try again.')});
			}
			fields.on('input change',refresh);refresh();
			root.on('click','.stackless-fc-uupd-copy',async function(){const button=$(this),target=document.getElementById(button.data('target'));try{await navigator.clipboard.writeText(target.value);button.nextAll('.stackless-fc-uupd-status').first().text('Copied')}catch(e){target.focus();target.select();button.nextAll('.stackless-fc-uupd-status').first().text('Press Ctrl+C to copy')}});
		});
		</script>
		<?php
		echo '</div>';
	}

	public static function preview() {
		$product_id = absint($_POST['product_id'] ?? 0);
		check_ajax_referer(self::AJAX . '_' . $product_id, 'nonce');
		if (!self::can($product_id)) wp_send_json_error(__('Not permitted.', 'stackless-fluentcart-uupd-bridge'), 403);
		$config_class = 'GTExtensionsFluentCart\\Modules\\SoftwareLicensing\\ProductConfig';
		if (!class_exists($config_class)) wp_send_json_error(__('Stackless FluentCart Software Licensing is not active.', 'stackless-fluentcart-uupd-bridge'), 503);
		$native = $config_class::read($product_id);
		$slug = sanitize_title(sanitize_text_field(wp_unslash($_POST['slug'] ?? '')));
		if ($slug === '' || $slug !== (string) $native['slug']) wp_send_json_error(__('Save the matching FluentCart software slug before generating code.', 'stackless-fluentcart-uupd-bridge'), 400);
		$vendor = sanitize_key(str_replace('-', '_', sanitize_text_field(wp_unslash($_POST['vendor'] ?? 'fluentcart')))) ?: 'fluentcart';
		$type = sanitize_key(wp_unslash($_POST['type'] ?? 'plugin')) === 'theme' ? 'theme' : 'plugin';
		$mode = sanitize_key(wp_unslash($_POST['mode'] ?? 'both'));
		$license_key_transport = sanitize_key(wp_unslash($_POST['license_key_transport'] ?? 'query')) === 'header' ? 'header' : 'query';
		$placement = sanitize_key(wp_unslash($_POST['menu_placement'] ?? 'submenu'));
		$parent = sanitize_key(wp_unslash($_POST['menu_parent'] ?? 'options-general.php'));
		$allowed_parents = ['options-general.php', 'tools.php', 'plugins.php', 'themes.php', 'index.php', 'upload.php', 'edit.php'];
		if (!in_array($parent, $allowed_parents, true)) $parent = 'options-general.php';
		if (!in_array($mode, ['both', 'menu', 'inline'], true)) $mode = 'both';
		if (!in_array($placement, ['submenu', 'top', 'existing'], true)) $placement = 'submenu';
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
		$client_version = sanitize_text_field(wp_unslash($_POST['version'] ?? $native['version']));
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
		$boot .= "    \\UUPD\\UI\\License\\V1\\UUPD_License_UI::register( [\n";
		foreach (['vendor' => 'VENDOR', 'slug' => 'SLUG', 'item_id' => 'ITEM_ID', 'plugin_name' => 'NAME', 'license_server' => 'SERVER_BASE', 'metadata_base' => 'METADATA_URL', 'menu_slug' => 'MENU_SLUG'] as $field => $key) $boot .= "        '" . $field . "' => " . $base . '_' . $key . ",\n";
		$boot .= "        'menu_parent' => " . ($creates_menu ? ($placement === 'top' ? "'top_level'" : $q($parent)) : 'false') . ",\n";
		if (!$creates_menu) $boot .= "        'return_url' => admin_url( " . $q($return_path) . " ),\n";
		$boot .= "        'page_title' => " . ($page_title !== '' ? $q($page_title) : $base . "_NAME . ' License Settings'") . ",\n";
		$boot .= "        'menu_title' => " . ($menu_title !== '' ? $q($menu_title) : $base . "_NAME . ' License'") . ",\n";
		$boot .= "        'capability' => 'manage_options',\n    ] );\n\n";
		$boot .= "    \\UUPD\\V2\\UUPD_Updater_V2::register( [\n";
		$boot .= "        'vendor' => " . $base . "_VENDOR,\n        'slug' => " . $base . "_SLUG,\n        'name' => " . $base . "_NAME,\n        'version' => " . $base . "_VERSION,\n        'mode' => 'json',\n        'server' => " . $base . "_METADATA_URL,\n        'license_key_transport' => " . var_export($license_key_transport, true) . ",\n";
		if ($type === 'theme') $boot .= "        'real_slug' => " . $base . "_SLUG,\n";
		else $boot .= "        'plugin_file' => plugin_basename( " . $base . "_MAIN_FILE ),\n";
		$boot .= "    ] );\n}, 1 );\n";
		$inline = '\\UUPD\\UI\\License\\V1\\UUPD_License_UI::render_box_for( ' . $base . "_SLUG, " . $base . "_VENDOR );\n";
		wp_send_json_success(['constants' => $constants, 'bootloader' => $boot, 'inline' => $inline, 'help' => 'Constants go in the client plugin main file. The bootloader loads the two include files and registers licensing/updates. The selected key transport applies to updater metadata requests. Put the inline snippet inside the settings-page callback where the license box should appear.']);
	}

	private static function safePath($path, $fallback) {
		$path = trim(str_replace('\\', '/', (string) $path));
		if ($path === '' || strpos($path, '/') === 0 || strpos($path, '..') !== false || !preg_match('~^[A-Za-z0-9_./-]+\.php$~', $path)) return $fallback;
		return $path;
	}
}
