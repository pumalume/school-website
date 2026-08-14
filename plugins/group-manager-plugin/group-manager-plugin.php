<?php
/*
Plugin Name: EH Group Manager
Description: Complete group management system with tabbed interface (add, edit, delete)
Version: 2.0
Author: Spencer Rhein
*/

defined('ABSPATH') || exit;

class EH_Group_Manager {
    private $db;
    private $table;

    public function __construct() {
        global $wpdb;
        $this->table = 'ehGroups';
        
        $this->init_hooks();
    }

    private function init_hooks() {
        add_action('wp_enqueue_scripts', [$this, 'enqueue_assets']);
        add_shortcode('eh_group_manager', [$this, 'render_manager']);
    }

    public function enqueue_assets() {
        wp_enqueue_style(
            'eh-group-manager',
            plugins_url('css/eh-group-manager.css', __FILE__),
            [],
            '2.0'
        );
        
        wp_enqueue_script(
            'eh-group-manager',
            plugins_url('js/eh-group-manager.js', __FILE__),
            [],
            '2.0',
            true
        );
    }

    public function render_manager($atts = []) {
        if (!current_user_can('manage_options')) {
            return '<p>You do not have permission to access this page.</p>';
        }

        ob_start();
        
        // Handle form submissions
        $message = $this->handle_form_submission();
        
        // Get current tab
        $current_tab = isset($_GET['tab']) ? sanitize_text_field($_GET['tab']) : 'add';
        
        ?>
        <div class="eh-manager-container">
            <h2>Group Manager</h2>
            
            <?php if ($message): ?>
                <div class="eh-alert <?php echo esc_attr($message['type']); ?>">
                    <?php echo esc_html($message['text']); ?>
                </div>
            <?php endif; ?>
            
            <!-- Tabs -->
            <div class="eh-tabs">
                <button class="eh-tab <?php echo $current_tab === 'add' ? 'active' : ''; ?>" 
                        data-tab="add">Add Group</button>
                <button class="eh-tab <?php echo $current_tab === 'manage' ? 'active' : ''; ?>" 
                        data-tab="manage">Manage Groups</button>
            </div>
            
            <!-- Tab Content -->
            <div class="eh-tab-content">
                <!-- Add Group Tab -->
                <div id="add-tab" class="eh-tab-pane <?php echo $current_tab === 'add' ? 'active' : ''; ?>">
                    <?php echo $this->render_add_form(); ?>
                </div>
                
                <!-- Manage Groups Tab -->
                <div id="manage-tab" class="eh-tab-pane <?php echo $current_tab === 'manage' ? 'active' : ''; ?>">
                    <?php echo $this->render_manage_table(); ?>
                </div>
            </div>
        </div>
        <?php
        
        return ob_get_clean();
    }

    private function get_available_days() {
        global $wpdb;
    
        // Fetch id, day_name, and start_time from ie_program_day
        $days = $wpdb->get_results(
            "SELECT id, day_name, start_time FROM ie_program_day ORDER BY day_name, start_time ASC",
            ARRAY_A
        );
    
        return !empty($days) ? $days : [];
    }


    private function handle_form_submission() {
        global $wpdb;
        
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            return null;
        }

        // Verify nonce
        if (!isset($_POST['eh_nonce']) || !wp_verify_nonce($_POST['eh_nonce'], 'eh_group_action')) {
            return ['type' => 'eh-alert-error', 'text' => 'Security check failed.'];
        }

        // Handle Add Group
       if (isset($_POST['action']) && $_POST['action'] === 'add_group') {
            $group_name = sanitize_text_field($_POST['eh_group_name']);
            $program_day_id = intval($_POST['eh_group_day']); // dropdown value
        
            // Validate that the program_day_id exists
            $valid_ids = array_column($this->get_available_days(), 'id');
            if (!in_array($program_day_id, $valid_ids)) {
                return ['type' => 'eh-alert-error', 'text' => 'Invalid day/time selected.'];
            }
        
            $success = $wpdb->insert(
                $this->table,
                [
                    'groupName' => $group_name,
                    'program_day_id' => $program_day_id
                ],
                ['%s', '%d']
            );
        
            if ($success) {
                return ['type' => 'eh-alert-success', 'text' => 'Group added successfully!'];
            } else {
                return ['type' => 'eh-alert-error', 'text' => 'Error adding group.'];
            }
        }


        // Handle Update Groups
        if (isset($_POST['action']) && $_POST['action'] === 'update_groups') {
            if (!empty($_POST['group_name']) && is_array($_POST['group_name'])) {
                $updated_count = 0;
                foreach ($_POST['group_name'] as $gid => $new_name) {
                    $gid = intval($gid);
                    $new_name = sanitize_text_field($new_name);
                    
                    if ($gid > 0 && $new_name !== '') {
                        $result = $wpdb->update(
                            $this->table,
                            ['groupName' => $new_name],
                            ['groupId' => $gid],
                            ['%s'],
                            ['%d']
                        );
                        if ($result !== false) {
                            $updated_count++;
                        }
                    }
                }
                return ['type' => 'eh-alert-success', 'text' => "Updated {$updated_count} group(s) successfully!"];
            }
        }

