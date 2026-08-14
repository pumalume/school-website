<?php
defined('ABSPATH') || exit;

/**
 * [gar_attendance-report-report] - staff: view a group's attendance grid.
 *
 * Ported from eh-group-attendance-report-plugin. The original version of
 * this file had no permission check at all and was registered with
 * wp_ajax_nopriv_, so any logged-out visitor could pull real student names
 * and attendance history for any group by guessing a group_id. This
 * version requires login + edit_posts, has no nopriv hook, and (like the
 * attendance-taking module) restricts non-admins to their own assigned
 * groups.
 */
class EH_CM_Attendance_Report {

    public function __construct() {
        add_shortcode('gar_attendance-report-report', [$this, 'render']);
        add_action('wp_enqueue_scripts', [$this, 'enqueue_assets']);
        add_action('wp_ajax_gar_get_group_attendance', [$this, 'ajax_get_group_attendance']);
        // Intentionally no wp_ajax_nopriv_ hook.
    }

    public function enqueue_assets() {
        if (is_admin() || !current_user_can('edit_posts')) {
            return;
        }
        wp_enqueue_style('eh-cm-shared');
        wp_enqueue_script('eh-cm-attendance-report', EH_CM_URL . 'js/eh-cm-attendance-report.js', ['jquery'], EH_CM_VERSION, true);
        wp_localize_script('eh-cm-attendance-report', 'garAttendance', [
            'ajaxurl' => admin_url('admin-ajax.php'),
            'nonce'   => wp_create_nonce('gar_attendance_nonce'),
        ]);
    }

    public function render($atts = []) {
        if (!is_user_logged_in() || !current_user_can('edit_posts')) {
            return '<p>You do not have permission to view attendance reports.</p>';
        }

        $groups = EH_CM_Data::get_groups_for_user(get_current_user_id());

        ob_start();
        ?>
        <div class="eh-container">
            <?php if (empty($groups)): ?>
                <p class="eh-no-students">No groups have been assigned to you yet. Contact your administrator.</p>
            <?php else: ?>
                <label for="gar-group-select">Select Group:</label>
                <select id="gar-group-select" class="eh-dropdown">
                    <option value="">-Choose a group-</option>
                    <?php foreach ($groups as $group): ?>
                        <option value="<?php echo esc_attr($group['groupId']); ?>">
                            <?php echo esc_html($group['groupName']); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <div id="gar-attendance-results"></div>
            <?php endif; ?>
        </div>
        <?php
        return ob_get_clean();
    }

    public function ajax_get_group_attendance() {
        check_ajax_referer('gar_attendance_nonce', 'nonce');

        if (!is_user_logged_in() || !current_user_can('edit_posts')) {
            wp_send_json_error('You do not have permission to view attendance reports.', 403);
        }

        $group_id = intval($_POST['group_id'] ?? 0);
        if (!$group_id) {
            wp_send_json_error('Invalid group');
        }

        if (!EH_CM_Data::user_can_access_group(get_current_user_id(), $group_id)) {
            wp_send_json_error('You are not assigned to this group.', 403);
        }

        $grid = EH_CM_Data::get_attendance_grid_for_group($group_id);

        if (empty($grid['students'])) {
            wp_send_json_success(['html' => '<p>No students found.</p>']);
            return;
        }

        ob_start();
        ?>
        <div class="eh-table-wrapper">
            <table class="eh-table">
                <thead>
                    <tr>
                        <th class="sticky-col">Name</th>
                        <?php foreach ($grid['dates'] as $date): ?>
                            <th><?php echo esc_html(date('m/d', strtotime($date))); ?></th>
                        <?php endforeach; ?>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($grid['students'] as $student): ?>
                        <tr>
                            <td class="sticky-col"><?php echo esc_html($student->name); ?></td>
                            <?php foreach ($grid['dates'] as $date): ?>
                                <td>
                                    <?php echo isset($grid['attendance'][$student->studentId][$date])
                                        ? '<span class="present">&#10003;</span>'
                                        : '<span class="absent">&#10007;</span>'; ?>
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
}
