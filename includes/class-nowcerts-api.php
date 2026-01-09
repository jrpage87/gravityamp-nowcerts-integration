<?php

class NowCerts_API
{

    private $api_url = 'https://api.nowcerts.com/api';
    private $addon;
    private $last_error = '';
    private $last_payload = '';
    private $last_search_log = array();

    /**
     * Get Last Search Log (Forensics)
     */
    public function get_last_search_log()
    {
        return $this->last_search_log;
    }

    /**
     * Get Last Payload
     */
    public function get_last_payload()
    {
        return $this->last_payload;
    }

    // We pass the AddOn instance to access settings
    public function __construct($addon = null)
    {
        $this->addon = $addon;
    }

    /**
     * Get Last Error Message
     */
    public function get_last_error()
    {
        return $this->last_error;
    }

    private function get_username()
    {
        return $this->addon ? $this->addon->get_plugin_setting('api_username') : '';
    }

    private function get_password()
    {
        return $this->addon ? $this->addon->get_plugin_setting('api_password') : '';
    }

    /**
     * Clean Endpoint String
     * Removes leading /api if it exists to prevent double segments
     */
    private function clean_endpoint($endpoint)
    {
        return preg_replace('/^\/?api\//i', '/', $endpoint);
    }

    /**
     * Get Authentication Token
     */
    private function get_token()
    {
        $token = get_transient('gai_nowcerts_token');
        if ($token) {
            return $token;
        }

        $username = $this->get_username();
        $password = $this->get_password();

        if (!$username || !$password) {
            return false;
        }

        // Use the /token endpoint as discovered in their GitHub example
        // New Base URL includes /api, so we call /token which maps to https://api.nowcerts.com/api/token
        $response = wp_remote_post($this->api_url . '/token', array(
            'body' => http_build_query(array(
                'grant_type' => 'password',
                'username' => $username,
                'password' => $password,
                'client_id' => 'ngAuthApp' // Required public client ID found in their source code
            )),
            'headers' => array(
                'Content-Type' => 'application/x-www-form-urlencoded'
            ),
        ));

        if (is_wp_error($response)) {
            return false;
        }

        $body = json_decode(wp_remote_retrieve_body($response), true);
        if (isset($body['access_token'])) {
            // Cache token
            $expires = isset($body['expires_in']) ? $body['expires_in'] : 3600;
            set_transient('gai_nowcerts_token', $body['access_token'], $expires - 60);
            return $body['access_token'];
        }

        return false;
    }

