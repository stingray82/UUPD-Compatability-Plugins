<?php
/** Append-mode API release retention. Physical packages are never deleted. */
defined('ABSPATH') || exit;
final class Stackless_EDD_UUPD_Retention {
    const OPTION = 'stackless_edd_uupd_retention';
    const META = '_stackless_edd_uupd_retention';
    const OWNED = '_stackless_edd_uupd_retention_downloads';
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

    public static function boot() {
        add_action('admin_menu', [__CLASS__, 'menu']);
        add_action('admin_init', [__CLASS__, 'register']);
    }
    public static function globalLimit() { return self::sanitizeRetentionLimit(get_option(self::OPTION, 'all')) ?? 'all'; }
    public static function limit($id) {
        $value = self::sanitizeRetentionLimit(get_post_meta($id, self::META, true), true) ?? '';
        return $value === '' ? self::globalLimit() : $value;
    }
    public static function menu() { add_options_page('Stackless EDD release retention', 'Stackless EDD releases', 'manage_options', self::OPTION, [__CLASS__, 'render']); }
    public static function register() { register_setting(self::OPTION, self::OPTION, ['sanitize_callback'=>[__CLASS__, 'sanitize']]); }
    public static function sanitize($value) {
        $clean = self::sanitizeRetentionLimit($value);
        if ($clean !== null) return $clean;
        add_settings_error(self::OPTION, 'invalid_retention', 'Enter all or a non-negative whole number for previous release retention.');
        return self::globalLimit();
    }
    public static function render() {
        if (!current_user_can('manage_options')) return;
        echo '<div class="wrap"><h1>Append-mode release retention</h1>'; settings_errors(self::OPTION);
        echo '<form method="post" action="options.php">'; settings_fields(self::OPTION);
        echo '<p><label>Previous releases to retain <input name="'.esc_attr(self::OPTION).'" value="'.esc_attr(self::globalLimit()).'"></label></p><p>Enter all (default), or a whole number of previous releases in addition to the newly uploaded version. Products can override this setting.</p>';
        submit_button(); echo '</form></div>';
    }
    public static function field($id) {
        wp_nonce_field(self::OPTION, self::OPTION.'_nonce');
        echo '<p class="form-field"><label for="'.esc_attr(self::OPTION).'">Previous releases to retain</label> <input id="'.esc_attr(self::OPTION).'" name="'.esc_attr(self::OPTION).'" value="'.esc_attr(get_post_meta($id, self::META, true)).'" placeholder="'.esc_attr(self::globalLimit()).'"><span class="description">Leave blank to inherit the global limit ('.esc_html(self::globalLimit()).'), enter all to keep every release, or a whole number of previous releases (0 = new release only). Applies after an append-mode API ZIP publish.</span></p>';
    }
    public static function save($id) {
        if (!current_user_can('edit_post', $id) || !isset($_POST[self::OPTION], $_POST[self::OPTION.'_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST[self::OPTION.'_nonce'])), self::OPTION)) return;
        $value = self::sanitizeRetentionLimit(wp_unslash($_POST[self::OPTION]), true);
        if ($value === null) {
            if (class_exists('WC_Admin_Meta_Boxes')) WC_Admin_Meta_Boxes::add_error('Enter all or a non-negative whole number for previous release retention. Previous value preserved.');
            else add_settings_error(self::OPTION, 'invalid_retention', 'Invalid release retention limit; previous value preserved.');
            return;
        }
        update_post_meta($id, self::META, $value);
    }
    public static function tracked($id, $version) {
        $map = get_post_meta($id, self::OWNED, true);
        return is_array($map) ? ($map[$version] ?? []) : [];
    }
    public static function track($id, $version, $key, $file) {
        $map = get_post_meta($id, self::OWNED, true); $map = is_array($map) ? $map : [];
        $map[$version] = ['id'=>(string)$key, 'file'=>(string)$file];
        update_post_meta($id, self::OWNED, $map);
        if (get_post_meta($id, self::OWNED, true) !== $map) throw new RuntimeException('Could not save release ownership.');
    }
    private static function references($value, $version, $key) {
        if (is_array($value)) { foreach ($value as $child) if (self::references($child, $version, $key)) return true; return false; }
        return (is_string($value) || is_int($value)) && ((string)$value === (string)$version || (string)$value === (string)$key);
    }
    public static function retain($id, $version, $selected) {
        $limit = self::limit($id);
        $result = ['previous_limit'=>$limit, 'pruned_versions'=>[], 'protected_versions'=>[], 'warnings'=>[]];
        if ($limit === 'all') return $result;
        try {
            $map = get_post_meta($id, self::OWNED, true); $map = is_array($map) ? $map : [];
            $versions = array_filter(array_map('strval', array_keys($map)), static function($v) use ($version) { return $v !== $version; });
            usort($versions, static function($a,$b) { return version_compare($b,$a) ?: strcmp($b,$a); });
            // Missing tracked rows do not consume a previous-version slot.
            $missing = [];
            $versions = array_values(array_filter($versions, static function($v) use ($id, $map, &$missing) {
                $rows = get_post_meta($id, 'edd_download_files', true); $rows = is_array($rows) ? $rows : [];
                if (!isset($rows[$map[$v]['id']])) { $missing[] = $v; return false; }
                return true;
            }));
            foreach (array_merge(array_slice($versions, (int)$limit), $missing) as $previous) {
                if ((string)get_post_meta($id, '_stackless_edd_sl_version', true) !== $version || (string)get_post_meta($id, '_stackless_edd_sl_download_id', true) !== (string)$selected) throw new RuntimeException('Selected release changed.');

                $entry = $map[$previous]; $key = $entry['id'];
                $rows = get_post_meta($id, 'edd_download_files', true); $rows = is_array($rows) ? $rows : []; $actual = isset($rows[$key]) ? $rows[$key]['file'] : null;
                $protected = $key === (string)$selected || ($actual !== null && $actual !== $entry['file']);
                foreach ($map as $v=>$other) if ((string)$v !== $previous && $other['id'] === $key) $protected = true;
                if (method_exists(\StacklessEDD\Modules\SoftwareLicensing\ProductConfig::class, 'variationOverrides') && self::references(\StacklessEDD\Modules\SoftwareLicensing\ProductConfig::variationOverrides($id), $previous, $key)) $protected = true;
                
                if (defined(\StacklessEDD\Modules\SoftwareLicensing\ProductConfig::class.'::FILE_VERSIONS_META')) {
                    $tags = get_post_meta($id, constant(\StacklessEDD\Modules\SoftwareLicensing\ProductConfig::class.'::FILE_VERSIONS_META'), true);
                    if (is_array($tags)) {
                        if (isset($tags[$key]) && (string)$tags[$key] !== $previous) $protected = true;
                        foreach ($tags as $tagkey=>$tagversion) if ((string)$tagkey !== (string)$key && (string)$tagversion === $previous) $protected = true;
                    }
                }
                if (defined(\StacklessEDD\Modules\SoftwareLicensing\ProductConfig::class.'::RELEASES_META')) {
                    $history = get_post_meta($id, constant(\StacklessEDD\Modules\SoftwareLicensing\ProductConfig::class.'::RELEASES_META'), true);
                    foreach (is_array($history) ? $history : [] as $hkey=>$record) {
                        if (is_array($record) && (string)($record['version'] ?? $hkey) === $previous && !empty($record['url'])) $protected = true;
                    }
                }
                if ($protected) { $result['protected_versions'][] = $previous; continue; }
                unset($rows[$key]); update_post_meta($id, 'edd_download_files', $rows); if (get_post_meta($id, 'edd_download_files', true) !== $rows) throw new RuntimeException('Could not prune downloads.');
                if (defined(\StacklessEDD\Modules\SoftwareLicensing\ProductConfig::class.'::FILE_VERSIONS_META')) {
                    $tagmeta = constant(\StacklessEDD\Modules\SoftwareLicensing\ProductConfig::class.'::FILE_VERSIONS_META'); $tags = get_post_meta($id, $tagmeta, true);
                    if (is_array($tags) && isset($tags[$key]) && (string)$tags[$key] === $previous) { unset($tags[$key]); update_post_meta($id, $tagmeta, $tags); }
                }
                if (defined(\StacklessEDD\Modules\SoftwareLicensing\ProductConfig::class.'::RELEASES_META') && is_array($history)) {
                    foreach ($history as $hkey=>$record) if (is_array($record) && (string)($record['version'] ?? $hkey) === $previous) unset($history[$hkey]);
                    update_post_meta($id, constant(\StacklessEDD\Modules\SoftwareLicensing\ProductConfig::class.'::RELEASES_META'), array_values($history));
                }
                unset($map[$previous]); update_post_meta($id, self::OWNED, $map);
                $result['pruned_versions'][] = $previous;
            }
        } catch (Throwable $e) { $result['warnings'][] = 'Release saved, but retention could not finish. Check PHP logs and retry the ZIP publish.'; }
        return $result;
    }
}
Stackless_EDD_UUPD_Retention::boot();
