<?php

class Sync_Handler
{
    private $api;
    private $addon;
    private $sync_sched = 'gai_ten_minutes';

    public function __construct($api, $addon)
    {
        $this->api = $api;
        $this->addon = $addon;

        // Hook scheduled event
        add_action('gravityamp_sync_event', array($this, 'run_sync'));
    }

    /**
     * Run the Sync
     */
    public function run_sync()
    {
        error_log('NowCerts Sync: Starting run...');
        // 1. Get Last Sync Time
        $last_sync = get_option('gai_last_sync_time');

        // Default to 1 hour ago if never run
        if (!$last_sync) {
            $last_sync = date('Y-m-d\TH:i:s', strtotime('-1 hour'));
        }

        // 1.1 Apply Lookback Window (5 Minutes)
        // This ensures we catch tasks that were updated during the last sync run or have slight API delays
        $lookback_sync = date('Y-m-d\TH:i:s', strtotime($last_sync . ' -5 minutes'));

        error_log("NowCerts Sync: Fetching tasks since $lookback_sync (Lookback from $last_sync)");

        // 2. Fetch Modified Tasks
        $tasks = $this->api->get_modified_tasks($lookback_sync);

        // Handle NowCerts / Zapier "data" wrapper if present
        if (isset($tasks['data']) && is_array($tasks['data'])) {
            $tasks = $tasks['data'];
        }

        // SMART DETECTION: If $tasks looks like a single task object instead of a list
        // (i.e. it has 'databaseId' but index 0 is not an array)
        if (is_array($tasks) && (isset($tasks['databaseId']) || isset($tasks['database_id'])) && !isset($tasks[0])) {
            error_log('NowCerts Sync: Response appears to be a single task object. Wrapping in array.');
            $tasks = array($tasks);
        }

        if (!$tasks || !is_array($tasks)) {
            error_log('NowCerts Sync: No modified tasks found or API error.');
            update_option('gai_last_sync_time', date('Y-m-d\TH:i:s'));
            return;
        }

        // Final Filter: Ensure we only have arrays
        $tasks = array_filter($tasks, 'is_array');

        error_log('NowCerts Sync: Found ' . count($tasks) . ' task(s) to process.');

        // 3. Iterate and Update Entries
        foreach ($tasks as $index => $task) {
            error_log("NowCerts Sync: Processing task index $index...");
            // Flexible Key Detection (Support databaseId or database_id)
            $task_id = isset($task['databaseId']) ? $task['databaseId'] : (isset($task['database_id']) ? $task['database_id'] : null);
            $task_status = isset($task['status']) ? $task['status'] : (isset($task['Status']) ? $task['Status'] : null);

            if (!$task_id || !$task_status) {
                $keys = is_array($task) ? implode(', ', array_keys($task)) : 'None (Not an array)';
                error_log('NowCerts Sync: Skipping task due to missing ID or Status. Keys present: ' . $keys);
                continue;
            }

            // Find Entry by Meta
            $entries = GFAPI::get_entries(0, array(
                'field_filters' => array(
                    array('key' => 'nowcerts_task_id', 'value' => $task_id)
                )
            ));

            if (!empty($entries)) {
                $entry = $entries[0];
                error_log('NowCerts Sync: Updating Entry ID ' . $entry['id'] . ' with status ' . $task_status);
                $this->update_entry_status($entry, $task_status);
            } else {
                error_log('NowCerts Sync: No entry found with NowCerts ID ' . $task_id);
            }
        }

        // 4. Update Time
        update_option('gai_last_sync_time', date('Y-m-d\TH:i:s'));
        error_log('NowCerts Sync: Run complete.');
    }

    /**
     * Update Entry Status
     */
    private function update_entry_status($entry, $api_status)
    {
        // 1. Get Settings
        $form = GFAPI::get_form($entry['form_id']);
        if (!$form)
            return;

        $settings = $this->addon->get_form_settings($form);
        if (empty($settings['enabled']))
            return;

        // 2. Reverse Lookup: Status Map
        // We have API Status -> We need Board Column Name
        $mapping_str = rgar($settings, 'status_mapping_text');
        $target_column = null;

        if (!empty($mapping_str)) {
            $lines = explode("\n", str_replace("\r", "", $mapping_str));
            foreach ($lines as $line) {
                if (strpos($line, '|') !== false) {
                    list($k, $v) = explode('|', $line, 2);
                    $k = trim($k); // Board Lane
                    $v = trim($v); // NowCerts Status

                    if (strcasecmp($v, $api_status) === 0) {
                        $target_column = $k;
                        break;
                    }
                }
            }
        }

        if (!$target_column) {
            error_log('NowCerts Sync: No board lane mapping found for NowCerts status: ' . $api_status);
            return; // No mapping found for this status
        }

        // 3. Find the Field to Update
        // We look for a field that has choices matching our Target Column
        foreach ($form['fields'] as $field) {
            // Check for valid choices
            if (isset($field->choices) && is_array($field->choices)) {
                foreach ($field->choices as $choice) {
                    // Check Value
                    if ($choice['value'] == $target_column) {
                        GFAPI::update_entry_field($entry['id'], $field->id, $target_column);
                        return;
                    }
                    // Check Text
                    if ($choice['text'] == $target_column) {
                        GFAPI::update_entry_field($entry['id'], $field->id, $choice['value']);
                        return;
                    }
                }
            }
        }

        // Fallback: If no choices found (maybe text field?), just try to update a field named "Status"? 
        // Or stop to avoid data corruption.
    }
}
