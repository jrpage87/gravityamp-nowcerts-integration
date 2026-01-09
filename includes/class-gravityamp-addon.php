<?php

GFForms::include_addon_framework();

class GravityAMP_AddOn extends GFAddOn
{

    protected $_version = '1.0';
    protected $_min_gravityforms_version = '1.9';
    protected $_slug = 'gravityamp-nowcerts';
    protected $_path = 'gravityamp-connector/gravityamp-connector.php';
    protected $_full_path = __FILE__;
    protected $_title = 'GravityAMP NowCerts Integration';
    protected $_short_title = 'NowCerts';

    private static $_instance = null;

    /**
     * Get an instance of this class.
     */
    public static function get_instance()
    {
        if (self::$_instance == null) {
            self::$_instance = new GravityAMP_AddOn();
        }

        return self::$_instance;
    }

    /**
     * Enqueue Scripts
     */
    public function scripts()
    {
        $scripts = array(
            array(
                'handle' => 'gform_gravityforms',
                'enqueue' => array(
                    array(
                        'admin_page' => array('form_settings'),
                        'tab' => $this->_slug,
                    ),
                ),
            ),
            array(
                'handle' => 'gform_forms',
                'enqueue' => array(
                    array(
                        'admin_page' => array('form_settings'),
                        'tab' => $this->_slug,
                    ),
                ),
            ),
            array(
                'handle' => 'gai_settings_js',
                'type' => 'js',
                'inline' => '
                    jQuery(document).ready(function($) {
                        function checkSyncFreq() {
                            var $select = $("[name$=\'sync_frequency\']");
                            if (!$select.length) {
                                // Fallback for some GF versions
                                $select = $("select").filter(function() { return (this.name || "").indexOf("sync_frequency") !== -1; });
                            }
                            if (!$select.length) return;
                            
                            var val = parseInt($select.val());
                            if (val > 0 && val < 600) {
                                $("#gai-sync-warning").slideDown();
                            } else {
                                $("#gai-sync-warning").slideUp();
                            }
                        }
                        $(document).on("change", "select", checkSyncFreq);
                        setTimeout(checkSyncFreq, 1000);
                        $(document).on("click", ".gform-settings-tab-link, .nav-tab", function() { setTimeout(checkSyncFreq, 600); });
                    });
                ',
                'enqueue' => array(
                    array(
                        'admin_page' => array('form_settings', 'plugin_settings'),
                    ),
                ),
            ),
        );

        return array_merge(parent::scripts(), $scripts);
    }

    /**
     * Enqueue Styles
     */
    public function styles()
    {
        $styles = array(
            array(
                'handle' => 'gform_admin',
                'enqueue' => array(
                    array(
                        'admin_page' => array('form_settings'),
                        'tab' => $this->_slug,
                    ),
                ),
            ),
        );

        return array_merge(parent::styles(), $styles);
    }

