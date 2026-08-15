<?php
defined('ABSPATH') || exit;

/**
 * [take_attendance_plugin] - staff: take attendance for a group.
 *
 * The key change from the old eh-student-attendance-plugin: the group
 * dropdown is now scoped to EH_CM_Data::get_groups_for_user(), so a
 * teacher only sees groups they've been assigned to (an admin still sees
 * everything). Every AJAX call also re-checks ownership server-side -
 * hiding options in a <select> is not access control, since a group_id
 * could otherwise be posted directly.
 */
class EH_CM_Attendance {

    public function __construct() {
        add_shortcode('take_attendance_plugin', [$this, 'render_form']);
        add_action('wp_enqueue_scripts', [$this, 'enqueue_assets']);
        add_action('wp_ajax_eh_get_students', [$this, 'ajax_get_students']);
        add_action('wp_ajax_eh_save_attendance', [$this, 'ajax_save_attendance']);
        // No wp_ajax_nopriv_ hooks - attendance data is staff-only.
    }

    public function enqueue_assets() {
        if (is_admin() || !current_user_can('edit_posts')) {
            return;
        }
        self::enqueue_widget_assets();
    }

    public function render_form($atts = []) {
        if (!current_user_can('edit_posts')) {
            return '<p>You do not have permission to take attendance.</p>';
        }
        return self::render_widget(true);
    }

    /**
     * The actual attendance-taking widget (group dropdown + AJAX target
     * div). Stateless and reusable - both the standalone [take_attendance_plugin]
     * shortcode and [eh_teacher_portal]'s Attendance tab call this, so
     * there's exactly one copy of the markup and both point at the same
     * wp_ajax_eh_get_students / wp_ajax_eh_save_attendance handlers
     * registered once in the constructor. Caller must already have checked
     * current_user_can('edit_posts').
     *
     * @param bool $with_heading Whether to include the "Take Attendance" <h2>.
     */
    public static function render_widget($with_heading = false) {
        $groups = EH_CM_Data::get_groups_for_user(get_current_user_id());

        ob_start();
        ?>
        <div class="eh-attendance-container">
            <?php if ($with_heading): ?><h2>Take Attendance</h2><?php endif; ?>

            <?php if (empty($groups)): ?>
                <p class="eh-no-students">No groups have been assigned to you yet. Contact your administrator.</p>
            <?php else: ?>
                <div class="eh-attendance-group-selector">
                    <label for="eh-group-select">Select Group:</label>
                    <select id="eh-group-select" class="eh-attendance-dropdown">
                        <option value="">-- Select a Group --</option>
                        <?php foreach ($groups as $group): ?>
                            <option value="<?php echo esc_attr($group['groupId']); ?>">
                                <?php echo esc_html($group['groupName']); ?>
                                <?php if (!empty($group['day_name'])): ?>
                                    (<?php echo esc_html($group['day_name'] . ' ' . $group['start_time']); ?>)
                                <?php endif; ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div id="eh-attendance-content"></div>
            <?php endif; ?>
        </div>
        <?php
        return ob_get_clean();
    }

    /** Enqueues the assets render_widget()'s markup depends on. Safe to call more than once per request. */
    public static function enqueue_widget_assets() {
        wp_enqueue_style('eh-cm-shared');
        wp_enqueue_script('eh-cm-attendance', EH_CM_URL . 'js/eh-cm-attendance.js', ['jquery'], EH_CM_VERSION, true);
        wp_localize_script('eh-cm-attendance', 'ehAttendanceAjax', [
            'ajax_url' => admin_url('admin-ajax.php'),
            'nonce'    => wp_create_nonce('eh_attendance_nonce'),
        ]);
    }

    public function ajax_get_students() {
        check_ajax_referer('eh_attendance_nonce', 'nonce');

        if (!current_user_can('edit_posts')) {
            wp_send_json_error('You do not have permission to view students.', 403);
        }
        if (!isset($_POST['group_id'])) {
            wp_send_json_error('Missing group ID');
        }

        $group_id = intval($_POST['group_id']);
        $user_id  = get_current_user_id();

        if (!EH_CM_Data::user_can_access_group($user_id, $group_id)) {
            wp_send_json_error('You are not assigned to this group.', 403);
        }

        $students = EH_CM_Data::get_students_in_group($group_id);

        if (empty($students)) {
            wp_send_json_success(['students' => [], 'html' => '<p class="eh-no-students">No students found in this group.</p>']);
            return;
        }

        ob_start();
        ?>
        <div class="eh-attendance-controls">
            <button type="button" id="eh-select-all-btn" class="eh-select-all-btn">Mark All Present</button>
        </div>
        <div class="eh-students-list">
            <?php foreach ($students as $student): ?>
                <?php
                $student_id = intval($student['studentId']);
                $full_name = esc_html($student['firstName'] . ' ' . $student['lastName']);
                ?>
                <label class="eh-student-row" data-student-id="<?php echo esc_attr($student_id); ?>">
                    <input type="checkbox" name="attendance[]" value="<?php echo esc_attr($student_id); ?>" class="eh-attendance-checkbox">
                    <span class="eh-student-name"><?php echo $full_name; ?></span>
                    <span class="eh-checkmark">&#10003;</span>
                </label>
            <?php endforeach; ?>
        </div>
        <div class="eh-attendance-submit">
            <button type="button" id="eh-submit-attendance" class="eh-submit-btn" data-group-id="<?php echo esc_attr($group_id); ?>">Submit Attendance</button>
        </div>
        <?php
        $html = ob_get_clean();

        wp_send_json_success(['students' => $students, 'html' => $html]);
    }

    public function ajax_save_attendance() {
        check_ajax_referer('eh_attendance_nonce', 'nonce');

        if (!current_user_can('edit_posts')) {
            wp_send_json_error('You do not have permission to take attendance.', 403);
        }
        if (!isset($_POST['attendance']) || !is_array($_POST['attendance'])) {
            wp_send_json_error('Invalid attendance data');
        }
        if (!isset($_POST['group_id'])) {
            wp_send_json_error('Missing group ID');
        }

        $group_id = intval($_POST['group_id']);
        $user_id  = get_current_user_id();

        if (!EH_CM_Data::user_can_access_group($user_id, $group_id)) {
            wp_send_json_error('You are not assigned to this group.', 403);
        }

        // Authorizing the group_id isn't enough on its own - without this,
        // a teacher authorized for their own group could still submit
        // student IDs belonging to a different group (e.g. via the browser
        // network tab) and have them recorded as present. Only student IDs
        // that are actually on this group's roster are accepted.
        $roster_ids = wp_list_pluck(EH_CM_Data::get_students_in_group($group_id), 'studentId');
        $roster_ids = array_map('intval', $roster_ids);
        $submitted_ids = array_map('intval', $_POST['attendance']);
        $valid_ids = array_values(array_intersect($submitted_ids, $roster_ids));

        if (empty($valid_ids)) {
            wp_send_json_error('None of the submitted students belong to this group.');
        }

        $result = EH_CM_Data::record_attendance($group_id, $valid_ids, $user_id);

        $message = "Attendance saved for {$result['saved']} student(s)";
        if ($result['already_exists'] > 0) {
            $message .= " ({$result['already_exists']} already recorded today)";
        }

        wp_send_json_success([
            'saved'          => $result['saved'],
            'already_exists' => $result['already_exists'],
            'message'        => $message,
        ]);
    }
}
