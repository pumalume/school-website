<?php
/**
 * Plugin Name: EH Classroom Manager
 * Description: Branches, groups, teacher-to-group assignment, attendance, a unified teacher portal, and a minimal student dashboard, all in one plugin. Replaces: EH Group Manager, Assign Students to Groups, EH Take Attendance, GAR Attendance Plugin.
 * Version: 1.2.0
 * Author: Spencer Rhein
 *
 * WHY THIS PLUGIN EXISTS
 * -----------------------
 * The school site previously had four separate plugins for groups and
 * attendance, each re-implementing its own copy of "get groups," "get
 * students in a group," and "compute attendance." This plugin consolidates
 * all of that into one shared data layer.
 *
 * v1.0 added teacher-to-group assignment, so "Take Attendance" only shows a
 * teacher their own groups. v1.1 adds branches (multiple physical school
 * locations), lets teachers create their own groups (not just admins), and
 * adds a unified teacher portal and a minimal student dashboard, both styled
 * to match the public site. v1.2 adds an externalId column on ehStudents -
 * a place to keep the id from an outside source sheet, now that a student's
 * studentId is assigned by WordPress (their WP user ID) rather than taken
 * from an import file - see EH Student List Importer for where that's used.
 *
 * SHORTCODES:
 *   [eh_group_manager]              - admin: rename/delete groups
 *   [eh_branch_manager]             - admin: add/rename/delete branches (NEW)
 *   [eh_teacher_group_assignment]   - admin: assign teachers to groups
 *   [assign_students_to_groups]     - staff: assign students to a group
 *   [take_attendance_plugin]        - staff: take attendance for a group
 *   [gar_attendance-report-report]  - staff: view a group's attendance history
 *   [eh_teacher_portal]             - staff: NEW unified dashboard (my groups incl. create, assign students, attendance)
 *   [eh_student_dashboard]          - students: NEW minimal dashboard (their group + attendance only)
 *
 * The four original shortcodes above are kept working as-is for anyone still
 * using those individual pages; [eh_teacher_portal] is the new all-in-one
 * replacement for the teacher-facing three of them.
 *
 * DATABASE
 * --------
 * Reuses the existing tables (ehGroups, ehStudents, ehStudentsGroup,
 * ehAttendance, ie_program_day) so no data migration is needed for existing
 * data. Schema changes are applied by run_migrations(), which is idempotent
 * and version-gated (see maybe_upgrade()) so it runs correctly whether the
 * plugin is freshly activated OR its files are simply overwritten in place
 * (e.g. via FTP) without a deactivate/reactivate cycle - the latter is how
 * this plugin actually gets deployed here, so activation hooks alone are not
 * reliable.
 *
 * v1.0 added: ehGroupTeachers (many-to-many teacher<->group), and groupId/
 * takenBy columns on ehAttendance.
 * v1.1 adds: ehBranches (one row per physical location), and a branchId
 * column on both ehGroups and ehStudents.
 * v1.2 adds: an externalId column on ehStudents (nullable, reference-only -
 * not used for lookups anywhere in this plugin).
 */

defined('ABSPATH') || exit;

define('EH_CM_VERSION', '1.2.0');
define('EH_CM_DIR', plugin_dir_path(__FILE__));
define('EH_CM_URL', plugin_dir_url(__FILE__));

require_once EH_CM_DIR . 'includes/class-eh-cm-data.php';
require_once EH_CM_DIR . 'includes/class-eh-cm-groups.php';
require_once EH_CM_DIR . 'includes/class-eh-cm-teachers.php';
require_once EH_CM_DIR . 'includes/class-eh-cm-branches.php';
require_once EH_CM_DIR . 'includes/class-eh-cm-student-assignment.php';
require_once EH_CM_DIR . 'includes/class-eh-cm-attendance.php';
require_once EH_CM_DIR . 'includes/class-eh-cm-attendance-report.php';
require_once EH_CM_DIR . 'includes/class-eh-cm-teacher-portal.php';
require_once EH_CM_DIR . 'includes/class-eh-cm-student-dashboard.php';

final class EH_Classroom_Manager {

