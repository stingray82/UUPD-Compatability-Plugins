<?php
/** Admin settings for UUPD key transport and generated updater defaults. */
defined('ABSPATH') || exit;

final class Stackless_FluentCart_UUPD_Settings {
	const OPTION = 'stackless_fluentcart_uupd_settings';

	public static function boot() {
		add_action('admin_menu', [__CLASS__, 'menu']);
		add_action('admin_init', [__CLASS__, 'register']);
	}

	public static function defaults() {
		return array_merge(['metadata_transport' => 'both', 'generator_transport' => 'query', 'append_previous_releases' => 'all'], self::identityDefaults());
	}

	public static function identityDefaults() {
		return [
			'vendor' => 'fluentcart',
			'updater_namespace' => 'UUPD\\V2',
			'updater_class' => 'UUPD_Updater_V2',
			'ui_namespace' => 'UUPD\\UI\\License\\V1',
			'ui_class' => 'UUPD_License_UI',
		];
	}

	public static function identityLabels() {
		return [
			'vendor' => __('Vendor', 'stackless-fluentcart-uupd-bridge'),
			'updater_namespace' => __('Updater namespace', 'stackless-fluentcart-uupd-bridge'),
			'updater_class' => __('Updater class name', 'stackless-fluentcart-uupd-bridge'),
			'ui_namespace' => __('License UI namespace', 'stackless-fluentcart-uupd-bridge'),
			'ui_class' => __('License UI class name', 'stackless-fluentcart-uupd-bridge'),
		];
	}

