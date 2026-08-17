<?php
defined('ABSPATH') || exit;

/**
 * "Admin" tab inside [eh_teacher_portal] (manage_options only) - the one
 * cohesive place an administrator can import students, add a teacher
 * account, and deactivate one, instead of that being scattered across a
 * separate wp-admin page and shortcodes teachers never see.
 *
 * This does NOT duplicate what already exists elsewhere - it's a hub that
 * links to / wraps it:
 *   - Importing students still happens on the Student List Importer's own
 *     wp-admin page (a whole separate plugin, insert_plugin/
 *     ie_student_list_importer.php) - this tab just links to it rather than
 *     re-implementing CSV parsing here.
 *   - Clearing a season's recordings is still the Season Reset tab, right
 *     next to this one in the same teacher portal.
 *   - Branches/groups/program days are still the Group Manager and Branch
 *     Manager pages.
 * The genuinely new piece is teacher account lifecycle - add a teacher,
 * and "remove" one (deactivate, not delete - see EH_CM_Data::
 * deactivate_teacher()'s docblock for exactly what that does and why).
 */
class EH_CM_Admin_Dashboard {

    public function __construct() {
        add_action('wp_ajax_eh_admin_add_teacher', [$this, 'ajax_add_teacher']);
        add_action('wp_ajax_eh_admin_deactivate_teacher', [$this, 'ajax_deactivate_teacher']);
        add_action('wp_ajax_eh_admin_reactivate_teacher', [$this, 'ajax_reactivate_teacher']);
        // No wp_ajax_nopriv_ hooks - every handler below also re-checks
        // manage_options itself, but there's no reason to let a logged-out
        // request reach this file at all.
    }

    public static function enqueue_assets() {
        wp_enqueue_style('eh-cm-shared');
        wp_enqueue_script('eh-cm-admin-dashboard', EH_CM_URL . 'js/eh-cm-admin-dashboard.js', [], EH_CM_VERSION, true);
        wp_localize_script('eh-cm-admin-dashboard', 'ehAdminAjax', [
            'ajax_url' => admin_url('admin-ajax.php'),
            'nonce'    => wp_create_nonce('eh_admin_action'),
        ]);
    }

    /* ---------------------------------------------------------------
     * AJAX
     * ------------------------------------------------------------- */

    public function ajax_add_teacher() {
        check_ajax_referer('eh_admin_action', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error('You do not have permission to do this.');
        }

        $result = EH_CM_Data::create_teacher_account(
            $_POST['first_name'] ?? '',
            $_POST['last_name'] ?? '',
            $_POST['email'] ?? ''
        );

        if (!$result['ok']) {
            wp_send_json_error($result['error']);
        }
        wp_send_json_success([
            'user_id'      => $result['user_id'],
            'username'     => $result['username'],
            'password'     => $result['password'],
            'display_name' => trim(sanitize_text_field($_POST['first_name'] ?? '') . ' ' . sanitize_text_field($_POST['last_name'] ?? '')),
            'email'        => sanitize_email($_POST['email'] ?? ''),
            'row_html'     => self::render_teacher_row([
                'ID'           => $result['user_id'],
                'display_name' => trim(sanitize_text_field($_POST['first_name'] ?? '') . ' ' . sanitize_text_field($_POST['last_name'] ?? '')),
                'user_email'   => sanitize_email($_POST['email'] ?? ''),
                'deactivated'  => false,
                'is_admin'     => false,
                'group_count'  => 0,
            ]),
        ]);
    }

    public function ajax_deactivate_teacher() {
        check_ajax_referer('eh_admin_action', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error('You do not have permission to do this.');
        }

        $user_id = intval($_POST['user_id'] ?? 0);
        // Self-lockout guard, independent of EH_CM_Data::deactivate_teacher()'s
        // own manage_options check below - an admin who is also a teacher
        // and only has the 'administrator' role would otherwise be able to
        // demote their own account to 'subscriber' and lose manage_options
        // entirely, with no one left able to undo it from this screen.
        if ($user_id === get_current_user_id()) {
            wp_send_json_error("You can't deactivate your own account.");
        }

        $result = EH_CM_Data::deactivate_teacher($user_id);
        if (!$result['ok']) {
            wp_send_json_error($result['message']);
        }
        wp_send_json_success(['message' => $result['message']]);
    }

    public function ajax_reactivate_teacher() {
        check_ajax_referer('eh_admin_action', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error('You do not have permission to do this.');
        }

        $user_id = intval($_POST['user_id'] ?? 0);
        $result = EH_CM_Data::reactivate_teacher($user_id);
        if (!$result['ok']) {
            wp_send_json_error($result['message']);
        }
        wp_send_json_success(['message' => $result['message']]);
    }

