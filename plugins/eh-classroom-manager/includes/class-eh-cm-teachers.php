<?php
defined('ABSPATH') || exit;

/**
 * [eh_teacher_group_assignment] - admin only.
 *
 * This is the new piece the old plugins never had: which WordPress user
 * (teacher) is allowed to teach which group. A group can have more than
 * one teacher (co-teaching, a regular sub), and a teacher can be assigned
 * to more than one group. This assignment is what lets "Take Attendance"
 * show a teacher only their own groups instead of the whole school.
 */
class EH_CM_Teachers {

    public function __construct() {
        add_shortcode('eh_teacher_group_assignment', [$this, 'render']);
        add_action('wp_enqueue_scripts', [$this, 'enqueue_assets']);
    }

    public function enqueue_assets() {
        global $post;
        if (!is_a($post, 'WP_Post') || !has_shortcode($post->post_content, 'eh_teacher_group_assignment')) {
            return;
        }
        wp_enqueue_style('eh-cm-shared');
    }

    public function render($atts = []) {
        if (!current_user_can('manage_options')) {
            return '<p>You do not have permission to access this page.</p>';
        }

        wp_enqueue_style('eh-cm-shared');

        $message = $this->handle_form_submission();
        $groups  = EH_CM_Data::get_all_groups();
        $teachers = EH_CM_Data::get_eligible_teachers();

        ob_start();
        ?>
        <div class="eh-manager-container">
            <h2>Teacher &ndash; Group Assignment</h2>

            <?php if ($message): ?>
                <div class="eh-alert <?php echo esc_attr($message['type']); ?>">
                    <?php echo esc_html($message['text']); ?>
                </div>
            <?php endif; ?>

            <?php if (empty($groups)): ?>
                <p class="eh-no-groups">No groups found yet. Create groups first with the Group Manager.</p>
            <?php elseif (empty($teachers)): ?>
                <p class="eh-no-groups">No eligible staff accounts found. Teachers need at least the "edit posts" capability (any Editor or Author-level WordPress account).</p>
            <?php else: ?>
                <div class="eh-tab-content">
                    <div class="eh-table-wrapper">
                        <table class="eh-table">
                            <thead>
                                <tr>
                                    <th>Group</th>
                                    <th>Day</th>
                                    <th>Assigned Teachers</th>
                                    <th style="width: 260px;">Add a Teacher</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($groups as $group): ?>
                                    <?php
                                    $gid = intval($group['groupId']);
                                    $assigned = EH_CM_Data::get_teachers_for_group($gid);
                                    $assigned_ids = array_column($assigned, 'userId');
                                    ?>
                                    <tr>
                                        <td class="eh-group-current"><?php echo esc_html($group['groupName']); ?></td>
                                        <td>
                                            <?php if (!empty($group['day_name'])): ?>
                                                <span class="eh-day-badge"><?php echo esc_html($group['day_name'] . ' - ' . $group['start_time']); ?></span>
                                            <?php else: ?>
                                                <span class="eh-day-badge eh-day-missing">No day assigned</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <?php if (empty($assigned)): ?>
                                                <span class="eh-chip eh-chip-empty">No teacher assigned</span>
                                            <?php else: ?>
                                                <?php foreach ($assigned as $t): ?>
                                                    <form method="post" class="eh-chip-form">
                                                        <?php wp_nonce_field('eh_teacher_assign_action', 'eh_nonce'); ?>
                                                        <input type="hidden" name="action" value="remove_teacher">
                                                        <input type="hidden" name="assignment_id" value="<?php echo esc_attr($t['assignmentId']); ?>">
                                                        <span class="eh-chip">
                                                            <?php echo esc_html($t['display_name']); ?>
                                                            <button type="submit" class="eh-chip-remove" aria-label="Remove <?php echo esc_attr($t['display_name']); ?> from <?php echo esc_attr($group['groupName']); ?>" onclick="return confirm('Remove this teacher from the group?');">×</button>
                                                        </span>
                                                    </form>
                                                <?php endforeach; ?>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <?php
                                            $available = array_filter($teachers, function ($t) use ($assigned_ids) {
                                                return !in_array($t->ID, $assigned_ids, true);
                                            });
                                            ?>
                                            <?php if (empty($available)): ?>
                                                <span class="eh-day-badge eh-day-missing">All staff assigned</span>
                                            <?php else: ?>
                                                <form method="post" class="eh-inline-form">
                                                    <?php wp_nonce_field('eh_teacher_assign_action', 'eh_nonce'); ?>
                                                    <input type="hidden" name="action" value="assign_teacher">
                                                    <input type="hidden" name="group_id" value="<?php echo esc_attr($gid); ?>">
                                                    <select name="teacher_user_id" class="eh-select" required>
                                                        <option value="">-- Choose staff --</option>
                                                        <?php foreach ($available as $t): ?>
                                                            <option value="<?php echo esc_attr($t->ID); ?>"><?php echo esc_html($t->display_name); ?></option>
                                                        <?php endforeach; ?>
                                                    </select>
                                                    <button type="submit" class="eh-btn eh-btn-primary eh-btn-small">Add</button>
                                                </form>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            <?php endif; ?>
        </div>
        <?php
        return ob_get_clean();
    }

    private function handle_form_submission() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            return null;
        }
        if (!isset($_POST['eh_nonce']) || !wp_verify_nonce($_POST['eh_nonce'], 'eh_teacher_assign_action')) {
            return ['type' => 'eh-alert-error', 'text' => 'Security check failed.'];
        }

        if (($_POST['action'] ?? '') === 'assign_teacher') {
            $group_id   = intval($_POST['group_id'] ?? 0);
            $teacher_id = intval($_POST['teacher_user_id'] ?? 0);

            if (!EH_CM_Data::group_exists($group_id)) {
                return ['type' => 'eh-alert-error', 'text' => 'Invalid group.'];
            }
            $teacher = get_userdata($teacher_id);
            if (!$teacher || !user_can($teacher, 'edit_posts')) {
                return ['type' => 'eh-alert-error', 'text' => 'Invalid staff account.'];
            }

            $ok = EH_CM_Data::assign_teacher_to_group($group_id, $teacher_id);
            return $ok
                ? ['type' => 'eh-alert-success', 'text' => 'Teacher assigned to group.']
                : ['type' => 'eh-alert-error', 'text' => 'Could not assign teacher.'];
        }

        if (($_POST['action'] ?? '') === 'remove_teacher') {
            $assignment_id = intval($_POST['assignment_id'] ?? 0);
            $ok = EH_CM_Data::remove_teacher_assignment($assignment_id);
            return $ok
                ? ['type' => 'eh-alert-success', 'text' => 'Teacher removed from group.']
                : ['type' => 'eh-alert-error', 'text' => 'Could not remove teacher.'];
        }

        return null;
    }
}
