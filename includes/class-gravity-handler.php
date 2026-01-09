<?php

class GravityAMP_Handler
{

    private $api;
    private $addon;

    public function __construct($api, $addon)
    {
        $this->api = $api;
        $this->addon = $addon;

        // Hook into Gravity Forms Submission
        add_action('gform_after_submission', array($this, 'handle_submission'), 10, 2);

        // Modern GravityKit / GravityBoard Hooks (Official Specs)
        add_action('gk/gravityboard/card/changed-lane', array($this, 'handle_card_move_gk'), 10, 5);
        add_action('gk/gravityboard/card/moved', array($this, 'handle_card_move_gk'), 10, 5);

        // Secondary / Alternate Hooks
        add_action('gk/gravityboard/card/edited', array($this, 'handle_card_edit_gk'), 10, 4);

        // Global Entry Update Fallback (Strongest chance if board hooks fail)
        add_action('gform_after_update_entry', array($this, 'handle_entry_update_gk'), 10, 2);

        // Legacy Hooks
        add_action('jk_gravityboard_move_card', array($this, 'handle_card_move'), 10, 4);
        add_action('gravityview/board/move', array($this, 'handle_card_move_fv'), 10, 4);

        // Flag Unlinked Entries (UI Feedback)
        add_filter('gravityview/field/value', array($this, 'flag_unlinked_entries'), 10, 3);
        add_filter('gravityview/field/output', array($this, 'flag_unlinked_entries'), 10, 3);
    }

    /**
     * Add Red Flag to Board if not linked
     */
    public function flag_unlinked_entries($output, $entry, $field_settings)
    {
        if (empty($entry) || !isset($entry['id']))
            return $output;

        // Checking for our Meta
        $task_id = gform_get_meta($entry['id'], 'nowcerts_task_id');

        // If NO Task ID, it means not linked.
        if (empty($task_id)) {
            $form = GFAPI::get_form($entry['form_id']);
            $settings = $this->addon->get_form_settings($form);
            if (empty($settings['enabled']))
                return $output;

            $title_field_id = rgar($settings, 'field_map_task_title');

            // Fallback to nested if flattened is missing
            if (empty($title_field_id)) {
                $map = rgar($settings, 'field_map');
                if (is_string($map))
                    $map = json_decode($map, true);
                if (is_array($map) && isset($map[0]) && is_array($map[0]))
                    $map = $map[0];
                $title_field_id = rgar((array) $map, 'task_title');
            }

            // Determine if this is the "Title" field.
            // Boards often use custom labels or different IDs in the view context.
            $is_title_field = ($field_settings['id'] == $title_field_id);
            $is_logical_title = (rgar($field_settings, 'custom_label') === 'Title' || rgar($field_settings, 'label') === 'Task Title');

            if ($is_title_field || $is_logical_title) {
                // Prevent double flagging if both filters run
                if (strpos($output, '🚩') !== false)
                    return $output;

                return '<span style="color:red; font-size:1.2em; margin-right:5px;" title="Not Connected to NowCerts">🚩</span> ' . $output;
            }
        }

        return $output;
    }

