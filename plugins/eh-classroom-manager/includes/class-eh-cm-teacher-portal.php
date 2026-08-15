<?php
defined('ABSPATH') || exit;

/**
 * [eh_teacher_portal] - staff: the new unified dashboard. One page, three
 * tabs (My Groups, Assign Students, Take Attendance) instead of three
 * separate pages. Everything here is scoped to the logged-in teacher's own
 * groups (an admin sees everything) - reuses EH_CM_Data throughout, and
 * reuses EH_CM_Attendance's widget for the attendance tab rather than
 * duplicating that logic.
 *
 * This does not replace the four original shortcodes ([eh_group_manager],
 * [assign_students_to_groups], [take_attendance_plugin],
 * [gar_attendance-report-report]) - those still work if a page still uses
 * them. This is a new, simpler front door for teachers going forward.
 */
class EH_CM_Teacher_Portal {

    public function __construct() {
        add_shortcode('eh_teacher_portal', [$this, 'render']);
        add_action('wp_enqueue_scripts', [$this, 'enqueue_assets']);
    }

    public function enqueue_assets() {
        global $post;
        if (!is_a($post, 'WP_Post') || !has_shortcode($post->post_content, 'eh_teacher_portal')) {
            return;
        }
        if (!current_user_can('edit_posts')) {
            return;
        }
        wp_enqueue_style('eh-cm-shared');
        wp_enqueue_style('eh-cm-brand');
        wp_enqueue_script('eh-cm-groups', EH_CM_URL . 'js/eh-cm-groups.js', [], EH_CM_VERSION, true);
        EH_CM_Attendance::enqueue_widget_assets();
    }

    public function render($atts = []) {
        if (!current_user_can('edit_posts')) {
            return '<p>You do not have permission to access this page.</p>';
        }

        $this->enqueue_assets();

        $user_id = get_current_user_id();
        $message = $this->handle_form_submission($user_id);
        $current_tab = isset($_GET['tab']) ? sanitize_text_field($_GET['tab']) : 'groups';

        ob_start();
        ?>
        <div class="eh-manager-container eh-cm-brand">
            <h2>Teacher Portal</h2>

            <?php if ($message): ?>
                <div class="eh-alert <?php echo esc_attr($message['type']); ?>">
                    <?php echo esc_html($message['text']); ?>
                </div>
            <?php endif; ?>

            <div class="eh-tabs">
                <button class="eh-tab <?php echo $current_tab === 'groups' ? 'active' : ''; ?>" data-tab="groups">My Groups</button>
                <button class="eh-tab <?php echo $current_tab === 'assign' ? 'active' : ''; ?>" data-tab="assign">Assign Students</button>
                <button class="eh-tab <?php echo $current_tab === 'attendance' ? 'active' : ''; ?>" data-tab="attendance">Take Attendance</button>
            </div>

            <div class="eh-tab-content">
                <div id="groups-tab" class="eh-tab-pane <?php echo $current_tab === 'groups' ? 'active' : ''; ?>">
                    <?php echo $this->render_my_groups_tab($user_id); ?>
                </div>
                <div id="assign-tab" class="eh-tab-pane <?php echo $current_tab === 'assign' ? 'active' : ''; ?>">
                    <?php echo $this->render_assign_students_tab($user_id); ?>
                </div>
                <div id="attendance-tab" class="eh-tab-pane <?php echo $current_tab === 'attendance' ? 'active' : ''; ?>">
                    <?php echo EH_CM_Attendance::render_widget(false); ?>
                </div>
            </div>
        </div>
        <?php
        return ob_get_clean();
    }

    /* ---------------------------------------------------------------
     * My Groups tab
     * ------------------------------------------------------------- */