    /**
     * Plugin Settings (Global)
     * API Username / Password
     */
    public function plugin_settings_fields()
    {
        return array(
            array(
                'title' => 'NowCerts API Configuration',
                'fields' => array(
                    array(
                        'name' => 'api_username',
                        'label' => 'API Username',
                        'type' => 'text',
                        'class' => 'medium',
                        'feedback_callback' => array($this, 'is_valid_setting'),
                    ),
                    array(
                        'name' => 'api_password',
                        'label' => 'API Password',
                        'type' => 'text',
                        'inputType' => 'password',
                        'class' => 'medium',
                        'feedback_callback' => array($this, 'is_valid_setting'),
                    ),
                    array(
                        'name' => 'sync_frequency',
                        'label' => 'Sync Frequency',
                        'type' => 'select',
                        'choices' => array(
                            array('label' => '30 Seconds', 'value' => '30'),
                            array('label' => '1 Minute', 'value' => '60'),
                            array('label' => '5 Minutes', 'value' => '300'),
                            array('label' => '10 Minutes (Recommended)', 'value' => '600'),
                            array('label' => '30 Minutes', 'value' => '1800'),
                            array('label' => '1 Hour', 'value' => '3600'),
                            array('label' => '12 Hours', 'value' => '43200'),
                            array('label' => '24 Hours', 'value' => '86400'),
                        ),
                        'default_value' => '600',
                        'tooltip' => 'Select how often to check NowCerts for status updates.',
                        'description' => '
                            <div id="gai-sync-warning" style="display:none; margin-top:10px; padding:12px; background:#fff8e5; border-left:4px solid #ffb900; color:#444; border-radius:3px; box-shadow:0 1px 3px rgba(0,0,0,0.1);">
                                <strong style="color:#d99000;">⚠️ High Frequency Warning:</strong> Selecting a frequency below 10 minutes may increase server resource usage and could potentially hit NowCerts API rate limits.
                            </div>
                        ',
                    ),
                    array(
                        'name' => 'debug_console',
                        'label' => 'Debug Console',
                        'type' => 'html',
                        'html' => '
                            <div style="margin-top:10px;">
                                <button id="gai-test-connection" class="button button-secondary">Test Connection</button>
                                <button id="gai-discover-endpoints" class="button button-secondary">Discover Task Endpoint</button>
                                <button id="gai-get-statuses" class="button button-secondary">Show Valid Statuses</button>
                                <button id="gai-view-logs" class="button button-secondary">View Sync Logs</button>
                                <button id="gai-reset-timer" class="button button-secondary">Reset Sync Timer</button>
                                <button id="gai-force-sync" class="button button-primary">Force Sync Now</button>
                                <div id="gai-debug-output" style="margin-top:15px; background:#f9f9f9; border:1px solid #ddd; padding:10px; min-height:80px; font-family:monospace; font-size:12px; white-space:pre-wrap; overflow-x:auto; line-height:1.4;">
                                    <em>Click "Test Connection" to verify credentials or "Force Sync" to manually trigger checking NowCerts...</em>
                                </div>
                            </div>
                            <script>
                            jQuery(document).ready(function($) {
                                $("#gai-get-statuses").click(function(e) {
                                    e.preventDefault();
                                    var $btn = $(this);
                                    var $output = $("#gai-debug-output");
                                    
                                    $btn.prop("disabled", true).text("Fetching...");
                                    $output.html("<strong>Fetching valid statuses...</strong>");
                                    
                                    $.post(ajaxurl, {
                                        action: "gai_get_statuses",
                                        nonce: "' . wp_create_nonce('gai_debug_nonce') . '"
                                    }, function(response) {
                                        $btn.prop("disabled", false).text("Show Valid Statuses");
                                        if (response.success) {
                                            $output.html("<strong>Valid NowCerts Statuses:</strong>\n" + response.statuses.join(", "));
                                        } else {
                                            $output.html("<span style=\'color:red\'><strong>Failed!</strong></span>\n" + response.message);
                                        }
                                    });
                                });

                                $("#gai-test-connection").click(function(e) {
                                    e.preventDefault();
                                    var $btn = $(this);
                                    var $output = $("#gai-debug-output");
                                    
                                    $btn.prop("disabled", true).text("Testing...");
                                    $output.html("<strong>Testing connection...</strong>");
                                    
                                    $.post(ajaxurl, {
                                        action: "gai_test_connection",
                                        nonce: "' . wp_create_nonce('gai_debug_nonce') . '"
                                    }, function(response) {
                                        $btn.prop("disabled", false).text("Test Connection");
                                        if (response.success) {
                                            $output.html("<span style=\'color:green\'><strong>Success!</strong></span>\n" + response.message);
                                        } else {
                                            $output.html("<span style=\'color:red\'><strong>Failed!</strong></span>\n" + response.message + "\n\n" + JSON.stringify(response, null, 2));
                                        }
                                    }).fail(function() {
                                        $btn.prop("disabled", false).text("Test Connection");
                                        $output.html("<span style=\'color:red\'><strong>Error:</strong></span> Server request failed.");
                                    });
                                });

                                $("#gai-discover-endpoints").click(function(e) {
                                    e.preventDefault();
                                    var $btn = $(this);
                                    var $output = $("#gai-debug-output");
                                    
                                    $btn.prop("disabled", true).text("Scanning...");
                                    $output.html("<strong>Scanning for valid Task endpoints...</strong> (This may take 10-15 seconds)");
                                    
                                    $.post(ajaxurl, {
                                        action: "gai_discover_endpoints",
                                        nonce: "' . wp_create_nonce('gai_debug_nonce') . '"
                                    }, function(response) {
                                        $btn.prop("disabled", false).text("Discover Task Endpoint");
                                        if (response.success) {
                                            $output.html("<span style=\'color:green\'><strong>Found!</strong></span>\n" + response.message + "\n\nFull Scan Results:\n" + JSON.stringify(response.results, null, 2));
                                        } else {
                                            $output.html("<span style=\'color:red\'><strong>No Endpoint Found.</strong></span>\n" + response.message + "\n\nScan Results (404 = doesn\'t exist, 405 = wrong method, 400 = bad data but valid URI):\n" + JSON.stringify(response.results, null, 2));
                                        }
                                    }).fail(function() {
                                        $btn.prop("disabled", false).text("Discover Task Endpoint");
                                        $output.html("<span style=\'color:red\'><strong>Error:</strong></span> Server request failed.");
                                    });
                                });

                                $("#gai-view-logs").click(function(e) {
                                    e.preventDefault();
                                    var $btn = $(this);
                                    var $output = $("#gai-debug-output");
                                    
                                    $btn.prop("disabled", true).text("Reading Logs...");
                                    $output.html("<strong>Reading log file...</strong>");
                                    
                                    $.post(ajaxurl, {
                                        action: "gai_view_logs",
                                        nonce: "' . wp_create_nonce('gai_debug_nonce') . '"
                                    }, function(response) {
                                        $btn.prop("disabled", false).text("View Sync Logs");
                                        if (response.success) {
                                            $output.html("<strong>Recent Sync Logs:</strong>\n\n" + response.logs);
                                        } else {
                                            $output.html("<span style=\'color:red\'><strong>Notice:</strong></span> " + response.message);
                                        }
                                    }).fail(function() {
                                        $btn.prop("disabled", false).text("View Sync Logs");
                                        $output.html("<span style=\'color:red\'><strong>Error:</strong></span> Could not retrieve logs.");
                                    });
                                });

                                $("#gai-force-sync").click(function(e) {
                                    e.preventDefault();
                                    var $btn = $(this);
                                    var $output = $("#gai-debug-output");
                                    
                                    $btn.prop("disabled", true).text("Syncing...");
                                    $output.html("<strong>Triggering Sync Engine...</strong>");
                                    
                                    $.post(ajaxurl, {
                                        action: "gai_force_sync",
                                        nonce: "' . wp_create_nonce('gai_debug_nonce') . '"
                                    }, function(response) {
                                        $btn.prop("disabled", false).text("Force Sync Now");
                                        if (response.success) {
                                            $output.html("<span style=\'color:green\'><strong>Sync Triggered!</strong></span>\n\n" + (response.data || "Check logs for results."));
                                        } else {
                                            $output.html("<span style=\'color:red\'><strong>Failed!</strong></span>\n\n" + response.data);
                                        }
                                    }).fail(function() {
                                        $btn.prop("disabled", false).text("Force Sync Now");
                                        $output.html("<span style=\'color:red\'><strong>Error:</strong></span> Server request failed.");
                                    });
                                });

                                $("#gai-reset-timer").click(function(e) {
                                    e.preventDefault();
                                    var $btn = $(this);
                                    var $output = $("#gai-debug-output");
                                    
                                    if (!confirm("Are you sure you want to reset the sync timer? This will re-process changes from the last 24 hours.")) return;

                                    $btn.prop("disabled", true).text("Resetting...");
                                    $output.html("<strong>Resetting sync window...</strong>");
                                    
                                    $.post(ajaxurl, {
                                        action: "gai_reset_sync_timer",
                                        nonce: "' . wp_create_nonce('gai_debug_nonce') . '"
                                    }, function(response) {
                                        $btn.prop("disabled", false).text("Reset Sync Timer");
                                        if (response.success) {
                                            $output.html("<span style=\'color:green\'><strong>Timer Reset!</strong></span>\n\n" + response.data);
                                        } else {
                                            $output.html("<span style=\'color:red\'><strong>Failed!</strong></span>\n\n" + response.data);
                                        }
                                    });
                                });

                                // Support for Frequency Warning - Reinforce here for direct execution
                                function checkSyncFreq() {
                                    var $select = $("[name$=\'sync_frequency\']");
                                    if (!$select.length) return;
                                    var val = parseInt($select.val());
                                    if (val > 0 && val < 600) {
                                        $("#gai-sync-warning").slideDown();
                                    } else {
                                        $("#gai-sync-warning").slideUp();
                                    }
                                }
                                $(document).on("change", "[name$=\'sync_frequency\']", checkSyncFreq);
                                setTimeout(checkSyncFreq, 1000);
                            });
                            </script>
                        ',
                    )
                )
            )
        );
    }

