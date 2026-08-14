<?php
defined('ABSPATH') || exit;

/**
 * [assign_students_to_groups] - staff: assign each student to a group.
 * Ported from ie-StudentToGroupAssignment, queries routed through EH_CM_Data.
 */
class EH_CM_Student_Assignment {

    public function __construct() {
        add_shortcode('assign_students_to_groups', [$this, 'render']);
    }

    public function render($atts = []) {
        if (!current_user_can('edit_posts')) {
            return '<p>You do not have permission to assign students to groups.</p>';
        }

        wp_enqueue_style('eh-cm-shared');
        wp_enqueue_script('eh-cm-student-assignment', EH_CM_URL . 'js/eh-cm-student-assignment.js', [], EH_CM_VERSION, true);

        global $wpdb;

        if (isset($_POST['assign_groups'])) {
            check_admin_referer('eh_assign_groups');

            $submitted = (isset($_POST['student_group']) && is_array($_POST['student_group']))
                ? $_POST['student_group']
                : [];

            $valid_group_ids = array_map('intval', $wpdb->get_col('SELECT groupId FROM ' . EH_CM_Data::T_GROUPS));

            foreach ($submitted as $student_id => $group_id) {
                $student_id = intval($student_id);
                $group_id   = intval($group_id);
                if ($student_id <= 0 || !in_array($group_id, $valid_group_ids, true)) {
                    continue;
                }
                EH_CM_Data::assign_student_to_group($student_id, $group_id);
            }

            wp_safe_redirect(add_query_arg('updated', '1', esc_url_raw($_SERVER['REQUEST_URI'])));
            exit;
        }

        $groups = EH_CM_Data::get_all_groups();
        $groups_by_id = [];
        foreach ($groups as $group) {
            $groups_by_id[$group['groupId']] = $group['groupName'];
        }

        $students = EH_CM_Data::get_all_students_with_current_group();

        if (isset($_GET['sort']) && $_GET['sort'] === 'alpha') {
            usort($students, function ($a, $b) {
                return strcasecmp($a->firstName, $b->firstName);
            });
        } else {
            usort($students, function ($a, $b) {
                if (empty($a->group_id) && !empty($b->group_id)) return -1;
                if (!empty($a->group_id) && empty($b->group_id)) return 1;
                return strcasecmp($a->firstName, $b->firstName);
            });
        }

        ob_start();
        ?>
        <div class="eh-container">
            <?php if (isset($_GET['updated']) && $_GET['updated'] == 1): ?>
                <div class="eh-alert eh-alert-success">Groups updated successfully!</div>
            <?php endif; ?>

            <form method="post" id="eh-group-form">
                <?php wp_nonce_field('eh_assign_groups', '_wpnonce'); ?>
                <div class="eh-groups-scrollable">
                    <table class="eh-groups-table">
                        <thead>
                            <tr>
                                <th>Name</th>
                                <th>Select</th>
                                <th>Group</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($students as $student): ?>
                                <?php $current_group_name = $groups_by_id[$student->group_id] ?? ''; ?>
                                <tr>
                                    <td><?php echo esc_html($student->firstName . ' ' . $student->lastName); ?></td>
                                    <td>
                                        <select name="student_group[<?php echo esc_attr($student->studentId); ?>]" class="eh-group-select">
                                            <option value="">-- Select Group --</option>
                                            <?php foreach ($groups as $group): ?>
                                                <option value="<?php echo esc_attr($group['groupId']); ?>" <?php selected($group['groupId'], $student->group_id); ?>>
                                                    <?php echo esc_html($group['groupName']); ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                    </td>
                                    <td><?php echo esc_html($current_group_name); ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <div class="eh-button-container">
                    <button type="submit" name="assign_groups" id="eh-assign-button" class="eh-btn eh-btn-primary" disabled>Assign Groups</button>
                </div>
            </form>
        </div>
        <?php
        return ob_get_clean();
    }
}