    /**
     * Handle Form Submission
     */
    public function handle_submission($entry, $form)
    {
        $log = array();
        $log[] = "--- NowCerts Submission Log ---";
        $log[] = "Triggered for Form ID: " . $form['id'];

        $settings = $this->addon->get_form_settings($form);
        $log[] = "Settings Enabled: " . (rgar($settings, 'enabled') ? 'Yes' : 'No');

        if (empty($settings['enabled']) || !rgar($settings, 'enabled')) {
            $log[] = "Integration disabled for this form. Exiting.";
            GFAPI::add_note($entry['id'], 0, 'NowCerts Integration', implode("\n", $log));
            return;
        }

        $field_map = rgar($settings, 'field_map');

        // DEEP PROBE & FLATTENED KEY SUPPORT
        $log[] = "All Settings Keys: " . (is_array($settings) ? implode(', ', array_keys($settings)) : gettype($settings));

        // Helper to get mapped value (Handles both flattened and nested formats)
        $get_entry_val = function ($map_key) use ($field_map, $entry, $form, &$log, $settings) {
            // Priority 1: Flattened Keys (field_map_...) - Official GFAddOn method
            $field_id = rgar($settings, 'field_map_' . $map_key);

            // Priority 2: Nested Map (if it exists)
            if (empty($field_id) && is_array($field_map)) {
                $field_id = rgar($field_map, $map_key);
            }

            // Priority 3: Fallback to Form object (Extreme cases)
            if (empty($field_id) && isset($form['gravityamp-nowcerts'])) {
                $field_id = rgar($form['gravityamp-nowcerts'], 'field_map_' . $map_key);
            }

            if ($field_id === false || !isset($settings['field_map_' . $map_key])) {
                $log[] = "Setting Field '$map_key' is missing from plugin internals.";
                return '';
            }

            if (empty($field_id)) {
                $log[] = "Setting Field '$map_key' is present in plugin but NOT MAPPED to a form field yet.";
                return '';
            }

            $log[] = "Found Form Field ID for '$map_key' setting: $field_id";

            // Handle complex fields (Name fields) if the ID is just the base ID (e.g. "1")
            $field = GFFormsModel::get_field($form, $field_id);
            if ($field && $field->type == 'name' && strpos($field_id, '.') === false) {
                $first = rgar($entry, $field_id . '.3');
                $last = rgar($entry, $field_id . '.6');
                $val = trim($first . ' ' . $last);
                $log[] = "Extracted Name-Field ($field_id): '$val'";
                return $val;
            }

            if ($field_id === 'form_title') {
                $val = $form['title'];
                $log[] = "Extracted Form Title: '$val'";
                return $val;
            }

            $val = rgar($entry, $field_id);
            $log[] = "Extracted Value from Field $field_id: '$val'";
            return $val;
        };

        // determine if enabled after probe for log visibility
        if (empty($settings['enabled']) || !rgar($settings, 'enabled')) {
            $log[] = "Integration disabled for this form. Exiting.";
            GFAPI::add_note($entry['id'], 0, 'NowCerts Integration', implode("\n", $log));
            return;
        }

        // 1. Determine Lookup Credentials
        $lookup_email = $get_entry_val('insured_email');
        $lookup_name = $get_entry_val('insured_name');

        // 2. Perform Lookup
        $account = false;
        $method = 'none';

        if (!empty($lookup_email)) {
            $log[] = "Searching by Email: '$lookup_email' (Matching against: '$lookup_name')";
            $account = $this->api->search_account_by_email($lookup_email, $lookup_name);

            // Forensic Logging (Always included in v12.0.2)
            $search_logs = $this->api->get_last_search_log();
            if (!empty($search_logs)) {
                $log[] = "--- Search Forensics ---";
                foreach ($search_logs as $sl)
                    $log[] = $sl;
                $log[] = "-------------------------";
            }

            if ($account) {
                $method = 'email';
            } else {
                $log[] = "Email Search Info: " . $this->api->get_last_error();
            }
        }

        if (!$account && !empty($lookup_name)) {
            $log[] = "Searching by Name: '$lookup_name'";
            $account = $this->api->search_account_by_name($lookup_name);
            if ($account) {
                $method = 'name';
            } else {
                $log[] = "Name Search Info: " . $this->api->get_last_error();
            }
        }

        // 3. Process Result
        if ($account && isset($account['databaseId'])) {
            $account_id = $account['databaseId'];
            $log[] = "Account Found via $method! ID: $account_id";

            $title = 'Form Submission: ' . $form['title'];
            $desc = 'Generated from Gravity Forms Entry #' . $entry['id'];
            $extra = array();

            // Support for Custom Text + Merge Tags (v11.23)
            $custom_title = rgar($settings, 'task_title');
            $custom_desc = rgar($settings, 'task_description');

            if (!empty($custom_title)) {
                $title = GFCommon::replace_variables($custom_title, $form, $entry);
                $log[] = "Generated Title from Merge Tags: '$title'";
            } elseif ($val = $get_entry_val('task_title')) {
                // Fallback to field map if custom title is empty
                $title = $val;
            }

            if (!empty($custom_desc)) {
                $desc = GFCommon::replace_variables($custom_desc, $form, $entry);
                $desc = $this->sanitize_content($desc); // Compress whitespace
                $log[] = "Generated Description from Merge Tags (Compressed)";
            } elseif ($val = $get_entry_val('task_description')) {
                // Fallback to field map if custom description is empty
                $desc = $this->sanitize_content($val);
            }

            if ($val = $get_entry_val('task_due_date'))
                $extra['due_date'] = $val;
            if ($val = $get_entry_val('task_category'))
                $extra['category_name'] = $val;
            if ($val = $get_entry_val('task_agent')) {
                $extra['assigned_to'] = array($val); // Docs show array
                $log[] = "Assigned to Agent: $val";
            } else {
                // FALLBACK TO WORKGROUP (v12.2.7)
                $wg_name = $get_entry_val('task_workgroup');
                $wg_id = $get_entry_val('task_workgroup_id');

                if (!empty($wg_name)) {
                    $extra['work_group_name'] = $wg_name;
                    $log[] = "Assigned to Workgroup Name: $wg_name";

                    // LOOKUP ID (v12.2.8)
                    $resolved_id = $this->get_workgroup_id_from_mapping($wg_name, $settings);
                    if ($resolved_id) {
                        $extra['work_group_id'] = $resolved_id;
                        $log[] = "Resolved Workgroup ID from mapping: $resolved_id";
                    }
                }
                if (!empty($wg_id)) {
                    $extra['work_group_id'] = $wg_id;
                    $log[] = "Assigned to Workgroup ID: $wg_id (Direct Map Override)";
                }
            }

            $extra = array_filter($extra, function ($v) {
                return $v !== '' && $v !== null && (!is_array($v) || !empty(array_filter($v)));
            });

            $log[] = "Gathered Submission Payload (Title: '$title', Assigned Workgroup: " . (rgar($extra, 'work_group_name') ?: 'None') . ")";

            $task_id = $this->api->create_task($account_id, $title, $desc, $extra);

            // Forensic Logging
            $log[] = "--- Forensic Logs ---";
            $log[] = "Sent Payload: " . $this->api->get_last_payload();

            if ($task_id) {
                $log[] = "SUCCESS! Task Created. ID: $task_id";
                gform_update_meta($entry['id'], 'nowcerts_task_id', $task_id);
                gform_update_meta($entry['id'], 'nowcerts_insured_id', $account_id);
            } else {
                $log[] = "FAILED! Account matched but Task creation API failed.";
                $log[] = "API Error: " . $this->api->get_last_error();
            }
        } else {
            $log[] = "NO MATCH! No NowCerts account found for provided credentials.";
        }

        // ADD THE FINAL COMPREHENSIVE NOTE
        $clean_log = array_map(array($this, 'sanitize_content'), $log);
        GFAPI::add_note($entry['id'], 0, 'NowCerts Submission Log', implode("\n", $clean_log));
    }

