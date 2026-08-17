<?php
defined('ABSPATH') || exit;

/**
 * [eh_student_dashboard] - students: one page, three tabs (My Group &
 * Attendance / Practice / My Recordings). Started as a deliberately
 * minimal read-only view (group + attendance only); v1.3 adds the
 * practice/recording feature here too, as tabs, rather than as separate
 * pages - same "one front door" pattern already used for
 * [eh_teacher_portal]. The Practice and My Recordings tabs' own markup and
 * AJAX handlers live in class-eh-cm-practice.php; this file just embeds
 * them, the same way the teacher portal embeds EH_CM_Attendance's widget.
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
 * seeing anything, and it's why nothing here (or in EH_CM_Practice) has a
 * wp_ajax_nopriv_ hook.
 *
 * A student can only ever see or affect their OWN data because every
 * lookup - here and in every Practice/My Recordings AJAX call - is keyed
 * off get_current_user_id(). There is no student_id parameter anywhere in
 * this file or in class-eh-cm-practice.php, and nothing on this page ever
 * displays the student's own ID to them - it's an internal implementation
 * detail (their WordPress account id), not something they need to know.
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
        // The tab-switcher in eh-cm-groups.js is generic (just toggles
        // .eh-tab/.eh-tab-pane by data-tab) - reused here rather than
        // duplicating it for a second shortcode.
        wp_enqueue_script('eh-cm-groups', EH_CM_URL . 'js/eh-cm-groups.js', [], EH_CM_VERSION, true);
        EH_CM_Practice::enqueue_assets();
    }

    public function render($atts = []) {
        if (!is_user_logged_in()) {
            return '<p>Please log in to view your dashboard.</p>';
        }

        $this->enqueue_assets();

        $user_id = get_current_user_id();
        $student = EH_CM_Data::get_student_by_user_id($user_id);

        if (empty($student)) {
            // Logged in, but this WP account isn't a student record (e.g. a
            // teacher or admin viewing this page). Fail closed with a
            // generic message rather than showing an empty dashboard.
            return '<p class="eh-student-dash-empty">No student record was found for this account.</p>';
        }

        $current_tab = isset($_GET['tab']) ? sanitize_text_field($_GET['tab']) : 'overview';
        $valid_tabs = ['overview', 'practice', 'recordings'];
        if (!in_array($current_tab, $valid_tabs, true)) {
            $current_tab = 'overview';
        }

        ob_start();
        ?>
        <div class="eh-student-dash eh-cm-brand">
            <div class="eh-student-dash-header">
                <p class="eh-student-dash-greeting">
                    Hi <?php echo esc_html($student['firstName']); ?>!
                </p>
            </div>

            <div class="eh-tabs">
                <button class="eh-tab <?php echo $current_tab === 'overview' ? 'active' : ''; ?>" data-tab="overview">My Group &amp; Attendance</button>
                <button class="eh-tab <?php echo $current_tab === 'practice' ? 'active' : ''; ?>" data-tab="practice">Practice</button>
                <button class="eh-tab <?php echo $current_tab === 'recordings' ? 'active' : ''; ?>" data-tab="recordings">My Recordings</button>
            </div>

            <div class="eh-tab-content">
                <div id="overview-tab" class="eh-tab-pane <?php echo $current_tab === 'overview' ? 'active' : ''; ?>">
                    <?php echo $this->render_overview_tab($student); ?>
                </div>
                <div id="practice-tab" class="eh-tab-pane <?php echo $current_tab === 'practice' ? 'active' : ''; ?>">
                    <?php echo EH_CM_Practice::render_practice_tab($student); ?>
                </div>
                <div id="recordings-tab" class="eh-tab-pane <?php echo $current_tab === 'recordings' ? 'active' : ''; ?>">
                    <?php echo EH_CM_Practice::render_my_recordings_tab($student); ?>
                </div>
            </div>
        </div>
        <?php
        return ob_get_clean();
    }

    /** The original minimal group + attendance view, now the first tab instead of the whole page. */
    private function render_overview_tab($student) {
        $group = EH_CM_Data::get_group_for_student($student['studentId']);

        ob_start();
        ?>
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
        <?php
        return ob_get_clean();
    }
}