        // Handle Delete Group
        if (isset($_POST['action']) && $_POST['action'] === 'delete_group') {
            $group_id = intval($_POST['group_id']);
            if ($group_id > 0) {
                $deleted = $wpdb->delete(
                    $this->table,
                    ['groupId' => $group_id],
                    ['%d']
                );
                if ($deleted) {
                    return ['type' => 'eh-alert-success', 'text' => 'Group deleted successfully!'];
                } else {
                    return ['type' => 'eh-alert-error', 'text' => 'Error deleting group.'];
                }
            }
        }

        return null;
    }

    private function render_add_form() {
        $days = $this->get_available_days();
        
        ob_start();
        ?>
        <div class="eh-form-container">
            <?php if (empty($days)): ?>
                <div class="eh-alert eh-alert-error">
                    No program days found. Please add days to the ie_program_day table first.
                </div>
            <?php else: ?>
                <form method="post" class="eh-form">
                    <?php wp_nonce_field('eh_group_action', 'eh_nonce'); ?>
                    <input type="hidden" name="action" value="add_group">
                    
                    <div class="eh-form-group">
                        <label for="eh_group_name">Group Name:</label>
                        <input type="text" 
                               id="eh_group_name" 
                               name="eh_group_name" 
                               class="eh-input" 
                               required 
                               placeholder="Enter group name">
                    </div>
                    
                    <div class="eh-form-group">
                        <label for="eh_group_day">Select Day & Time:</label>
                        <select id="eh_group_day" name="eh_group_day" class="eh-select" required>
                            <option value="">-- Choose a day and time --</option>
                            <?php foreach ($days as $entry): ?>
                                <option value="<?php echo esc_attr($entry['id']); ?>">
                                    <?php echo esc_html($entry['day_name'] . ' - ' . $entry['start_time']); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    
                    <div class="eh-button-container">
                        <button type="submit" class="eh-btn eh-btn-primary">Add Group</button>
                    </div>
                </form>
            <?php endif; ?>
        </div>
        <?php
        return ob_get_clean();
    }

    private function render_manage_table() {
        global $wpdb;
        
        $groups = $wpdb->get_results(
            "SELECT g.groupId, g.groupName, d.day_name, d.start_time
             FROM {$this->table} g
             LEFT JOIN ie_program_day d ON g.program_day_id = d.id
             ORDER BY g.groupName ASC",
            ARRAY_A
        );

        
        ob_start();
        ?>
        <div class="eh-manage-container">
            <?php if (empty($groups)): ?>
                <p class="eh-no-groups">No groups found. Add your first group in the "Add Group" tab.</p>
            <?php else: ?>
                <form method="post" class="eh-manage-form">
                    <?php wp_nonce_field('eh_group_action', 'eh_nonce'); ?>
                    <input type="hidden" name="action" value="update_groups">
                    
                    <div class="eh-table-wrapper">
                        <table class="eh-table">
                            <thead>
                                <tr>
                                    <th>Current Name</th>
                                    <th>Day</th>
                                    <th>New Name</th>
                                    <th style="width: 80px; text-align: center;">Delete</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($groups as $group): ?>
                                    <?php 
                                    $gid = intval($group['groupId']);
                                    $name = $group['groupName'];
                                    ?>
                                    <tr>
                                        <td class="eh-group-current">
                                            <?php echo esc_html($name); ?>
                                        </td>
                                        <td class="eh-group-day">
                                            <?php if ($group['day_name'] && $group['start_time']): ?>
                                                <span class="eh-day-badge">
                                                    <?php echo esc_html($group['day_name'] . ' - ' . $group['start_time']); ?>
                                                </span>
                                            <?php else: ?>
                                                <span class="eh-day-badge eh-day-missing">No day assigned</span>
                                            <?php endif; ?>
                                        </td>
                                        <td class="eh-group-edit">
                                            <input type="text" 
                                                   name="group_name[<?php echo esc_attr($gid); ?>]" 
                                                   value="<?php echo esc_attr($name); ?>" 
                                                   class="eh-input">
                                        </td>
                                        <td class="eh-group-actions" style="text-align: center;">
                                            <button type="button" 
                                                    class="eh-btn-delete" 
                                                    data-group-id="<?php echo esc_attr($gid); ?>"
                                                    data-group-name="<?php echo esc_attr($name); ?>"
                                                    aria-label="Delete group <?php echo esc_attr($name); ?>">
                                                ×
                                            </button>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    
                    <div class="eh-button-container">
                        <button type="submit" class="eh-btn eh-btn-primary">Save Changes</button>
                    </div>
                </form>
                
                <!-- Hidden delete form -->
                <form id="delete-form" method="post" style="display: none;">
                    <?php wp_nonce_field('eh_group_action', 'eh_nonce'); ?>
                    <input type="hidden" name="action" value="delete_group">
                    <input type="hidden" name="group_id" id="delete-group-id">
                </form>
            <?php endif; ?>
        </div>
        <?php
        return ob_get_clean();
    }
}

// Initialize plugin
new EH_Group_Manager();