    /**
     * Handle Card Move (Modern GK)
     * Signature can vary: ($entry, $old_lane_id, $new_lane_id, $feed, $form) 
     * Or ($card_data, $lane_data, $board_data, $view_id)
     */
    public function handle_card_move_gk($a = null, $b = null, $c = null, $d = null, $e = null)
    {
        $entry_id = 0;
        $new_lane_id = 0;
        $lane_title = '';

        // DEEP FORENSIC PROBE (v12.1.3)
        $dump_arg = function ($val) {
            if ($val === null)
                return 'NULL';
            if (is_scalar($val))
                return (string) $val;
            if (is_array($val)) {
                $keys = array_keys($val);
                return 'Array(size=' . count($val) . ', keys=' . implode(',', array_slice($keys, 0, 10)) . ')';
            }
            return gettype($val);
        };

        $forensics = array(
            'A' => $dump_arg($a),
            'B' => $dump_arg($b),
            'C' => $dump_arg($c),
            'D' => $dump_arg($d),
            'E' => $dump_arg($e),
        );

        if (is_array($a) && isset($a['id'])) {
            $entry_id = $a['id'];
            // V12.1.3 Fix: Forensics confirm A=Entry, B=Feed, C=OldID, D=NewID
            $new_lane_id = $d;
            $feed = $b;

            // Targeted Lane Title extraction
            if (is_array($feed)) {
                $lanes = rgar(rgar($feed, 'meta'), 'lanes');
                if (is_array($lanes)) {
                    foreach ($lanes as $lane) {
                        if (rgar($lane, 'id') == $new_lane_id) {
                            $lane_title = rgar($lane, 'title') ?: rgar($lane, 'label');
                            break;
                        }
                    }
                }
            }

            // Greedy Fallback if feed-based resolution failed
            if (empty($lane_title)) {
                foreach (array($a, $b, $c, $d, $e) as $idx => $arg) {
                    if (is_array($arg)) {
                        // Skip Entry (A) for greedy title search to avoid 'active' collision
                        if ($idx === 0 && isset($arg['id']) && isset($arg['form_id']))
                            continue;

                        $found_title = rgar($arg, 'title') ?: rgar($arg, 'label') ?: rgar($arg, 'name');
                        if ($found_title && !is_array($found_title)) {
                            $lane_title = $found_title;
                            break;
                        }
                    }
                }
            }
        } elseif (is_array($a) && isset($a['entry_id'])) {
            $entry_id = $a['entry_id'];
            $new_lane_id = rgar($b, 'id');
            $lane_title = rgar($b, 'title');
        }

        if ($entry_id) {
            $this->process_move($entry_id, $new_lane_id, $lane_title, "Forensics: " . json_encode($forensics));
        }
    }

