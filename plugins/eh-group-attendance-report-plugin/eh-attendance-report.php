<?php
/**
 * Plugin Name: GAR Attendance Plugin
 * Description: Displays attendance by group with sticky header/column.
 * Version: 1.0
 * Author: You
 */

if (!defined('ABSPATH')) exit;

// Enqueue scripts and styles
function gar_enqueue_assets() {
    wp_enqueue_style('gar-attendance-style', plugin_dir_url(__FILE__) . 'gar-styles.css');
    wp_enqueue_script('gar-attendance-report-js', plugin_dir_url(__FILE__) . 'gar-attendance-report.js', ['jquery'], null, true);

    wp_localize_script('gar-attendance-report-js', 'garAttendance', [
        'ajaxurl' => admin_url('admin-ajax.php')
    ]);
}
add_action('wp_enqueue_scripts', 'gar_enqueue_assets');

// 🔹 Shared function for dropdown list
function gar_get_all_groups() {
    global $wpdb;
    $groups_table = 'ehGroups';
    return $wpdb->get_results("SELECT groupId, groupName FROM $groups_table ORDER BY groupName ASC");
}

// 🔹 Shortcode handler
function gar_attendance_report_shortcode() {
    ob_start();
    ?>
    <div class="eh-container">
        <label for="gar-group-select">Select Group:</label>
        <select id="gar-group-select" class="eh-dropdown">
            <option value="">-Choose a group-</option>
            <?php foreach (gar_get_all_groups() as $group): ?>
                <option value="<?php echo esc_attr($group->groupId); ?>">
                    <?php echo esc_html($group->groupName); ?>
                </option>
            <?php endforeach; ?>
        </select>

        <div id="gar-attendance-results"></div>
    </div>
    <?php
    return ob_get_clean();
}
add_shortcode('gar_attendance-report-report', 'gar_attendance_report_shortcode');

// 🔹 AJAX handler
function gar_get_group_attendance() {
    global $wpdb;

    $group_id = intval($_POST['group_id']);
    if (!$group_id) wp_send_json_error("Invalid group");

    $students_table = 'ehStudents';
    $student_groups_table = 'ehStudentsGroup';
    $attendance_table = 'ehAttendance';

    // Get students
        $students = $wpdb->get_results($wpdb->prepare("
            SELECT s.studentId, CONCAT(s.firstName, ' ', s.lastName) AS name
            FROM $students_table s
            INNER JOIN $student_groups_table sg ON s.studentId = sg.studentId
            WHERE sg.groupId = %d
            ORDER BY name ASC
        ", $group_id));

    if (empty($students)) wp_send_json_success(['html' => '<p>No students found.</p>']);

    // Get attendance
    $student_ids = wp_list_pluck($students, 'studentId');
    $ids_placeholder = implode(',', array_map('intval', $student_ids));

    $attendance_data = $wpdb->get_results("
        SELECT studentId, attendanceDate
        FROM $attendance_table
        WHERE studentId IN ($ids_placeholder)
        ORDER BY attendanceDate DESC
    ");

    $attendance = [];
    $dates = [];

    foreach ($attendance_data as $row) {
        $attendance[$row->studentId][$row->attendanceDate] = true;
        if (!in_array($row->attendanceDate, $dates)) {
            $dates[] = $row->attendanceDate;
        }
    }

    rsort($dates);

    // Build table
    ob_start();
    ?>
    <div class="eh-table-wrapper">
        <table class="eh-table">
            <thead>
                <tr>
                    <th class="sticky-col">Name</th>
                    <?php foreach ($dates as $date): 
                        $formatted_date = date('m/d', strtotime($date));
                    ?>
                        <th><?php echo esc_html($formatted_date); ?></th>
                    <?php endforeach; ?>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($students as $student): ?>
                    <tr>
                        <td class="sticky-col"><?php echo esc_html($student->name); ?></td>
                        <?php foreach ($dates as $date): ?>
                            <td>
                                <?php echo isset($attendance[$student->studentId][$date]) 
                                    ? '<span class="present">✓</span>' 
                                    : '<span class="absent">✗</span>'; ?>
                            </td>
                        <?php endforeach; ?>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php

    wp_send_json_success(['html' => ob_get_clean()]);
}
add_action('wp_ajax_gar_get_group_attendance', 'gar_get_group_attendance');
add_action('wp_ajax_nopriv_gar_get_group_attendance', 'gar_get_group_attendance');