    private function render_my_groups_tab($user_id) {
        $groups = EH_CM_Data::get_groups_for_user($user_id);
        $branches = EH_CM_Data::get_all_branches();
        $days = EH_CM_Data::get_available_days();

        ob_start();
        ?>
        <div class="eh-form-container">
            <h3>Create a new group</h3>
            <?php if (empty($branches) || empty($days)): ?>
                <div class="eh-alert eh-alert-error">Ask your administrator to set up at least one branch and one day/time before creating a group.</div>
            <?php else: ?>
                <form method="post" class="eh-form">
                    <?php wp_nonce_field('eh_portal_action', 'eh_nonce'); ?>
                    <input type="hidden" name="action" value="portal_create_group">
                    <input type="hidden" name="tab" value="groups">
                    <div class="eh-form-group">
                        <label for="portal_group_name">Group Name:</label>
                        <input type="text" id="portal_group_name" name="group_name" class="eh-input" required placeholder="Enter group name">
                    </div>
                    <div class="eh-form-group">
                        <label for="portal_group_branch">Branch:</label>
                        <select id="portal_group_branch" name="branch_id" class="eh-select" required>
                            <option value="">-- Choose a branch --</option>
                            <?php foreach ($branches as $branch): ?>
                                <option value="<?php echo esc_attr($branch['branchId']); ?>"><?php echo esc_html($branch['branchName']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="eh-form-group">
                        <label for="portal_group_day">Day &amp; Time:</label>
                        <select id="portal_group_day" name="program_day_id" class="eh-select" required>
                            <option value="">-- Choose a day and time --</option>
                            <?php foreach ($days as $entry): ?>
                                <option value="<?php echo esc_attr($entry['id']); ?>"><?php echo esc_html($entry['day_name'] . ' - ' . $entry['start_time']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="eh-button-container">
                        <button type="submit" class="eh-btn eh-btn-primary">Create Group</button>
                    </div>
                </form>
            <?php endif; ?>
        </div>

        <h3>My groups</h3>
        <?php if (empty($groups)): ?>
            <p class="eh-no-groups">You don't have any groups yet. Create one above.</p>
        <?php else: ?>
            <div class="eh-table-wrapper">
                <table class="eh-table">
                    <thead>
                        <tr>
                            <th>Group</th>
                            <th>Branch</th>
                            <th>Day</th>
                            <th>Teachers</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($groups as $group): ?>
                            <?php $teachers = EH_CM_Data::get_teachers_for_group($group['groupId']); ?>
                            <tr>
                                <td class="eh-group-current"><?php echo esc_html($group['groupName']); ?></td>
                                <td>
                                    <?php if (!empty($group['branchName'])): ?>
                                        <span class="eh-day-badge"><?php echo esc_html($group['branchName']); ?></span>
                                    <?php else: ?>
                                        <span class="eh-day-badge eh-day-missing">No branch</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if (!empty($group['day_name'])): ?>
                                        <span class="eh-day-badge"><?php echo esc_html($group['day_name'] . ' - ' . $group['start_time']); ?></span>
                                    <?php else: ?>
                                        <span class="eh-day-badge eh-day-missing">No day</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if (empty($teachers)): ?>
                                        <span class="eh-chip eh-chip-empty">None</span>
                                    <?php else: ?>
                                        <?php foreach ($teachers as $t): ?>
                                            <span class="eh-chip"><?php echo esc_html($t['display_name']); ?></span>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
        <?php
        return ob_get_clean();
    }

    /* ---------------------------------------------------------------
     * Assign Students tab
     * ------------------------------------------------------------- */

    private function render_assign_students_tab($user_id) {
        $groups = EH_CM_Data::get_groups_for_user($user_id);

        ob_start();

        if (empty($groups)) {
            echo '<p class="eh-no-groups">You need at least one group before you can assign students. Create one in the "My Groups" tab.</p>';
            return ob_get_clean();
        }

        $selected_group_id = isset($_GET['group_id']) ? intval($_GET['group_id']) : intval($groups[0]['groupId']);
        // A teacher may only manage rosters for their own groups (admins:
        // any group) - re-validated here, not just left to the dropdown.
        if (!EH_CM_Data::user_can_access_group($user_id, $selected_group_id)) {
            $selected_group_id = intval($groups[0]['groupId']);
        }

        $selected_group = null;
        foreach ($groups as $g) {
            if ((int) $g['groupId'] === $selected_group_id) {
                $selected_group = $g;
                break;
            }
        }
        ?>
        <form method="get" class="eh-inline-form" style="margin-bottom: 16px;">
            <input type="hidden" name="tab" value="assign">
            <?php
            // Preserve the current page/post so this GET form doesn't lose context.
            if (!empty($_GET['page_id'])) {
                echo '<input type="hidden" name="page_id" value="' . esc_attr(intval($_GET['page_id'])) . '">';
            }
            ?>
            <label for="assign-group-select" style="margin-right: 8px;">Group:</label>
            <select id="assign-group-select" name="group_id" class="eh-select" onchange="this.form.submit()">
                <?php foreach ($groups as $group): ?>
                    <option value="<?php echo esc_attr($group['groupId']); ?>" <?php selected((int) $group['groupId'], $selected_group_id); ?>>
                        <?php echo esc_html($group['groupName']); ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </form>

        <?php if (!$selected_group): ?>
            <p class="eh-no-groups">Group not found.</p>
        <?php elseif (empty($selected_group['branchId'])): ?>
            <div class="eh-alert eh-alert-error">This group has no branch assigned, so its roster can't be determined. Ask an admin to set its branch in the Group Manager.</div>
        <?php else: ?>
            <?php $branch_students = EH_CM_Data::get_students_by_branch((int) $selected_group['branchId']); ?>
            <?php if (empty($branch_students)): ?>
                <p class="eh-no-groups">No students found at this group's branch yet. Upload a roster via the Student List Importer in wp-admin.</p>
            <?php else: ?>
                <div class="eh-table-wrapper">
                    <table class="eh-table">
                        <thead>
                            <tr>
                                <th>Name</th>
                                <th>Current Group</th>
                                <th style="width: 160px;">Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($branch_students as $student): ?>
                                <?php $in_this_group = ((int) $student->group_id === $selected_group_id); ?>
                                <tr>
                                    <td><?php echo esc_html($student->firstName . ' ' . $student->lastName); ?></td>
                                    <td>
                                        <?php if ($in_this_group): ?>
                                            <span class="eh-chip"><?php echo esc_html($selected_group['groupName']); ?></span>
                                        <?php elseif ($student->group_id): ?>
                                            <span class="eh-chip eh-chip-empty">Another group</span>
                                        <?php else: ?>
                                            <span class="eh-chip eh-chip-empty">Unassigned</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <form method="post">
                                            <?php wp_nonce_field('eh_portal_action', 'eh_nonce'); ?>
                                            <input type="hidden" name="tab" value="assign">
                                            <input type="hidden" name="group_id" value="<?php echo esc_attr($selected_group_id); ?>">
                                            <input type="hidden" name="student_id" value="<?php echo esc_attr($student->studentId); ?>">
                                            <?php if ($in_this_group): ?>
                                                <input type="hidden" name="action" value="portal_remove_student">
                                                <button type="submit" class="eh-btn eh-btn-small">Remove</button>
                                            <?php else: ?>
                                                <input type="hidden" name="action" value="portal_add_student">
                                                <button type="submit" class="eh-btn eh-btn-primary eh-btn-small">Add to this group</button>
                                            <?php endif; ?>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        <?php endif; ?>
        <?php
        return ob_get_clean();
    }

    /* ---------------------------------------------------------------
     * Form handling
     * ------------------------------------------------------------- */

    private function handle_form_submission($user_id) {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            return null;
        }
        if (!isset($_POST['eh_nonce']) || !wp_verify_nonce($_POST['eh_nonce'], 'eh_portal_action')) {
            return ['type' => 'eh-alert-error', 'text' => 'Security check failed.'];
        }

        $action = $_POST['action'] ?? '';

        if ($action === 'portal_create_group') {
            $name = sanitize_text_field($_POST['group_name'] ?? '');
            $branch_id = intval($_POST['branch_id'] ?? 0);
            $day_id = intval($_POST['program_day_id'] ?? 0);

            if ($name === '') {
                return ['type' => 'eh-alert-error', 'text' => 'Group name cannot be empty.'];
            }
            if (!EH_CM_Data::branch_exists($branch_id)) {
                return ['type' => 'eh-alert-error', 'text' => 'Invalid branch selected.'];
            }
            $valid_day_ids = array_column(EH_CM_Data::get_available_days(), 'id');
            if (!in_array($day_id, $valid_day_ids)) {
                return ['type' => 'eh-alert-error', 'text' => 'Invalid day/time selected.'];
            }

            $new_group_id = EH_CM_Data::create_group($name, $day_id, $branch_id, $user_id);
            return $new_group_id
                ? ['type' => 'eh-alert-success', 'text' => 'Group created - you\'ve been added as its teacher.']
                : ['type' => 'eh-alert-error', 'text' => 'Could not create group.'];
        }

        if ($action === 'portal_add_student' || $action === 'portal_remove_student') {
            $group_id = intval($_POST['group_id'] ?? 0);
            $student_id = intval($_POST['student_id'] ?? 0);

            // A teacher may only touch rosters for groups they're actually
            // assigned to - re-checked here regardless of what the form posted.
            if (!EH_CM_Data::user_can_access_group($user_id, $group_id)) {
                return ['type' => 'eh-alert-error', 'text' => 'You are not assigned to this group.'];
            }

            if ($action === 'portal_add_student') {
                // Owning group_id isn't enough on its own: the UI only lists
                // students from the group's own branch, but that's just a
                // display filter, not access control. Without this check, a
                // teacher authorized for their own group could still add a
                // student from a completely different branch by posting an
                // arbitrary student_id directly.
                $group_branch_id = EH_CM_Data::get_group_branch_id($group_id);
                $student_branch_id = EH_CM_Data::get_student_branch_id($student_id);
                if ($group_branch_id === null || $student_branch_id === null || $group_branch_id !== $student_branch_id) {
                    return ['type' => 'eh-alert-error', 'text' => 'That student is not in this group\'s branch.'];
                }

                $ok = EH_CM_Data::assign_student_to_group($student_id, $group_id);
                return $ok
                    ? ['type' => 'eh-alert-success', 'text' => 'Student added to the group.']
                    : ['type' => 'eh-alert-error', 'text' => 'Could not add student.'];
            }

            // Same reasoning for removal: EH_CM_Data::remove_student_from_group()
            // deletes by student_id alone, with no group_id constraint. Without
            // this check, a teacher authorized for group A could remove any
            // student from any group elsewhere just by posting group_id=A
            // (which passes the ownership check above) alongside a student_id
            // that's actually a member of a totally different group.
            if (!EH_CM_Data::student_is_in_group($student_id, $group_id)) {
                return ['type' => 'eh-alert-error', 'text' => 'That student is not currently in this group.'];
            }

            $ok = EH_CM_Data::remove_student_from_group($student_id);
            return $ok
                ? ['type' => 'eh-alert-success', 'text' => 'Student removed from the group.']
                : ['type' => 'eh-alert-error', 'text' => 'Could not remove student.'];
        }

        return null;
    }
}
