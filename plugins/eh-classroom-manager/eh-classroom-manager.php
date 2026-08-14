<?php
/**
 * Plugin Name: EH Classroom Manager
 * Description: Groups, teacher-to-group assignment, and attendance in one plugin. Replaces: EH Group Manager, Assign Students to Groups, EH Take Attendance, GAR Attendance Plugin.
 * Version: 1.0.0
 * Author: Spencer Rhein
 *
 * WHY THIS PLUGIN EXISTS
 * -----------------------
 * The school site previously had four separate plugins for groups and
 * attendance (group-manager-plugin, ie-StudentToGroupAssignment,
 * eh-student-attendance-plugin, eh-group-attendance-report-plugin), each
 * re-implementing its own copy of "get groups," "get students in a group,"
 * and "compute attendance." This plugin consolidates all of that into one
 * shared data layer, and adds the piece that was missing entirely: teachers
 * are now assigned to specific groups, and "Take Attendance" only shows a
 * teacher their own groups (an administrator still sees everything).
 *
 * SHORTCODES (same names as the old plugins, so existing pages don't need
 * to be edited - just deactivate the four old plugins and activate this one):
 *   [eh_group_manager]              - admin: create/rename/delete groups
 *   [eh_teacher_group_assignment]   - admin: assign teachers to groups (NEW)
 *   [assign_students_to_groups]     - staff: assign students to a group
 *   [take_attendance_plugin]        - staff: take attendance for a group
 *   [gar_attendance-report-report]  - staff: view a group's attendance history
 *
 * DATABASE
 * --------
 * Reuses the existing tables (ehGroups, ehStudents, ehStudentsGroup,
 * ehAttendance, ie_program_day) so no data migration is needed. On
 * activation it adds one new table (ehGroupTeachers, a many-to-many link
 * between WordPress users and groups) and two new nullable columns on
 * ehAttendance (groupId, takenBy) so every attendance record now knows
 * which group and which teacher it was taken by. Existing attendance rows
 * are backfilled with the student's current group. Nothing is removed or
 * renamed, so any other plugin reading these tables (e.g. student-profile-plugin)
 * keeps working unmodified.
 */

defined('ABSPATH') || exit;

define('EH_CM_VERSION', '1.0.0');
define('EH_CM_DIR', plugin_dir_path(__FILE__));
define('EH_CM_URL', plugin_dir_url(__FILE__));

require_once EH_CM_DIR . 'includes/class-eh-cm-data.php';
require_once EH_CM_DIR . 'includes/class-eh-cm-groups.php';
require_once EH_CM_DIR . 'includes/class-eh-cm-teachers.php';
require_once EH_CM_DIR . 'includes/class-eh-cm-student-assignment.php';
require_once EH_CM_DIR . 'includes/class-eh-cm-attendance.php';
require_once EH_CM_DIR . 'includes/class-eh-cm-attendance-report.php';

final class EH_Classroom_Manager {

    public static function init() {
        add_action('wp_enqueue_scripts', [__CLASS__, 'enqueue_shared_assets']);
        add_action('admin_notices', [__CLASS__, 'maybe_show_conflict_notice']);

        new EH_CM_Groups();
        new EH_CM_Teachers();
        new EH_CM_Student_Assignment();
        new EH_CM_Attendance();
        new EH_CM_Attendance_Report();
    }

    public static function enqueue_shared_assets() {
        wp_register_style('eh-cm-shared', EH_CM_URL . 'css/eh-classroom.css', [], EH_CM_VERSION);
    }

    /**
     * Activation: create the teacher<->group link table and extend
     * ehAttendance with groupId/takenBy. Safe to run multiple times.
     */
    public static function activate() {
        global $wpdb;
        $charset_collate = $wpdb->get_charset_collate();

        $table = 'ehGroupTeachers';
        // Table/column names here are fixed, trusted strings (not user
        // input), so building this DDL string directly is safe.
        $wpdb->query("
            CREATE TABLE IF NOT EXISTS `{$table}` (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                groupId BIGINT UNSIGNED NOT NULL,
                teacherUserId BIGINT UNSIGNED NOT NULL,
                dateAssigned DATETIME NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY uniq_group_teacher (groupId, teacherUserId),
                KEY idx_group (groupId),
                KEY idx_teacher (teacherUserId)
            ) {$charset_collate}
        ");

        self::maybe_add_column('ehAttendance', 'groupId', 'BIGINT UNSIGNED NULL');
        self::maybe_add_column('ehAttendance', 'takenBy', 'BIGINT UNSIGNED NULL');

        // Best-effort backfill: attribute existing attendance rows to the
        // student's current group, same assumption the old report/profile
        // plugins already made implicitly.
        $wpdb->query("
            UPDATE ehAttendance a
            INNER JOIN ehStudentsGroup sg ON sg.studentId = a.studentId
            SET a.groupId = sg.groupId
            WHERE a.groupId IS NULL
        ");

        update_option('eh_cm_version', EH_CM_VERSION);
    }

    private static function maybe_add_column($table, $column, $definition) {
        global $wpdb;
        $exists = $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s AND COLUMN_NAME = %s",
            DB_NAME, $table, $column
        ));
        if (!$exists) {
            $wpdb->query("ALTER TABLE `{$table}` ADD COLUMN `{$column}` {$definition}");
        }
    }

    /**
     * Friendly reminder in wp-admin if one of the four plugins this
     * replaces is still active, since running both means duplicate
     * shortcode registrations (WordPress just silently uses whichever
     * loaded last, which is confusing to debug).
     */
    public static function maybe_show_conflict_notice() {
        if (!current_user_can('activate_plugins')) {
            return;
        }

        $legacy_plugins = [
            'group-manager-plugin/group-manager-plugin.php'               => 'EH Group Manager',
            'ie-StudentToGroupAssignment/eh-student-group-assignment.php' => 'Assign Students to Groups',
            'eh-student-attendance-plugin/eh-student-attendance.php'       => 'EH Take Attendance',
            'eh-group-attendance-report-plugin/eh-attendance-report.php'   => 'GAR Attendance Plugin',
        ];

        if (!function_exists('is_plugin_active')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }

        $still_active = [];
        foreach ($legacy_plugins as $path => $name) {
            if (is_plugin_active($path)) {
                $still_active[] = $name;
            }
        }

        if (empty($still_active)) {
            return;
        }

        echo '<div class="notice notice-warning"><p><strong>EH Classroom Manager:</strong> this plugin replaces '
            . esc_html(implode(', ', $still_active))
            . '. Please deactivate ' . (count($still_active) > 1 ? 'those plugins' : 'that plugin')
            . ' to avoid duplicate shortcodes.</p></div>';
    }
}

register_activation_hook(__FILE__, ['EH_Classroom_Manager', 'activate']);
add_action('plugins_loaded', ['EH_Classroom_Manager', 'init']);
