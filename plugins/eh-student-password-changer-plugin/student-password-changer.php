<?php
/*
Plugin Name: Student Password Changer
Description: Allows admin users to change the WordPress password for student accounts using a shortcode.
Version: 2.0
*/

if (!defined('ABSPATH')) exit; // Exit if accessed directly

// Word list for random passwords (human-friendly)
$words = ['soft','pink','fast','blue','green','happy','sun','rabbit','tree','cloud','sunny','star','moon','river','wind','fire','sky','stone','leaf','rain'];

/**
 * Generates a random two-word password from a predefined list.
 *
 * @param array $words The list of words to use.
 * @return string The generated password.
 */
function generate_random_word_password($words) {
    $first = $words[array_rand($words)];
    $second = $words[array_rand($words)];
    return $first . $second;
}

/**
 * Enqueues the plugin's scripts and styles.
 */
add_action('wp_enqueue_scripts', 'spc_enqueue_scripts');
function spc_enqueue_scripts() {
    if (is_admin()) {
        return; // Don't enqueue in admin area
    }

    // Enqueue CSS
    wp_enqueue_style(
        'spc-styles',
        plugin_dir_url(__FILE__) . 'css/spc-styles.css',
        [],
        '2.0'
    );

    // Enqueue JS
    wp_enqueue_script(
        'spc-ajax-script',
        plugin_dir_url(__FILE__) . 'js/spc-ajax.js',
        ['jquery'],
        '2.0',
        true
    );

    // Pass PHP variables to JS
    wp_localize_script(
        'spc-ajax-script',
        'spc_ajax_object',
        [
            'ajax_url' => admin_url('admin-ajax.php'),
            'nonce'    => wp_create_nonce('spc-nonce')
        ]
    );
}

/**
 * Renders the shortcode form for selecting a group.
 * @return string The HTML output for the form.
 */
add_shortcode('spc_student_password_changer', 'render_password_change_form');
function render_password_change_form() {
    if (!current_user_can('administrator')) {
        return '<p>You do not have permission to access this page.</p>';
    }

    $groups = eh_get_all_student_groups();

    ob_start();
    ?>
    <div class="spc-container">
        <h2>Student Password Management</h2>
        
        <div class="spc-group-selector">
            <label for="spc-group-select">Select a Group:</label>
            <select id="spc-group-select" name="group_id" class="spc-dropdown">
                <option value="">-- Select a Group --</option>
                <?php foreach ($groups as $group): ?>
                    <option value="<?php echo esc_attr($group->groupId); ?>">
                        <?php echo esc_html($group->groupName); ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        
        <div id="spc-students-list"></div>
    </div>
    <?php
    return ob_get_clean();
}

/**
 * AJAX handler to get students by group and return the HTML list.
 */
add_action('wp_ajax_spc_get_students_by_group', 'spc_get_students_by_group_handler');
function spc_get_students_by_group_handler() {
    check_ajax_referer('spc-nonce', 'security');

    if (!current_user_can('administrator')) {
        wp_die('You do not have permission.');
    }

    $group_id = intval($_POST['group_id']);
    $students = eh_get_students_by_group_id($group_id);

    if (empty($students)) {
        echo '<p class="spc-no-students">No students found for this group.</p>';
        wp_die();
    }

    echo '<div class="spc-students-grid">';
    
    foreach ($students as $student) {
        $student_id = intval($student->studentId);
        $full_name = esc_html($student->firstName . ' ' . $student->lastName);
        ?>
        <div class="spc-student-card" data-student-id="<?php echo esc_attr($student_id); ?>">
            <div class="spc-student-name"><?php echo $full_name; ?></div>
            <div class="spc-password-section">
                <span class="spc-password-label">Password:</span>
                <span class="spc-password-value" data-password="">
                    <span class="spc-password-placeholder">Click Reset</span>
                    <span class="spc-password-text" style="display:none;"></span>
                </span>
                <button class="spc-copy-btn" style="display:none;" title="Copy to clipboard">
                    📋
                </button>
            </div>
            <button class="spc-reset-btn" data-user-id="<?php echo esc_attr($student_id); ?>">
                Reset Password
            </button>
        </div>
        <?php
    }
    
    echo '</div>';
    wp_die();
}

/**
 * AJAX handler for resetting a student's password.
 */
add_action('wp_ajax_spc_reset_password', 'spc_reset_password_handler');
function spc_reset_password_handler() {
    check_ajax_referer('spc-nonce', 'security');

    if (!current_user_can('administrator')) {
        wp_send_json_error('You do not have permission.');
    }

    global $wpdb, $words;
    $user_id = intval($_POST['user_id']);
    $new_password = generate_random_word_password($words);
    
    // Set the new password
    wp_set_password($new_password, $user_id);

    $user_info = get_userdata($user_id);
    if ($user_info) {
        wp_send_json_success([
            'password' => $new_password,
            'user_name' => $user_info->display_name
        ]);
    } else {
        wp_send_json_error(['message' => 'User not found.']);
    }

    wp_die();
}

/**
 * Get all student groups.
 */
function eh_get_all_student_groups() {
    global $wpdb;
    $table_name = 'ehGroups';

    $groups = $wpdb->get_results("
        SELECT groupId, groupName
        FROM $table_name
        ORDER BY groupName ASC
    ");

    return $groups;
}

/**
 * Get students by a specific group ID.
 *
 * @param int $group_id The ID of the group to filter by.
 * @return array An array of objects with student info.
 */
function eh_get_students_by_group_id($group_id) {
    global $wpdb;
    $student_groups_table = 'ehStudentsGroup';
    $students_table       = 'ehStudents';

    $sql = $wpdb->prepare("
        SELECT 
            s.studentId, 
            s.firstName, 
            s.lastName
        FROM $student_groups_table AS sg
        INNER JOIN $students_table AS s 
            ON sg.studentId = s.studentId
        WHERE 
            sg.groupId = %d
        ORDER BY 
            s.lastName, s.firstName ASC
    ", $group_id);

    $students = $wpdb->get_results($sql);

    return $students;
}