    /**
     * Form Settings (Per Form)
     * Status Mapping & Field Mapping
     */
    public function form_settings_fields($form)
    {
        return array(
            array(
                'title' => 'NowCerts Task Mapping',
                'fields' => array(
                    array(
                        'label' => 'Enable Integration',
                        'type' => 'checkbox',
                        'name' => 'enabled',
                        'choices' => array(
                            array('label' => 'Create NowCerts Tasks for this form', 'name' => 'enabled')
                        )
                    ),
                    array(
                        'name' => 'task_title',
                        'label' => 'Task Title',
                        'type' => 'text',
                        'class' => 'medium merge-tag-support',
                        'merge_tags' => true,
                        'tooltip' => 'Enter the task title. You can use merge tags (e.g., {Form Title} or {Name:1}).'
                    ),
                    array(
                        'name' => 'task_description',
                        'label' => 'Description',
                        'type' => 'textarea',
                        'class' => 'medium merge-tag-support',
                        'merge_tags' => true,
                        'tooltip' => 'Enter the task description. You can use merge tags.'
                    ),
                    array(
                        'name' => 'field_map',
                        'label' => 'Standard Field Mapping',
                        'type' => 'field_map',
                        'field_map' => array(
                            array('name' => 'insured_email', 'label' => 'Insured Email', 'required' => true, 'field_type' => array('email', 'hidden')),
                            array('name' => 'insured_name', 'label' => 'Insured Name', 'required' => false, 'field_type' => array('name', 'text', 'hidden')),
                            array('name' => 'task_due_date', 'label' => 'Due Date', 'required' => false, 'field_type' => array('date', 'hidden')),
                            array('name' => 'task_category', 'label' => 'Category', 'required' => false),
                            array('name' => 'task_agent', 'label' => 'Assigned Agent', 'required' => false),
                            array('name' => 'task_workgroup', 'label' => 'Assigned Workgroup Name', 'required' => false),
                            array('name' => 'task_workgroup_id', 'label' => 'Assigned Workgroup ID', 'required' => false),
                            array('name' => 'status_field', 'label' => 'Board Lane Field', 'required' => false, 'tooltip' => 'Select the field that Gravity Board uses for lanes. This enables the safety net to update NowCerts if you manually edit the entry.'),
                        ),
                        'tooltip' => '<h6>Field Mapping</h6>Map your form fields to the corresponding NowCerts Task fields.',
                    ),
                    array(
                        'name' => 'status_mapping_text',
                        'label' => 'Status Mapping',
                        'type' => 'textarea',
                        'class' => 'medium',
                        'tooltip' => 'Enter one mapping per line: [Board Lane] | [NowCerts Status]. Example: Not Started | Open',
                        'description' => 'Enter Lane Names and NowCerts Statuses separated by a pipe (|). One per line.<br>Example:<br>Not Started | Open<br>In Progress | Pending<br>Done | Closed',
                    ),
                    array(
                        'name' => 'workgroup_mapping_text',
                        'label' => 'Workgroup ID Mapping',
                        'type' => 'textarea',
                        'class' => 'medium',
                        'tooltip' => 'Enter one mapping per line: [Workgroup Name] | [Workgroup ID]. Example: Sales Team | 123',
                        'description' => 'Enter Workgroup Names and NowCerts Workgroup IDs separated by a pipe (|). One per line.<br>Example:<br>Sales Team | 123<br>Customer Service | 456',
                    ),
                ),
            ),
        );
    }

    // Helper to allow public access to settings
    public function get_plugin_setting($setting_name)
    {
        return $this->get_plugin_settings()[$setting_name];
    }
}
