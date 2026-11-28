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
		return ['metadata_transport' => 'both', 'generator_transport' => 'query'];
	}

	public static function get($key = null) {
		$settings = wp_parse_args(get_option(self::OPTION, []), self::defaults());
		$settings['metadata_transport'] = in_array($settings['metadata_transport'], ['both', 'header', 'parameter'], true) ? $settings['metadata_transport'] : 'both';
		$settings['generator_transport'] = $settings['generator_transport'] === 'header' ? 'header' : 'query';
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
		return [
			'metadata_transport' => in_array(($input['metadata_transport'] ?? ''), ['both', 'header', 'parameter'], true) ? $input['metadata_transport'] : 'both',
			'generator_transport' => ($input['generator_transport'] ?? '') === 'header' ? 'header' : 'query',
		];
	}

	public static function render() {
		if (!current_user_can('manage_options')) return;
		$settings = self::get();
		echo '<div class="wrap"><h1>' . esc_html__('Stackless FluentCart UUPD Bridge', 'stackless-fluentcart-uupd-bridge') . '</h1>';
		echo '<p>' . esc_html__('Control license-key transport for update metadata requests and set the code generator default.', 'stackless-fluentcart-uupd-bridge') . '</p>';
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
		submit_button();
		echo '</form></div>';
	}
}