    /**
     * Search for an Account (Insured) by Email
     * If multiple results, matches against $match_name if provided.
     */
    public function search_account_by_email($email, $match_name = '')
    {
        $token = $this->get_token();
        if (!$token) {
            return false;
        }

        $endpoints = array(
            '/Customers/GetCustomers' => array('Email' => $email),
            '/InsuredDetailList' => array('key' => $email, 'Active' => 'true', 'showAll' => 'false'),
        );

        $all_matches = array();
        $errors = array();
        $this->last_search_log = array();
        $this->last_search_log[] = "Search for Email: '$email'";

        foreach ($endpoints as $path => $args) {
            $url = add_query_arg($args, $this->api_url . $path);
            $response = wp_remote_get($url, array(
                'headers' => array(
                    'Authorization' => 'Bearer ' . $token,
                    'Content-Type' => 'application/json',
                ),
            ));

            if (is_wp_error($response)) {
                $errors[] = "$path: WP Error " . $response->get_error_message();
                continue;
            }

            $code = wp_remote_retrieve_response_code($response);
            $body_raw = wp_remote_retrieve_body($response);
            $body = json_decode($body_raw, true);

            if ($code == 200 && !empty($body) && is_array($body)) {
                $this->last_search_log[] = "Endpoint '$path' returned " . count($body) . " results.";
                foreach ($body as $match) {
                    $all_matches[] = $match;
                }
            } else {
                $errors[] = "$path: Status $code " . (empty($body) ? "No Match" : substr($body_raw, 0, 100));
            }
        }

        if (empty($all_matches)) {
            $this->last_error = implode(' | ', $errors);
            $this->last_search_log[] = "No accounts found for this email.";
            return false;
        }

        // If only one match, return it
        if (count($all_matches) === 1) {
            $this->last_search_log[] = "Single match found. Returning result.";
            return $all_matches[0];
        }

        // Multiple results + No Name provided -> Return first one (Legacy Behavior)
        if (empty($match_name)) {
            $this->last_search_log[] = "Multiple matches found but no Name provided for comparison. Returning first result.";
            return $all_matches[0];
        }

        // Multiple results + Name Provided -> SMART MATCHING (v12.0.3 Improved)
        $best_match = $all_matches[0];
        $best_score = 999;

        // Normalize Target Name: lower, trim, remove common punctuation
        $target_name = strtolower(trim($match_name));
        $target_name = preg_replace('/[,.]/', '', $target_name);

        $this->last_search_log[] = "Scoring against Target: '$target_name'";

        foreach ($all_matches as $match) {
            // Expanded Name Scouting (v12.0.3/v12.0.4)
            $possible_names = array(
                rgar($match, 'FullName'),
                rgar($match, 'Name'),
                rgar($match, 'commercialName'), // NEW in v12.0.4
                rgar($match, 'businessName'),
                rgar($match, 'insuredName'),
                rgar($match, 'CompanyName'),
                rgar($match, 'BusinessName'),
                rgar($match, 'insured_name'), // lowercase variant
                trim(rgar($match, 'FirstName', '') . ' ' . rgar($match, 'LastName', '')),
                trim(rgar($match, 'insuredFirstName', '') . ' ' . rgar($match, 'insuredLastName', ''))
            );

            $m_name = '';
            foreach ($possible_names as $p_name) {
                if (!empty($p_name)) {
                    $m_name = $p_name;
                    break;
                }
            }

            if (empty($m_name)) {
                // KEY DISCOVERY (Only for the first failure to keep logs clean)
                if (count($this->last_search_log) < 15) {
                    $keys = array_keys($match);
                    $this->last_search_log[] = "- ID: " . rgar($match, 'databaseId', 'Unknown') . " | Name: [NOT FOUND] | Available Keys: " . implode(', ', array_slice($keys, 0, 15)) . "...";
                }

                // LAST RESORT: Search the entire JSON object for the target name (v12.0.3 Fuzzy Match)
                $json_body = strtolower(json_encode($match));
                if (strpos($json_body, $target_name) !== false) {
                    $score = 5; // Direct inclusion in body is good, but not perfect
                    $this->last_search_log[] = "  (Fuzzy Match!) Target found somewhere in account JSON.";
                } else {
                    $score = 999;
                }
            } else {
                $m_name_clean = strtolower(trim($m_name));
                $m_name_clean = preg_replace('/[,.]/', '', $m_name_clean);
                $score = levenshtein($target_name, $m_name_clean);
                $this->last_search_log[] = "- ID: " . rgar($match, 'databaseId', 'Unknown') . " | Found Name: '$m_name' | Score: $score";
            }

            if ($score < $best_score) {
                $best_score = $score;
                $best_match = $match;
            }
        }

        $this->last_search_log[] = "Conclusion: Best match is ID " . rgar($best_match, 'databaseId', 'Unknown') . " with score $best_score.";

        return $best_match;
    }

