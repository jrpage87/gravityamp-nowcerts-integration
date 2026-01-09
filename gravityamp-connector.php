<?php
/**
 * Plugin Name: GravityAMP Connector
 * Description: Connects Gravity Forms/Boards to NowCerts to create tasks on submission and update status on board move.
 * Version: 12.1.4
 * Author: Antigravity
 */

if (!defined('ABSPATH')) {
	exit;
}

define('GAI_VERSION', '12.3.0');
define('GAI_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('GAI_PLUGIN_URL', plugin_dir_url(__FILE__));

// Autoload or require includes
require_once GAI_PLUGIN_DIR . 'includes/class-nowcerts-api.php';
require_once GAI_PLUGIN_DIR . 'includes/class-gravity-handler.php';
require_once GAI_PLUGIN_DIR . 'includes/class-sync-handler.php';
// Safe Load Add-On
add_action('gform_loaded', 'gravityamp_load_addon', 5);
function gravityamp_load_addon()
{
	if (!method_exists('GFForms', 'include_addon_framework')) {
		return;
	}

	require_once(plugin_dir_path(__FILE__) . 'includes/class-gravityamp-addon.php');
	GFAddOn::register('GravityAMP_AddOn');
}

// Activation / Deactivation
register_activation_hook(__FILE__, 'gravityamp_activation');
function gravityamp_activation()
{
	if (!wp_next_scheduled('gravityamp_sync_event')) {
		wp_schedule_event(time(), 'gai_dynamic_sync', 'gravityamp_sync_event');
	}
}

// Reschedule on settings save + Safety Notice Logic
add_action('update_option_gravityforms_addon_gravityamp-nowcerts_settings', 'gai_reschedule_on_settings_save', 10, 2);
function gai_reschedule_on_settings_save($old_value, $new_value)
{
	$old_freq = isset($old_value['sync_frequency']) ? (int) $old_value['sync_frequency'] : 600;
	$new_freq = isset($new_value['sync_frequency']) ? (int) $new_value['sync_frequency'] : 600;

	if ($old_freq != $new_freq) {
		wp_clear_scheduled_hook('gravityamp_sync_event');
		wp_schedule_event(time(), 'gai_dynamic_sync', 'gravityamp_sync_event');

		// 1. Entering "Testing" mode (< 10 mins)
		if ($new_freq < 600) {
			$start_time = get_option('gai_low_freq_start_time');
			if (!$start_time) {
				update_option('gai_low_freq_start_time', time());
			}
		} else {
			// 2. Returning to "Safe" mode (>= 10 mins) - Reset everything
			delete_option('gai_low_freq_start_time');
			delete_option('gai_low_freq_dismissed');
		}
	}
}

/**
 * Handle Admin Notice for High Frequency Sync
 */
add_action('admin_notices', 'gai_show_sync_safety_notice');
function gai_show_sync_safety_notice()
{
	$addon = class_exists('GravityAMP_AddOn') ? GravityAMP_AddOn::get_instance() : null;
	if (!$addon)
		return;

	$freq = (int) $addon->get_plugin_setting('sync_frequency');
	$start_time = (int) get_option('gai_low_freq_start_time');
	$dismissed = get_option('gai_low_freq_dismissed');

	// Conditions: Frequency < 10m AND 6+ hours have passed AND not dismissed
	if ($freq > 0 && $freq < 600 && $start_time > 0 && !$dismissed) {
		$diff = time() - $start_time;
		if ($diff > (6 * HOUR_IN_SECONDS)) {
			?>
			<div id="gai-safety-notice" class="notice notice-warning is-dismissible">
				<p><strong>NowCerts Sync Alert:</strong> High-frequency synchronization (every <?php echo $freq; ?>s) has been
					active for over 6 hours. Did you mean to leave this on? Prolonged high-frequency sync may affect server
					performance or hit API limits.</p>
				<button type="button" class="notice-dismiss" onclick="gai_dismiss_notice()"><span class="screen-reader-text">Dismiss
						this notice.</span></button>
			</div>
			<script>
				function gai_dismiss_notice() {
					jQuery.post(ajaxurl, {
						action: 'gai_dismiss_safety_notice',
						nonce: '<?php echo wp_create_nonce('gai_dismiss_notice'); ?>'
					}, function () {
						jQuery('#gai-safety-notice').fadeOut();
					});
				}
			</script>
			<?php
		}
	}
}

/**
 * AJAX Notice Dismissal
 */
add_action('wp_ajax_gai_dismiss_safety_notice', 'gai_ajax_dismiss_safety_notice');
function gai_ajax_dismiss_safety_notice()
{
	check_ajax_referer('gai_dismiss_notice', 'nonce');
	update_option('gai_low_freq_dismissed', 1);
	wp_send_json_success();
}

register_deactivation_hook(__FILE__, 'gravityamp_deactivation');
function gravityamp_deactivation()
{
	wp_clear_scheduled_hook('gravityamp_sync_event');
}

// Custom Cron Schedule
add_filter('cron_schedules', 'gai_add_cron_intervals');
function gai_add_cron_intervals($schedules)
{
	$freq = 600;
	if (class_exists('GravityAMP_AddOn')) {
		$addon = GravityAMP_AddOn::get_instance();
		$settings = $addon->get_plugin_settings();
		if (!empty($settings['sync_frequency'])) {
			$freq = (int) $settings['sync_frequency'];
		}
	}

	if ($freq <= 0)
		$freq = 600;

	$schedules['gai_dynamic_sync'] = array(
		'interval' => $freq,
		'display' => sprintf(__('Every %d Seconds (NowCerts Sync)'), $freq)
	);
	return $schedules;
}

// Initialize Handlers
add_action('gform_loaded', 'gravityamp_init_handlers', 10);
function gravityamp_init_handlers()
{
	if (!class_exists('GFForms') || !class_exists('GravityAMP_AddOn')) {
		return;
	}

	$addon = GravityAMP_AddOn::get_instance();
	$api = new NowCerts_API($addon);

	new GravityAMP_Handler($api, $addon);
	new Sync_Handler($api, $addon);
}

/**
 * AJAX Handler for Connection Test
 */
add_action('wp_ajax_gai_test_connection', 'gai_ajax_test_connection');
function gai_ajax_test_connection()
{
	check_ajax_referer('gai_debug_nonce', 'nonce');

	if (!class_exists('GravityAMP_AddOn')) {
		wp_send_json(array('success' => false, 'message' => 'AddOn not loaded.'));
	}

	$addon = GravityAMP_AddOn::get_instance();
	$api = new NowCerts_API($addon);

	$result = $api->test_connection();
	wp_send_json($result);
}

add_action('wp_ajax_gai_discover_endpoints', 'gai_ajax_discover_endpoints');
function gai_ajax_discover_endpoints()
{
	check_ajax_referer('gai_debug_nonce', 'nonce');

	if (!class_exists('GravityAMP_AddOn')) {
		wp_send_json(array('success' => false, 'message' => 'AddOn not loaded.'));
	}

	$addon = GravityAMP_AddOn::get_instance();
	$api = new NowCerts_API($addon);

	$result = $api->discover_endpoints();
	wp_send_json($result);
}

add_action('wp_ajax_gai_get_statuses', 'gai_ajax_get_statuses');
function gai_ajax_get_statuses()
{
	check_ajax_referer('gai_debug_nonce', 'nonce');

	if (!class_exists('GravityAMP_AddOn')) {
		wp_send_json(array('success' => false, 'message' => 'AddOn not loaded.'));
	}

	$addon = GravityAMP_AddOn::get_instance();
	$api = new NowCerts_API($addon);

	$statuses = $api->get_valid_statuses();
	wp_send_json(array('success' => true, 'statuses' => $statuses));
}

/**
 * Helper to find the Log Path
 */
function gai_get_log_path()
{
	// 1. Check if WP_DEBUG_LOG is a string (custom path)
	if (defined('WP_DEBUG_LOG') && is_string(WP_DEBUG_LOG)) {
		return WP_DEBUG_LOG;
	}

	// 2. Check standard location
	$standard = defined('WP_CONTENT_DIR') ? trailingslashit(WP_CONTENT_DIR) . 'debug.log' : trailingslashit(ABSPATH) . 'wp-content/debug.log';
	if (file_exists($standard)) {
		return $standard;
	}

	// 3. Fallback to PHP error log
	$php_log = ini_get('error_log');
	if ($php_log && file_exists($php_log)) {
		return $php_log;
	}

	return false;
}

add_action('wp_ajax_gai_view_logs', 'gai_ajax_view_logs');
function gai_ajax_view_logs()
{
	check_ajax_referer('gai_debug_nonce', 'nonce');

	$log_file = gai_get_log_path();

	if (!$log_file || !file_exists($log_file)) {
		$tried = $log_file ?: 'Unknown Path';
		wp_send_json(array('success' => false, 'message' => "Log file not found. Tried: $tried. Ensure WP_DEBUG_LOG is enabled."));
	}

	if (!is_readable($log_file)) {
		wp_send_json(array('success' => false, 'message' => 'Log file found but not readable: ' . $log_file));
	}

	// Memory Efficient Reading: Get the last 50KB of the file
	$handle = fopen($log_file, 'r');
	if (!$handle) {
		wp_send_json(array('success' => false, 'message' => 'Failed to open log file.'));
	}

	$size = filesize($log_file);
	$read_size = min($size, 51200); // 50KB
	fseek($handle, $size - $read_size);
	$content = fread($handle, $read_size);
	fclose($handle);

	$lines = explode("\n", $content);
	$sync_lines = array();

	foreach (array_reverse($lines) as $line) {
		if (strpos($line, 'NowCerts Sync:') !== false || strpos($line, 'NowCerts API:') !== false) {
			$sync_lines[] = trim($line);
			if (count($sync_lines) >= 80)
				break;
		}
	}

	if (empty($sync_lines)) {
		wp_send_json(array('success' => false, 'message' => 'Log file found, but no "NowCerts Sync:" entries recorded in the last 50KB of the log. Path: ' . $log_file));
	}

	wp_send_json(array('success' => true, 'logs' => implode("\n", array_reverse($sync_lines))));
}

add_action('wp_ajax_gai_force_sync', 'gai_ajax_force_sync');
function gai_ajax_force_sync()
{
	check_ajax_referer('gai_debug_nonce', 'nonce');

	if (!class_exists('GFAPI')) {
		wp_send_json_error('Gravity Forms API (GFAPI) not found. Is Gravity Forms active?');
	}

	if (!class_exists('Sync_Handler')) {
		wp_send_json_error('Sync Handler class not found. Check if plugin files are intact.');
	}

	try {
		$addon = class_exists('GravityAMP_AddOn') ? GravityAMP_AddOn::get_instance() : null;
		if (!$addon) {
			wp_send_json_error('NowCerts AddOn instance not available.');
		}

		$api = new NowCerts_API($addon);
		$sync = new Sync_Handler($api, $addon);

		error_log('NowCerts Sync: Manual Force Sync Triggered from Dashboard.');

		// Ensure we don't output anything to the buffer that might break JSON
		if (ob_get_level()) {
			ob_clean();
		}

		$sync->run_sync();

		wp_send_json_success('Sync engine triggered manually. Check the logs below to see results.');
	} catch (Exception $e) {
		error_log('NowCerts Sync: Fatal Error during Force Sync: ' . $e->getMessage());
		wp_send_json_error('Server Error: ' . $e->getMessage());
	} catch (Error $e) {
		error_log('NowCerts Sync: Vital Error during Force Sync: ' . $e->getMessage());
		wp_send_json_error('Vital Server Error: ' . $e->getMessage());
	}
}

add_action('wp_ajax_gai_reset_sync_timer', 'gai_ajax_reset_sync_timer');
function gai_ajax_reset_sync_timer()
{
	check_ajax_referer('gai_debug_nonce', 'nonce');

	// Reset to 24 hours ago to catch anything missed
	$new_time = date('Y-m-d\TH:i:s', strtotime('-24 hours'));
	update_option('gai_last_sync_time', $new_time);

	error_log('NowCerts Sync: Sync Timer Reset manually to ' . $new_time);
	wp_send_json_success('Sync timer reset to 24 hours ago. Click "Force Sync" to re-process recent changes.');
}
