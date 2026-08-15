<?php
defined('ABSPATH') || exit;

/**
 * [eh_student_dashboard] - students: a very small, read-only view of the
 * logged-in student's own group name and attendance. Deliberately minimal
 * by design (per the "remove the noise and clutter" request) - no homework,
 * no recordings, no other students' data, nothing editable.
 *
 * ACCESS MODEL
 * ------------
 * This is intentionally different from every other shortcode in this
 * plugin: those check current_user_can('edit_posts') or manage_options
 * (staff capabilities). A student is just a regular logged-in WP user with
 * no special capability, so the check here is narrower and different in
 * kind: is this WP user ID a real row in ehStudents at all? That's the
 * actual authorization boundary for this page - it's what stops a logged-
 * out visitor (no user ID) or a WP user with no matching student row from
 * seeing anything, and it's why nothing here has a wp_ajax_nopriv_ hook.
 *
 * A student can only ever see their OWN data because every lookup is
 * keyed off get_current_user_id() - there is no student_id parameter
 * anywhere in this file, so there is nothing for a student to tamper with
 * to view someone else's group or attendance.
 */
class EH_CM_Student_Dashboard {

    public function __construct() {
        add_shortcode('eh_student_dashboard', [$this, 'render']);
        add_action('wp_enqueue_scripts', [$this, 'enqueue_assets']);
    }

    public function enqueue_assets() {
        global $post;
        if (!is_a($post, 'WP_Post') || !has_shortcode($post->post_content, 'eh_student_dashboard')) {
            return;
        }
        if (!is_user_logged_in()) {
            return;
        }
        wp_enqueue_style('eh-cm-shared');
        wp_enqueue_style('eh-cm-brand');
    }

    public function render($atts = []) {
        if (!is_user_logged_in()) {
            return '<p>Please log in to view your dashboard.</p>';
        }

        wp_enqueue_style('eh-cm-shared');
        wp_enqueue_style('eh-cm-brand');

        $user_id = get_current_user_id();
        $student = EH_CM_Data::get_student_by_user_id($user_id);

        if (empty($student)) {
            // Logged in, but this WP account isn't a student record (e.g. a
            // teacher or admin viewing this page). Fail closed with a
            // generic message rather than showing an empty dashboard.
            return '<p class="eh-student-dash-empty">No student record was found for this account.</p>';
        }

        $group = EH_CM_Data::get_group_for_student($student['studentId']);

        ob_start();
        ?>
        <div class="eh-student-dash">
            <div class="eh-student-dash-header">
                <p class="eh-student-dash-greeting">
                    Hi <?php echo esc_html($student['firstName']); ?>!
                </p>
            </div>

            <?php if (empty($group)): ?>
                <div class="eh-student-dash-card">
                    <p class="eh-student-dash-empty">You haven't been placed in a group yet. Check back soon, or ask your teacher.</p>
                </div>
            <?php else: ?>
                <div class="eh-student-dash-card eh-student-dash-group">
                    <span class="eh-student-dash-label">My Group</span>
                    <h2 class="eh-student-dash-group-name"><?php echo esc_html($group['groupName']); ?></h2>
                    <?php if (!empty($group['day_name'])): ?>
                        <p class="eh-student-dash-schedule">
                            <?php echo esc_html($group['day_name']); ?><?php echo !empty($group['start_time']) ? ' &middot; ' . esc_html($group['start_time']) : ''; ?>
                        </p>
                    <?php endif; ?>
                </div>

                <?php
                $summary = EH_CM_Data::get_attendance_summary_for_student($student['studentId'], $group['groupId']);
                ?>
                <div class="eh-student-dash-card eh-student-dash-attendance">
                    <span class="eh-student-dash-label">My Attendance</span>

                    <?php if ($summary['total'] === 0): ?>
                        <p class="eh-student-dash-empty">No attendance has been recorded for your group yet.</p>
                    <?php else: ?>
                        <div class="eh-student-dash-percentage">
                            <?php echo esc_html($summary['percentage']); ?>%
                            <span class="eh-student-dash-percentage-sub">
                                <?php echo esc_html($summary['attended']); ?> of <?php echo esc_html($summary['total']); ?> classes
                            </span>
                        </div>

                        <div class="eh-student-dash-grid">
                            <?php foreach ($summary['records'] as $record): ?>
                                <span
                                    class="eh-student-dash-dot <?php echo $record['present'] ? 'is-present' : 'is-absent'; ?>"
                                    title="<?php echo esc_attr($record['attendanceDate'] . ($record['present'] ? ': present' : ': absent')); ?>"
                                ></span>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </div>
        <?php
        return ob_get_clean();
    }
}