    /**
     * Search for an Account (Insured) by Name (First Last)
     * Fallback method if email fails.
     */
    public function search_account_by_name($name_string)
    {
        $token = $this->get_token();
        if (!$token) {
            return false;
        }

        $parts = explode(' ', $name_string, 2);
        $first = $parts[0];
        $last = isset($parts[1]) ? $parts[1] : '';

        $endpoints = array(
            '/Customers/GetCustomers' => array('FirstName' => $first, 'LastName' => $last),
            '/InsuredDetailList' => array('FirstName' => $first, 'LastName' => $last, 'MiddleName' => '', 'Active' => 'true', 'showAll' => 'false'),
        );

        $errors = array();

        foreach ($endpoints as $path => $args) {
            $url = add_query_arg($args, $this->api_url . $path);
            $response = wp_remote_get($url, array(
                'headers' => array(
                    'Authorization' => 'Bearer ' . $token,
                    'Content-Type' => 'application/json',
                ),
            ));

            if (is_wp_error($response)) {
                $errors[] = "$path: WP Error " . $response->get_error_message();
                continue;
            }

            $code = wp_remote_retrieve_response_code($response);
            $body_raw = wp_remote_retrieve_body($response);
            $body = json_decode($body_raw, true);

            if ($code == 200 && !empty($body) && is_array($body) && isset($body[0])) {
                return $body[0];
            }

            $errors[] = "$path: Status $code " . (empty($body) ? "No Match" : substr($body_raw, 0, 100));
        }

        $this->last_error = implode(' | ', $errors);
        return false;
    }

    /**
     * Add Task (Dynamically configured endpoint)
     */
    public function create_task($insured_id, $title, $description = '', $extra_fields = array())
    {
        $token = $this->get_token();
        if (!$token)
            return false;

        // Primary endpoint for creating tasks as identified in documentation
        // Defaulting to Zapier endpoint since it's the most flexible and documented
        $endpoint = $this->clean_endpoint(get_option('gai_task_create_endpoint', '/Zapier/InsertTask'));
        $url = $this->api_url . $endpoint;

        $data = array(
            'insured_database_id' => $insured_id,
            'title' => $title,
            'description' => $description,
            'status' => 'Open',
            'is_completed' => false,
            'is_closed' => false,
            'is_active' => true,
            'IsActive' => true,
            'percentage_complete' => 0,
        );

        // Merge extra fields (Category, DueDate, Agent, etc)
        // Zapier endpoint expects snake_case: category_name, due_date, assigned_to (array)
        if (!empty($extra_fields)) {
            $data = array_merge($data, $extra_fields);
        }

        $body_json = json_encode($data);
        $this->last_payload = $body_json;

        $response = wp_remote_post($url, array(
            'headers' => array(
                'Authorization' => 'Bearer ' . $token,
                'Content-Type' => 'application/json',
            ),
            'body' => $body_json,
        ));

        if (is_wp_error($response)) {
            $this->last_error = "WP_Error: " . $response->get_error_message();
            return false;
        }

        $code = wp_remote_retrieve_response_code($response);
        $body_raw = wp_remote_retrieve_body($response);
        $body = json_decode($body_raw, true);

        if ($code != 200 && $code != 201) {
            $this->last_error = "HTTP $code: " . substr($body_raw, 0, 500);
            return false;
        }

        if (isset($body['data']['database_id'])) {
            return $body['data']['database_id'];
        }

        if (isset($body['database_id'])) {
            return $body['database_id'];
        }

        if (isset($body['databaseId'])) {
            return $body['databaseId'];
        }

        $this->last_error = "Missing database_id in response. Body: " . substr($body_raw, 0, 500);
        return false;
    }

    /**
     * Get Modified Tasks (for Sync)
     * Limit to recent changes to avoid timeouts.
     */
    public function get_modified_tasks($since_datetime)
    {
        $token = $this->get_token();
        if (!$token)
            return false;

        // Endpoint guess: /api/Task/Search or /api/Tasks since we don't have docs.
        // Strategy: Use a configurable endpoint for reading tasks too.
        $endpoint = $this->clean_endpoint(get_option('gai_task_search_endpoint', '/Task/Search'));

        $url = add_query_arg(array(
            'lastModified' => $since_datetime, // Format: YYYY-MM-DDTHH:MM:SS
            // 'page' => 1, // implementation of pagination if needed later
        ), $this->api_url . $endpoint);

        error_log("NowCerts API: Fetching modified tasks from $url");

        $response = wp_remote_get($url, array(
            'headers' => array(
                'Authorization' => 'Bearer ' . $token,
                'Content-Type' => 'application/json',
            ),
        ));

        if (is_wp_error($response)) {
            error_log("NowCerts API: Fetching tasks failed! WP_Error: " . $response->get_error_message());
            return false;
        }

        $code = wp_remote_retrieve_response_code($response);
        $body_raw = wp_remote_retrieve_body($response);
        error_log("NowCerts API: Fetch Response Code $code. Body length: " . strlen($body_raw));

        if ($code != 200) {
            error_log("NowCerts API: Non-200 response: " . substr($body_raw, 0, 500));
        }

        $body = json_decode($body_raw, true);
        return is_array($body) ? $body : array();
    }