    /**
     * Handle Card Edit (Modern GK)
     */
    public function handle_card_edit_gk($card_data, $board_data, $view_id)
    {
        $entry_id = rgar($card_data, 'entry_id');
        $lane_id = rgar($card_data, 'lane_id');
        if ($entry_id && $lane_id) {
            $this->process_move($entry_id, $lane_id);
        }
    }

    /**
     * Handle Entry Update Fallback
     * This is the "Safety Net" - if the entry is updated, we check if the mapped lane changed.
     */
    public function handle_entry_update_gk($form, $entry_id)
    {
        $entry = GFAPI::get_entry($entry_id);
        if (is_wp_error($entry))
            return;

        $settings = $this->addon->get_form_settings($form);
        if (empty($settings['enabled']))
            return;

        // Parse Textarea Mapping (Same logic as process_move)
        $mapping_str = rgar($settings, 'status_mapping_text');
        $status_mapping = array();
        if (!empty($mapping_str)) {
            $lines = explode("\n", str_replace("\r", "", $mapping_str));
            foreach ($lines as $line) {
                if (strpos($line, '|') !== false) {
                    list($k, $v) = explode('|', $line, 2);
                    $status_mapping[] = array('key' => trim($k), 'value' => trim($v));
                }
            }
        }

        if (empty($status_mapping))
            return;

        // Find the specific field that determines the status
        $status_field_id = rgar($settings, 'field_map_status_field');

        // Safety Net Strategy:
        // 1. If Status Field is mapped, check ONLY that field. (Pinpoint Accuracy)
        // 2. If not mapped, we scan the entry but we ONLY match if the value matches a mapping KEY exactly.
        $log_header = "[Safety Net] (Manual Entry Update) ";

        foreach ($status_mapping as $pair) {
            $map_key = rgar($pair, 'key');

            if (!empty($status_field_id)) {
                // Pinpoint Match
                $val = rgar($entry, $status_field_id);
                if (strcasecmp($val, $map_key) === 0) {
                    $this->process_move($entry_id, $val, $val);
                    return;
                }
            } else {
                // Greedy Fallback Match (Limited to exact values)
                foreach ($entry as $fid => $val) {
                    if (is_numeric($fid) && strcasecmp($val, $map_key) === 0) {
                        $this->process_move($entry_id, $val, $val);
                        return;
                    }
                }
            }
        }
    }