    public static function init() {
        add_action('wp_enqueue_scripts', [__CLASS__, 'enqueue_shared_assets']);
        add_action('admin_notices', [__CLASS__, 'maybe_show_conflict_notice']);

        // Called directly, NOT via add_action('plugins_loaded', ...) - init()
        // itself only ever runs as a plugins_loaded callback (see the bottom
        // of this file), so registering another plugins_loaded callback from
        // inside it adds to a hook that's already mid-execution. WordPress
        // snapshots each hook's callback list at the start of that firing;
        // anything added during the same firing is silently skipped for that
        // pass, and plugins_loaded only fires once per request - so the
        // added callback would never run at all. This was a real bug: it's
        // why ehBranches never got created after deploying v1.1 by
        // overwriting files (no fresh activation to trigger activate()
        // instead). Calling it directly guarantees it runs every request.
        self::maybe_upgrade();

        new EH_CM_Groups();
        new EH_CM_Teachers();
        new EH_CM_Branches();
        new EH_CM_Student_Assignment();
        new EH_CM_Attendance();
        new EH_CM_Attendance_Report();
        new EH_CM_Teacher_Portal();
        new EH_CM_Student_Dashboard();
    }

    public static function enqueue_shared_assets() {
        wp_register_style('eh-cm-shared', EH_CM_URL . 'css/eh-classroom.css', [], EH_CM_VERSION);
        wp_register_style('eh-cm-brand', EH_CM_URL . 'css/eh-brand-dashboard.css', ['eh-cm-shared'], EH_CM_VERSION);
    }

    /** Runs on fresh activation. */
    public static function activate() {
        self::run_migrations();
    }

    /**
     * Runs on every load, but only actually does anything when the stored
     * version doesn't match this file's version. This is the path that
     * matters in practice: this plugin is deployed by overwriting files in
     * place, which does NOT fire register_activation_hook.
     */
    public static function maybe_upgrade() {
        if (get_option('eh_cm_version') === EH_CM_VERSION) {
            return;
        }
        self::run_migrations();
    }

    /**
     * All schema changes, additive and idempotent. Safe to run any number
     * of times against a database at any prior version of this plugin's
     * schema.
     */
    private static function run_migrations() {
        global $wpdb;
        $charset_collate = $wpdb->get_charset_collate();

        // --- v1.0: teacher <-> group assignment ---
        $wpdb->query("
            CREATE TABLE IF NOT EXISTS `ehGroupTeachers` (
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

        // --- v1.1: branches ---
        $wpdb->query("
            CREATE TABLE IF NOT EXISTS `ehBranches` (
                branchId BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                branchName VARCHAR(191) NOT NULL,
                dateCreated DATETIME NOT NULL,
                PRIMARY KEY (branchId),
                UNIQUE KEY uniq_branch_name (branchName)
            ) {$charset_collate}
        ");

        self::maybe_add_column('ehGroups', 'branchId', 'BIGINT UNSIGNED NULL');
        self::maybe_add_column('ehStudents', 'branchId', 'BIGINT UNSIGNED NULL');

        // If there's exactly one branch on record (the common case right
        // after upgrading a single-branch site), backfill any groups/
        // students that don't have one yet so nothing silently disappears
        // from existing reports/rosters after this upgrade. If there's more
        // than one branch, we can't guess which one is right, so we leave
        // those rows alone - the admin assigns them via the Branch Manager
        // / student importer instead.
        $branch_count = (int) $wpdb->get_var("SELECT COUNT(*) FROM ehBranches");
        if ($branch_count === 1) {
            $only_branch_id = (int) $wpdb->get_var("SELECT branchId FROM ehBranches LIMIT 1");
            $wpdb->query($wpdb->prepare("UPDATE ehGroups SET branchId = %d WHERE branchId IS NULL", $only_branch_id));
            $wpdb->query($wpdb->prepare("UPDATE ehStudents SET branchId = %d WHERE branchId IS NULL", $only_branch_id));
        }

        // --- v1.2: keep a student's original source-sheet id, purely for
        // reference/reconciliation. Not a lookup key anywhere - a student's
        // real identity in this system is their studentId (= their WP user
        // ID), assigned by WordPress when their account is created.
        self::maybe_add_column('ehStudents', 'externalId', 'VARCHAR(64) NULL');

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