    /**
     * Update Task Status
     */
    public function update_task_status($task_id, $status, $extra = array())
    {
        $token = $this->get_token();
        if (!$token)
            return false;

        // Assuming Update endpoint structure (Zapier version is proven to exist)
        $url = $this->api_url . '/Zapier/UpdateTask';

        $data = array(
            'database_id' => $task_id,
            'databaseId' => $task_id, // Dual-ID support
            'status' => $status,
        );

        // Merge extra mandatory fields (title, priority, due_date)
        if (!empty($extra)) {
            $data = array_merge($data, $extra);
        }

        // Ensure defaults for mandatory fields if not provided
        if (!isset($data['priority']))
            $data['priority'] = 'Normal';

        if (!isset($data['completion'])) {
            // Auto-complete if status is Closed/Completed
            if (strcasecmp($status, 'Closed') === 0 || strcasecmp($status, 'Completed') === 0) {
                $data['completion'] = 100;
                $data['PercentageComplete'] = 100;
                $data['is_completed'] = true;
                $data['is_closed'] = true;
                $data['isCompleted'] = true;
                $data['IsClosed'] = true;
            } else {
                $data['completion'] = 0;
                $data['PercentageComplete'] = 0;
                $data['is_completed'] = false;
                $data['is_closed'] = false;
                $data['isCompleted'] = false;
                $data['IsClosed'] = false;
                $data['is_active'] = true;
                $data['IsActive'] = true;
                $data['percentage_complete'] = 0;
                // Force Capital Status as well
                $data['Status'] = $status;
            }
        } else {
            // Ensure boolean flags match completion percentage (v12.0.6/v12.0.7)
            $is_comp = ($data['completion'] >= 100);
            $data['is_completed'] = $is_comp;
            $data['is_closed'] = $is_comp;
            $data['isCompleted'] = $is_comp;
            $data['IsClosed'] = $is_comp;
            $data['is_active'] = !$is_comp;
            $data['IsActive'] = !$is_comp;
            $data['percentage_complete'] = $data['completion'];
            $data['PercentageComplete'] = $data['completion'];
            $data['Status'] = $status;
        }

        // Ensure insured_database_id is properly keyed if provided in $extra
        if (isset($extra['insured_id'])) {
            $data['insured_database_id'] = $extra['insured_id'];
            $data['insured_databaseId'] = $extra['insured_id']; // Dual-ID support
        }

        $body_json = json_encode($data);
        $this->last_payload = $body_json; // Store for logging

        $response = wp_remote_post($url, array(
            'headers' => array(
                'Authorization' => 'Bearer ' . $token,
                'Content-Type' => 'application/json',
            ),
            'body' => $body_json,
        ));

        if (is_wp_error($response)) {
            $this->last_error = "WP_Error: " . $response->get_error_message();
            return false;
        }

        $code = wp_remote_retrieve_response_code($response);
        $body = wp_remote_retrieve_body($response);

        if ($code != 200 && $code != 201) {
            $this->last_error = "HTTP $code: " . substr($body, 0, 2000);
            return false;
        }

        return true;
    }