    /**
     * Handle Card Move (Legacy/Alternative)
     */
    public function handle_card_move($entry_id, $column_id, $prev_column_id, $board_id)
    {
        $this->process_move($entry_id, $column_id);
    }

    /**
     * Handle Card Move (Fallback / Alternative Hook)
     */
    public function handle_card_move_fv($entry_id, $column_id, $prev_column_id, $view_id)
    {
        $this->process_move($entry_id, $column_id);
    }

    /**
     * Process the Move Logic
     */
    private function process_move($entry_id, $new_column_id, $lane_title = '', $debug_context = '')
    {
        $log = array();
        $log[] = "--- NowCerts Board Move Log ---";
        $log[] = "Detected Move: ID=$new_column_id, Title='$lane_title'";
        if ($debug_context)
            $log[] = "Debug Context: $debug_context";

        // 1. Get Task ID from Entry Meta
        $task_id = gform_get_meta($entry_id, 'nowcerts_task_id');
        if (!$task_id) {
            $log[] = "EXIT: No 'nowcerts_task_id' found in entry meta for Entry #$entry_id.";
            $log[] = "TIP: Tasks created before the plugin was active or during a failed submission won't have an ID.";
            GFAPI::add_note($entry_id, 0, 'NowCerts Board Move', implode("\n", $log));
            return;
        }
        $log[] = "Found Linked Task ID: $task_id";

        $entry = GFAPI::get_entry($entry_id);
        if (is_wp_error($entry)) {
            return;
        }

        $form = GFAPI::get_form($entry['form_id']);
        $settings = $this->addon->get_form_settings($form);

        // 2. Map Column to Status
        $status = $new_column_id; // Default fallback to the ID itself
        $mapped = false;

        // Parse Textarea Mapping
        $mapping_str = rgar($settings, 'status_mapping_text');
        $status_mapping = array();
        if (!empty($mapping_str)) {
            $lines = explode("\n", str_replace("\r", "", $mapping_str));
            foreach ($lines as $line) {
                if (strpos($line, '|') !== false) {
                    list($k, $v) = explode('|', $line, 2);
                    $status_mapping[] = array('key' => trim($k), 'value' => trim($v));
                }
            }
        }

        if (empty($status_mapping)) {
            $log[] = "WARNING: No Status Mapping configured in textarea.";
        } else {
            $log[] = "Mapping Pairs Configured: " . count($status_mapping);
            foreach ($status_mapping as $pair) {
                $log[] = " - [" . rgar($pair, 'key') . "] -> [" . rgar($pair, 'value') . "]";
            }

            // Pass 1: Direct Lane Title Match (v12.0.8)
            if (!empty($lane_title) && !$mapped) {
                foreach ($status_mapping as $pair) {
                    $m_key = rgar($pair, 'key');
                    if (strcasecmp($m_key, $lane_title) === 0) {
                        $status = rgar($pair, 'value');
                        $mapped = true;
                        $log[] = "Pass 1 [Lane Title Match]: Matched Title '$lane_title' to NowCerts Status: '$status'";
                        break;
                    }
                }
            }

            // Pass 2: Choice Label Lookup (Direct Field Association)
            if (!$mapped) {
                $status_field_id = rgar($settings, 'field_map_status_field');
                if (!empty($status_field_id)) {
                    $log[] = "Pass 2: Searching specific Board Lane Field #$status_field_id for Choice matching '$new_column_id'...";
                    foreach ($form['fields'] as $field) {
                        if ($field->id == $status_field_id && !empty($field->choices)) {
                            foreach ($field->choices as $choice_id => $choice) {
                                $c_val = rgar($choice, 'value');
                                $c_text = rgar($choice, 'text');
                                $c_index = (string) $choice_id; // V12.1.3: Use 0-indexed matching (ID 0 = Choice 0)

                                if ($c_val == $new_column_id || $c_text == $new_column_id || $c_index == $new_column_id) {
                                    $log[] = " - Found Match in Field #$status_field_id! Choice: '$c_text' ($c_val)";
                                    foreach ($status_mapping as $sp) {
                                        $map_key = rgar($sp, 'key');
                                        if (strcasecmp($map_key, $c_text) === 0 || strcasecmp($map_key, $c_val) === 0) {
                                            $status = rgar($sp, 'value');
                                            $mapped = true;
                                            $log[] = "Pass 2 [Choice Restricted]: Matched Choice '$c_text' to NowCerts Status: '$status'";
                                            break 2;
                                        }
                                    }
                                }
                            }
                        }
                    }
                } else {
                    $log[] = "Pass 2 [Greedy Fallback]: No Board Lane Field mapped. Scanning ALL fields...";
                    foreach ($form['fields'] as $field) {
                        if (!empty($field->choices) && is_array($field->choices)) {
                            foreach ($field->choices as $choice_id => $choice) {
                                $c_val = rgar($choice, 'value');
                                $c_text = rgar($choice, 'text');
                                $c_index = (string) $choice_id; // V12.1.3: Use 0-indexed matching

                                if ($c_val == $new_column_id || $c_text == $new_column_id || $c_index == $new_column_id) {
                                    foreach ($status_mapping as $sp) {
                                        $map_key = rgar($sp, 'key');
                                        if (strcasecmp($map_key, $c_text) === 0 || strcasecmp($map_key, $c_val) === 0) {
                                            $status = rgar($sp, 'value');
                                            $mapped = true;
                                            $log[] = "Pass 2 [Choice Greedy]: Resolved '$new_column_id' in Field #{$field->id} -> '$c_text' -> NowCerts Status: '$status'";
                                            break 2;
                                        }
                                    }
                                }
                            }
                        }
                    }
                }
            }

            // Pass 3: Direct/Case-Insensitive match by ID (v12.0.7 Fallback)
            // Moved to fallback pos to prevent accidental collision (e.g. ID 2 vs Column 2)
            if (!$mapped) {
                foreach ($status_mapping as $pair) {
                    $m_key = rgar($pair, 'key');
                    if (strcasecmp($m_key, (string) $new_column_id) === 0) {
                        $status = rgar($pair, 'value');
                        $mapped = true;
                        $log[] = "Pass 3 [Direct ID Fallback]: Matched Column ID '$new_column_id' directly to NowCerts Status: '$status'";
                        break;
                    }
                }
            }

            // Fourth pass: Removed "Greedy" scan to prevent accidental matches from unrelated fields.
            // If the user wants to map something else, they should use explicit mapping.
        }

        if (!$mapped) {
            $log[] = "WARNING: No status mapping found. Final fallback status: '$status'";
        }

        // 3. Gather Mandatory Fields for Update (NowCerts requires full object)
        $extra = array();

        // Account Linkage (Crucial to prevent task "disappearing" from account)
        $insured_id = gform_get_meta($entry_id, 'nowcerts_insured_id');
        if (!$insured_id) {
            $log[] = "Link Missing: No 'nowcerts_insured_id' in meta. Attempting Email Search Fallback...";
            $email = '';
            // Try to find email from mapped fields
            $email_field_id = rgar($settings, 'field_map_insured_email');
            if (empty($email_field_id)) {
                // Fallback scan of form for email field
                foreach ($form['fields'] as $f) {
                    if ($f->type == 'email') {
                        $email_field_id = $f->id;
                        break;
                    }
                }
            }
            if ($email_field_id)
                $email = rgar($entry, $email_field_id);

            if ($email) {
                // Find name for better matching if multiple accounts exist
                $insured_name = '';
                $name_field_id = rgar($settings, 'field_map_insured_name');
                if ($name_field_id)
                    $insured_name = rgar($entry, $name_field_id);

                $account = $this->api->search_account_by_email($email, $insured_name);
                if ($account && isset($account['databaseId'])) {
                    $insured_id = $account['databaseId'];
                    $log[] = "Fallback Success! Re-linked to Account: $insured_id";
                    gform_update_meta($entry_id, 'nowcerts_insured_id', $insured_id);
                }
            }
        }

        if ($insured_id) {
            $extra['insured_id'] = $insured_id;
            $log[] = "Sending Account Association: $insured_id";
        } else {
            $log[] = "WARNING: No account association found. Task might disappear from account view.";
        }

        // Regenerate Title (Highly Recommended since NowCerts returns null if omitted)
        $custom_title = rgar($settings, 'task_title');
        if (!empty($custom_title)) {
            $extra['title'] = GFCommon::replace_variables($custom_title, $form, $entry);
        } else {
            $extra['title'] = $form['title']; // Reliable fallback
        }

        // Helper for field maps
        $get_entry_val = function ($key) use ($settings, $entry) {
            $fid = rgar($settings, "field_map_$key");
            return !empty($fid) ? rgar($entry, $fid) : '';
        };

        if ($val = $get_entry_val('task_due_date'))
            $extra['due_date'] = $val;
        if ($val = $get_entry_val('task_category'))
            $extra['category_name'] = $val;

        // Assignment logic (Agent vs Workgroup)
        if ($val = $get_entry_val('task_agent')) {
            $extra['assigned_to'] = array($val);
        } else {
            $wg_name = $get_entry_val('task_workgroup');
            $wg_id = $get_entry_val('task_workgroup_id');
            if (!empty($wg_name)) {
                $extra['work_group_name'] = $wg_name;
                $resolved_id = $this->get_workgroup_id_from_mapping($wg_name, $settings);
                if ($resolved_id) {
                    $extra['work_group_id'] = $resolved_id;
                }
            }
            if (!empty($wg_id)) {
                $extra['work_group_id'] = $wg_id;
            }
        }

        $log[] = "Gathered Update Payload (Title: '{$extra['title']}', Status: '$status')";

        // 4. Update Task
        $result = $this->api->update_task_status($task_id, $status, $extra);

        // Forensic Logging (NEW in v11.43)
        $log[] = "--- Forensic Logs ---";
        $log[] = "Sent Payload: " . $this->api->get_last_payload();

        if ($result) {
            $log[] = "SUCCESS! Updated NowCerts Task $task_id to status '$status'.";
        } else {
            $log[] = "FAILED! API Error: " . $this->api->get_last_error();
        }
        $log[] = "---------------------";

        // ADD THE FINAL COMPREHENSIVE NOTE
        $clean_log = array_map(array($this, 'sanitize_content'), $log);
        GFAPI::add_note($entry_id, 0, 'NowCerts Board Move', implode("\n", $clean_log));
    }