    /* ---------------------------------------------------------------
     * Render
     * ------------------------------------------------------------- */

    public static function render_admin_tab() {
        if (!current_user_can('manage_options')) {
            return '<p>You do not have permission to access this page.</p>';
        }

        $teachers = EH_CM_Data::get_all_teacher_accounts();
        $importer_url = self::importer_url();

        ob_start();
        ?>
        <div id="eh-admin-dashboard">
            <div class="eh-form-container">
                <h3>Import students</h3>
                <p>Bulk add or update students from a spreadsheet, using the Student List Importer.</p>
                <?php if ($importer_url): ?>
                    <a href="<?php echo esc_url($importer_url); ?>" class="eh-btn eh-btn-primary" target="_blank" rel="noopener">Open Student List Importer</a>
                <?php else: ?>
                    <div class="eh-alert eh-alert-error">The Student List Importer plugin doesn't seem to be active.</div>
                <?php endif; ?>
            </div>

            <div class="eh-form-container">
                <h3>Add a teacher</h3>
                <p>Creates a new staff WordPress account that can then be assigned to groups from the Teacher &ndash; Group Assignment page.</p>
                <form id="eh-admin-add-teacher-form" class="eh-form">
                    <div class="eh-form-group">
                        <label for="eh-admin-teacher-first">First name:</label>
                        <input type="text" id="eh-admin-teacher-first" name="first_name" class="eh-input" required>
                    </div>
                    <div class="eh-form-group">
                        <label for="eh-admin-teacher-last">Last name:</label>
                        <input type="text" id="eh-admin-teacher-last" name="last_name" class="eh-input" required>
                    </div>
                    <div class="eh-form-group">
                        <label for="eh-admin-teacher-email">Email:</label>
                        <input type="email" id="eh-admin-teacher-email" name="email" class="eh-input" required>
                    </div>
                    <div class="eh-button-container">
                        <button type="submit" class="eh-btn eh-btn-primary" id="eh-admin-add-teacher-btn">Create teacher account</button>
                    </div>
                </form>
                <div id="eh-admin-add-teacher-result"></div>
            </div>

            <h3>Teachers</h3>
            <?php if (empty($teachers)): ?>
                <p class="eh-no-groups">No teacher accounts yet.</p>
            <?php else: ?>
                <div class="eh-table-wrapper">
                    <table class="eh-table">
                        <thead>
                            <tr>
                                <th>Name</th>
                                <th>Email</th>
                                <th>Groups</th>
                                <th>Status</th>
                                <th>Action</th>
                            </tr>
                        </thead>
                        <tbody id="eh-admin-teachers-body">
                            <?php foreach ($teachers as $t): ?>
                                <?php echo self::render_teacher_row($t); ?>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>

            <div class="eh-form-container">
                <h3>Other admin tools</h3>
                <p>
                    Clearing a season's recordings is in the <strong>Season Reset</strong> tab above.
                    Branches, program days, and per-group teacher/day setup are still managed from the
                    Group Manager, Branch Manager, and Teacher &ndash; Group Assignment pages.
                </p>
            </div>
        </div>
        <?php
        return ob_get_clean();
    }

    /** One row of the Teachers table - also reused to build the row AJAX inserts after "Add a teacher." */
    private static function render_teacher_row($t) {
        ob_start();
        ?>
        <tr data-user-id="<?php echo esc_attr($t['ID']); ?>">
            <td class="eh-group-current"><?php echo esc_html($t['display_name']); ?></td>
            <td><?php echo esc_html($t['user_email']); ?></td>
            <td><?php echo intval($t['group_count']); ?></td>
            <td class="eh-admin-teacher-status">
                <?php if ($t['deactivated']): ?>
                    <span class="eh-day-badge eh-day-missing">Deactivated</span>
                <?php else: ?>
                    <span class="eh-day-badge">Active</span>
                <?php endif; ?>
            </td>
            <td class="eh-admin-teacher-action">
                <?php if (!empty($t['is_admin'])): ?>
                    <span class="eh-assign-row-tag">Administrator</span>
                <?php elseif ($t['deactivated']): ?>
                    <button type="button" class="eh-btn eh-btn-small eh-admin-reactivate-btn">Reactivate</button>
                <?php else: ?>
                    <button type="button" class="eh-btn eh-btn-small eh-btn-danger eh-admin-deactivate-btn">Deactivate</button>
                <?php endif; ?>
            </td>
        </tr>
        <?php
        return ob_get_clean();
    }

    /** wp-admin URL for the Student List Importer's Tools page, or null if that plugin isn't active. */
    private static function importer_url() {
        if (!function_exists('eh_sli_register_page')) {
            return null;
        }
        return admin_url('tools.php?page=eh-student-list-importer');
    }
}