    /**
     * TEST CONNECTION (For Debugging)
     */
    public function test_connection()
    {
        // Force fresh request for debugging
        $response = wp_remote_post($this->api_url . '/token', array(
            'body' => http_build_query(array(
                'grant_type' => 'password',
                'username' => $this->get_username(),
                'password' => $this->get_password(),
                'client_id' => 'ngAuthApp'
            )),
            'headers' => array('Content-Type' => 'application/x-www-form-urlencoded'),
        ));

        if (is_wp_error($response)) {
            return array('success' => false, 'message' => 'WP Error: ' . $response->get_error_message());
        }

        $code = wp_remote_retrieve_response_code($response);
        $body = wp_remote_retrieve_body($response);
        $data = json_decode($body, true);

        if (isset($data['access_token'])) {
            return array('success' => true, 'message' => 'Connected! Access Token received.', 'expires_in' => $data['expires_in']);
        }

        return array(
            'success' => false,
            'message' => 'Auth Failed',
            'http_code' => $code,
            'raw_body' => $body,
            'json_parse_error' => json_last_error_msg()
        );
    }

    /**
     * DISCOVER ENDPOINTS (Blind Implementation Tool)
     */
    public function discover_endpoints()
    {
        $token = $this->get_token();
        if (!$token) {
            return array('success' => false, 'message' => 'Cannot auth.');
        }

        // 1. Discover Create (Insert) Endpoint
        $create_candidates = array(
            '/Zapier/InsertTask',
            '/Task/Insert',
            '/Tasks/Insert',
            '/InsuredTask/Insert',
            '/Task/InsertUpdate',
        );

        $found_create = 'Default: /Zapier/InsertTask';
        foreach ($create_candidates as $uri) {
            $uri = $this->clean_endpoint($uri);
            $response = wp_remote_post($this->api_url . $uri, array(
                'headers' => array('Authorization' => 'Bearer ' . $token, 'Content-Type' => 'application/json'),
                'body' => json_encode(array('title' => 'Probe')),
            ));
            $code = wp_remote_retrieve_response_code($response);
            if ($code != 404) {
                update_option('gai_task_create_endpoint', $uri);
                $found_create = $uri;
                break;
            }
        }

        // 2. Discover Search (Sync) Endpoint
        $search_candidates = array(
            '/Zapier/GetTasks',
            '/Tasks/Search',
            '/Task/Search',
            '/Tasks',
            '/Insured/GetTasks',
        );

        $found_search = 'Default: /Task/Search';
        foreach ($search_candidates as $uri) {
            $uri = $this->clean_endpoint($uri);
            $response = wp_remote_get(add_query_arg('lastModified', date('Y-m-d'), $this->api_url . $uri), array(
                'headers' => array('Authorization' => 'Bearer ' . $token),
            ));
            $code = wp_remote_retrieve_response_code($response);
            if ($code != 404) {
                update_option('gai_task_search_endpoint', $uri);
                $found_search = $uri;
                break;
            }
        }

        return array(
            'success' => true,
            'message' => "Discovery Complete!",
            'create_endpoint' => $found_create,
            'search_endpoint' => $found_search
        );
    }

    /**
     * Fetch Valid Statuses
     * Ideally there is an endpoint for this.
     */
    public function get_valid_statuses()
    {
        $token = $this->get_token();
        if (!$token)
            return array();

        $endpoints = array('/Tasks/GetStatuses', '/Task/Statuses', '/Zapier/GetStatuses');
        $all_statuses = array();

        foreach ($endpoints as $path) {
            $response = wp_remote_get($this->api_url . $path, array(
                'headers' => array('Authorization' => 'Bearer ' . $token)
            ));
            if (!is_wp_error($response) && wp_remote_retrieve_response_code($response) == 200) {
                $body = json_decode(wp_remote_retrieve_body($response), true);
                if (is_array($body)) {
                    foreach ($body as $item) {
                        if (isset($item['name']))
                            $all_statuses[] = $item['name'];
                        elseif (isset($item['StatusName']))
                            $all_statuses[] = $item['StatusName'];
                        elseif (is_string($item))
                            $all_statuses[] = $item;
                    }
                }
            }
        }

        $all_statuses = array_unique($all_statuses);
        if (!empty($all_statuses)) {
            sort($all_statuses);
            return $all_statuses;
        }

        // Fallback list of observed/common NowCerts statuses
        return array('Open', 'InProgress', 'Completed', 'Cancelled', 'Deferred', 'Postponed');
    }
}