    /**
     * Resolve Workgroup ID from mapping (v12.2.8)
     */
    private function get_workgroup_id_from_mapping($name, $settings)
    {
        $mapping = rgar($settings, 'workgroup_mapping_text');
        if (empty($mapping) || empty($name))
            return false;

        $lines = explode("\n", str_replace("\r", "", $mapping));
        foreach ($lines as $line) {
            if (strpos($line, '|') !== false) {
                list($match_name, $id) = explode('|', $line, 2);
                if (strcasecmp(trim($match_name), trim($name)) === 0) {
                    return trim($id);
                }
            }
        }
        return false;
    }

    /**
     * Aggressive Whitespace Janitor: Cleans up noise from {all_fields} and tables.
     */
    private function sanitize_content($text)
    {
        if (empty($text))
            return '';

        // 1. Normalize line endings
        $text = str_replace(array("\r\n", "\r"), "\n", $text);

        // 2. Collapse sequences of spaces/tabs
        $text = preg_replace("/[ \t]+/", " ", $text);

        // 3. Trim each line and remove empty lines
        $lines = explode("\n", $text);
        $clean_lines = array();
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line !== '') {
                $clean_lines[] = $line;
            }
        }

        // 4. Join back with single newlines
        $text = implode("\n", $clean_lines);

        // 5. Final safety: collapse 3+ newlines (if any escaped)
        $text = preg_replace("/\n{3,}/", "\n\n", $text);

        return trim($text);
    }
}
