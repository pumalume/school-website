<?php
/*
Plugin Name: EH Take Attendance
Description: Simple mobile-optimized attendance taking for classroom use
Version: 5.1
Author: Spencer Rhein
*/

if (!defined('ABSPATH')) exit;

// Enqueue styles and scripts
add_action('wp_enqueue_scripts', 'eh_attendance_enqueue_assets');
function eh_attendance_enqueue_assets() {
    if (is_admin()) {
        return;
    }

    // Only staff who can actually take attendance need the script - and, more
    // importantly, the nonce. Previously this printed a valid nonce on every
    // front-end page for every visitor, logged in or not.
    if (!current_user_can('edit_posts')) {
        return;
    }

    wp_enqueue_style(
        'eh-attendance-styles',
        plugin_dir_url(__FILE__) . 'css/eh-attendance.css',
        array(),
        '5.1'
    );

    wp_enqueue_script(
        'eh-attendance-js',
        plugin_dir_url(__FILE__) . 'js/eh-attendance.js',
        array('jquery'),
        '5.1',
        true
    );

    wp_localize_script('eh-attendance-js', 'ehAttendanceAjax', array(
        'ajax_url' => admin_url('admin-ajax.php'),
        'nonce'    => wp_create_nonce('eh_attendance_nonce')
    ));
}

// Shortcode to render the attendance form
add_shortcode('take_attendance_plugin', 'eh_render_attendance_form');
function eh_render_attendance_form() {
    if (!current_user_can('edit_posts')) {
        return '<p>You do not have permission to take attendance.</p>';
    }

    global $wpdb;
    
    // Get all groups
    $groups = $wpdb->get_results(
        "SELECT groupId, groupName FROM ehGroups ORDER BY groupName ASC",
        ARRAY_A
    );

    ob_start();
    ?>
    <div class="eh-attendance-container">
        <h2>Take Attendance</h2>
        
        <div class="eh-attendance-group-selector">
            <label for="eh-group-select">Select Group:</label>
            <select id="eh-group-select" class="eh-attendance-dropdown">
                <option value="">-- Select a Group --</option>
                <?php foreach ($groups as $group): ?>
                    <option value="<?php echo esc_attr($group['groupId']); ?>">
                        <?php echo esc_html($group['groupName']); ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>

        <div id="eh-attendance-content">
            <!-- Students will load here via AJAX -->
        </div>
    </div>
    <?php
    return ob_get_clean();
}

// AJAX: Get students for selected group
// Staff only: this returns student names, so it must never be exposed to
// logged-out visitors via wp_ajax_nopriv_.
add_action('wp_ajax_eh_get_students', 'eh_get_students_callback');
function eh_get_students_callback() {
    check_ajax_referer('eh_attendance_nonce', 'nonce');

    if (!current_user_can('edit_posts')) {
        wp_send_json_error('You do not have permission to view students.', 403);
    }

    if (!isset($_POST['group_id'])) {
        wp_send_json_error('Missing group ID');
    }

    global $wpdb;
    $group_id = intval($_POST['group_id']);

    $students = $wpdb->get_results($wpdb->prepare("
        SELECT s.studentId, s.firstName, s.lastName
        FROM ehStudentsGroup sg
        JOIN ehStudents s ON s.studentId = sg.studentId
        WHERE sg.groupId = %d
        ORDER BY s.firstName ASC, s.lastName ASC
    ", $group_id), ARRAY_A);

    if (empty($students)) {
        wp_send_json_success(array('students' => array(), 'html' => '<p class="eh-no-students">No students found in this group.</p>'));
        return;
    }

    // Build HTML
    ob_start();
    ?>
    <div class="eh-attendance-controls">
        <button type="button" id="eh-select-all-btn" class="eh-select-all-btn">
            Mark All Present
        </button>
    </div>

    <div class="eh-students-list">
        <?php foreach ($students as $student): ?>
            <?php 
            $student_id = intval($student['studentId']);
            $full_name = esc_html($student['firstName'] . ' ' . $student['lastName']);
            ?>
            <label class="eh-student-row" data-student-id="<?php echo esc_attr($student_id); ?>">
                <input type="checkbox" 
                       name="attendance[]" 
                       value="<?php echo esc_attr($student_id); ?>"
                       class="eh-attendance-checkbox">
                <span class="eh-student-name"><?php echo $full_name; ?></span>
                <span class="eh-checkmark">✓</span>
            </label>
        <?php endforeach; ?>
    </div>

    <div class="eh-attendance-submit">
        <button type="button" id="eh-submit-attendance" class="eh-submit-btn">
            Submit Attendance
        </button>
    </div>
    <?php
    $html = ob_get_clean();

    wp_send_json_success(array(
        'students' => $students,
        'html' => $html
    ));
}

// AJAX: Save attendance
// Staff only: this writes attendance records, so no wp_ajax_nopriv_ handler.
add_action('wp_ajax_eh_save_attendance', 'eh_save_attendance_callback');
function eh_save_attendance_callback() {
    check_ajax_referer('eh_attendance_nonce', 'nonce');

    if (!current_user_can('edit_posts')) {
        wp_send_json_error('You do not have permission to take attendance.', 403);
    }

    if (!isset($_POST['attendance']) || !is_array($_POST['attendance'])) {
        wp_send_json_error('Invalid attendance data');
    }

    global $wpdb;
    $attendance_data = $_POST['attendance'];
    $date = current_time('Y-m-d');
    $timestamp = current_time('mysql');
    
    $success_count = 0;
    $already_exists = 0;

    foreach ($attendance_data as $student_id) {
        $student_id = intval($student_id);
        
        // Check if attendance already exists for today
        $exists = $wpdb->get_var($wpdb->prepare("
            SELECT COUNT(*) FROM ehAttendance 
            WHERE studentId = %d AND attendanceDate = %s
        ", $student_id, $date));

        if ($exists) {
            $already_exists++;
            continue;
        }

        // Insert attendance record
        $inserted = $wpdb->insert(
            'ehAttendance',
            array(
                'studentId'      => $student_id,
                'attendanceDate' => $date,
                'timeStamp'      => $timestamp
            ),
            array('%d', '%s', '%s')
        );

        if ($inserted) {
            $success_count++;
        }
    }

    $message = "Attendance saved for {$success_count} student(s)";
    if ($already_exists > 0) {
        $message .= " ({$already_exists} already recorded today)";
    }

    wp_send_json_success(array(
        'saved' => $success_count,
        'already_exists' => $already_exists,
        'message' => $message
    ));
}