	// An empty value means inherit/reset; null means invalid. Do not use
	// sanitize_key() on PHP names: their case and backslashes must survive.
	public static function sanitizeIdentityValue($field, $value) {
		if (!is_string($value)) return null;
		$value = trim($value);
		if ($value === '') return '';
		if ($field === 'vendor') {
			return preg_match('/^[A-Za-z0-9_-]+$/D', $value) ? strtolower(str_replace('-', '_', $value)) : null;
		}
		if ($field === 'updater_namespace' || $field === 'ui_namespace') {
			// Accept a namespace with or without its leading PHP qualifier.
			if ($value[0] === '\\') $value = substr($value, 1);
			$parts = explode('\\', $value);
		} else {
			$parts = [$value];
		}
		foreach ($parts as $part) {
			if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $part)) return null;
		}
		return $value;
	}

	public static function identityError($field) {
		$labels = self::identityLabels();
		if ($field === 'vendor') return __('Enter a valid vendor using letters, numbers, underscores or hyphens.', 'stackless-fluentcart-uupd-bridge');
		if ($field === 'updater_namespace' || $field === 'ui_namespace') {
			return sprintf(__('Enter a valid %s using PHP namespace segments separated by backslashes, without the namespace keyword or semicolon.', 'stackless-fluentcart-uupd-bridge'), $labels[$field]);
		}
		return sprintf(__('Enter a valid %s without a namespace, beginning with a letter or underscore and containing only letters, numbers and underscores.', 'stackless-fluentcart-uupd-bridge'), $labels[$field]);
	}

	/** Canonical values: all, a non-negative integer string, or an empty override. */
	public static function sanitizeRetentionLimit($value, $allow_inherit = false) {
		if (!is_string($value) && !is_int($value)) return null;
		$value = strtolower(trim((string) $value));
		if ($value === '') return $allow_inherit ? '' : 'all';
		if ($value === 'all') return 'all';
		if (!preg_match('/^[0-9]+$/D', $value)) return null;
		$value = ltrim($value, '0') ?: '0';
		$max = (string) PHP_INT_MAX;
		if (strlen($value) > strlen($max) || (strlen($value) === strlen($max) && strcmp($value, $max) > 0)) return null;
		return $value;
	}

	public static function retentionError() {
		return __('Enter all or a non-negative whole number for previous release retention.', 'stackless-fluentcart-uupd-bridge');
	}

	/** Empty product values inherit dynamically; all is an explicit unlimited override. */
	public static function productRetentionOverride($product_id) {
		$saved = get_post_meta($product_id, Stackless_FluentCart_UUPD_Code_Generator::META, true);
		return self::sanitizeRetentionLimit(is_array($saved) && array_key_exists('append_previous_releases', $saved) ? $saved['append_previous_releases'] : '', true) ?? '';
	}

	public static function releaseRetention($product_id) {
		$override = self::productRetentionOverride($product_id);
		return $override === '' ? self::get('append_previous_releases') : $override;
	}

	public static function get($key = null) {
		$settings = wp_parse_args(get_option(self::OPTION, []), self::defaults());
		$settings['metadata_transport'] = in_array($settings['metadata_transport'], ['both', 'header', 'parameter'], true) ? $settings['metadata_transport'] : 'both';
		$settings['generator_transport'] = $settings['generator_transport'] === 'header' ? 'header' : 'query';
		$settings['append_previous_releases'] = self::sanitizeRetentionLimit($settings['append_previous_releases']) ?? 'all';
		foreach (self::identityDefaults() as $field => $default) {
			$value = self::sanitizeIdentityValue($field, $settings[$field]);
			$settings[$field] = ($value !== null && $value !== '') ? $value : $default;
		}
		return $key === null ? $settings : ($settings[$key] ?? null);
	}

	public static function menu() {
		add_options_page(__('Stackless UUPD Bridge', 'stackless-fluentcart-uupd-bridge'), __('Stackless UUPD Bridge', 'stackless-fluentcart-uupd-bridge'), 'manage_options', 'stackless-fluentcart-uupd-settings', [__CLASS__, 'render']);
	}

	public static function register() {
		register_setting('stackless_fluentcart_uupd_settings_group', self::OPTION, [
			'type' => 'array',
			'sanitize_callback' => [__CLASS__, 'sanitize'],
			'default' => self::defaults(),
		]);
	}

	public static function sanitize($input) {
		$input = is_array($input) ? $input : [];
		$settings = [
			'metadata_transport' => in_array(($input['metadata_transport'] ?? ''), ['both', 'header', 'parameter'], true) ? $input['metadata_transport'] : 'both',
			'generator_transport' => ($input['generator_transport'] ?? '') === 'header' ? 'header' : 'query',
		];
		$previous = self::get();
		$limit = array_key_exists('append_previous_releases', $input) ? self::sanitizeRetentionLimit($input['append_previous_releases']) : $previous['append_previous_releases'];
		if ($limit === null) {
			add_settings_error(self::OPTION, 'invalid_append_previous_releases', self::retentionError());
			$limit = $previous['append_previous_releases'];
		}
		$settings['append_previous_releases'] = $limit;
		foreach (self::identityDefaults() as $field => $default) {
			if (!array_key_exists($field, $input)) {
				$settings[$field] = $previous[$field];
				continue;
			}
			$value = self::sanitizeIdentityValue($field, $input[$field]);
			if ($value === null) {
				add_settings_error(self::OPTION, 'invalid_' . $field, self::identityError($field));
				$settings[$field] = $previous[$field];
			} else {
				$settings[$field] = $value === '' ? $default : $value;
			}
		}
		return $settings;
	}

	public static function render() {
		if (!current_user_can('manage_options')) return;
		$settings = self::get();
		echo '<div class="wrap"><h1>' . esc_html__('Stackless FluentCart UUPD Bridge', 'stackless-fluentcart-uupd-bridge') . '</h1>';
		echo '<p>' . esc_html__('Control license-key transport, append-mode release retention and global code generator defaults.', 'stackless-fluentcart-uupd-bridge') . '</p>';
		echo '<form method="post" action="options.php">';
		settings_fields('stackless_fluentcart_uupd_settings_group');
		echo '<table class="form-table"><tbody>';
		echo '<tr><th scope="row"><label for="stackless-uupd-metadata-transport">' . esc_html__('Accepted update metadata key transport', 'stackless-fluentcart-uupd-bridge') . '</label></th><td><select id="stackless-uupd-metadata-transport" name="' . esc_attr(self::OPTION) . '[metadata_transport]">';
		foreach (['both' => __('Header or request parameter (backwards compatible)', 'stackless-fluentcart-uupd-bridge'), 'header' => __('Header only (Authorization: Bearer)', 'stackless-fluentcart-uupd-bridge'), 'parameter' => __('Request parameter only (key/license_key)', 'stackless-fluentcart-uupd-bridge')] as $value => $label) {
			echo '<option value="' . esc_attr($value) . '"' . selected($settings['metadata_transport'], $value, false) . '>' . esc_html($label) . '</option>';
		}
		echo '</select><p class="description">' . esc_html__('This setting applies to /metadata update checks. License activation, deactivation and check calls continue to accept their JSON license_key body used by the UUPD license UI.', 'stackless-fluentcart-uupd-bridge') . '</p></td></tr>';
		echo '<tr><th scope="row"><label for="stackless-uupd-generator-transport">' . esc_html__('Code generator default', 'stackless-fluentcart-uupd-bridge') . '</label></th><td><select id="stackless-uupd-generator-transport" name="' . esc_attr(self::OPTION) . '[generator_transport]">';
		foreach (['query' => __('Request parameter (key in URL)', 'stackless-fluentcart-uupd-bridge'), 'header' => __('Authorization header (Bearer)', 'stackless-fluentcart-uupd-bridge')] as $value => $label) {
			echo '<option value="' . esc_attr($value) . '"' . selected($settings['generator_transport'], $value, false) . '>' . esc_html($label) . '</option>';
		}
		echo '</select><p class="description">' . esc_html__('The product code generator also lets you change this per generated client.', 'stackless-fluentcart-uupd-bridge') . '</p></td></tr>';
		echo '</tbody></table>';
		echo '<h2>' . esc_html__('Append-mode release retention', 'stackless-fluentcart-uupd-bridge') . '</h2>';
		echo '<table class="form-table"><tbody><tr><th scope="row"><label for="stackless-uupd-append-previous-releases">' . esc_html__('Previous releases to retain', 'stackless-fluentcart-uupd-bridge') . '</label></th><td>';
		echo '<input class="regular-text" type="text" id="stackless-uupd-append-previous-releases" name="' . esc_attr(self::OPTION) . '[append_previous_releases]" value="' . esc_attr($settings['append_previous_releases']) . '" placeholder="all" spellcheck="false" aria-describedby="stackless-uupd-retention-help">';
		echo '<p class="description" id="stackless-uupd-retention-help">' . esc_html__('Enter all (default) to keep every release, or a whole number of previous releases to keep in addition to the newly uploaded version. For example, 3 keeps the new version and the three highest previous versions; 0 keeps only the new version. Products can override this setting.', 'stackless-fluentcart-uupd-bridge') . '</p>';
		echo '<p class="description">' . esc_html__('Applied after successful ZIP publishing in append mode, not when saving settings or updating details only. Older managed releases are removed from the available release history and product downloads, which can affect customers entitled to older versions. Manual or protected downloads and stored ZIP files are preserved.', 'stackless-fluentcart-uupd-bridge') . '</p>';
		echo '</td></tr></tbody></table>';
		echo '<h2>' . esc_html__('Global code generator defaults', 'stackless-fluentcart-uupd-bridge') . '</h2>';
		echo '<p>' . esc_html__('Products inherit these values automatically unless they have an individual override in their UUPD code tab. Leave a global field empty to restore its original default. Existing saved product vendors are retained as overrides; clear them on the product to inherit the global vendor.', 'stackless-fluentcart-uupd-bridge') . '</p>';
		$descriptions = [
			'vendor' => __('UUPD vendor identity, for example rup. Use the same vendor for the updater and license UI.', 'stackless-fluentcart-uupd-bridge'),
			'updater_namespace' => __('Match the namespace declaration in updater.php, for example RUP\\Updater.', 'stackless-fluentcart-uupd-bridge'),
			'updater_class' => __('Match the updater class name without its namespace, for example Updater_V2.', 'stackless-fluentcart-uupd-bridge'),
			'ui_namespace' => __('Match the namespace declaration in class-uupd-license-ui.php.', 'stackless-fluentcart-uupd-bridge'),
			'ui_class' => __('Match the license UI class name without its namespace.', 'stackless-fluentcart-uupd-bridge'),
		];
		$defaults = self::identityDefaults();
		echo '<table class="form-table"><tbody>';
		foreach (self::identityLabels() as $field => $label) {
			$id = 'stackless-uupd-global-' . $field;
			echo '<tr><th scope="row"><label for="' . esc_attr($id) . '">' . esc_html($label) . '</label></th><td>';
			echo '<input class="regular-text code" type="text" id="' . esc_attr($id) . '" name="' . esc_attr(self::OPTION) . '[' . esc_attr($field) . ']" value="' . esc_attr($settings[$field]) . '" placeholder="' . esc_attr($defaults[$field]) . '" spellcheck="false">';
			echo '<p class="description">' . esc_html($descriptions[$field]) . '</p></td></tr>';
		}
		echo '</tbody></table>';
		submit_button();
		echo '</form></div>';
	}
}
