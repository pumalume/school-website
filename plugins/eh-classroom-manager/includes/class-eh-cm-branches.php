<?php
defined('ABSPATH') || exit;

/**
 * [eh_branch_manager] - admin only: add/rename/delete physical branches
 * (school locations). A branch can't be deleted while any group or student
 * still references it (see EH_CM_Data::delete_branch).
 */
class EH_CM_Branches {

    public function __construct() {
        add_shortcode('eh_branch_manager', [$this, 'render']);
    }

    public function render($atts = []) {
        if (!current_user_can('manage_options')) {
            return '<p>You do not have permission to access this page.</p>';
        }

        wp_enqueue_style('eh-cm-shared');

        $message = $this->handle_form_submission();
        $branches = EH_CM_Data::get_all_branches();

        ob_start();
        ?>
        <div class="eh-manager-container">
            <h2>Branch Manager</h2>

            <?php if ($message): ?>
                <div class="eh-alert <?php echo esc_attr($message['type']); ?>">
                    <?php echo esc_html($message['text']); ?>
                </div>
            <?php endif; ?>

            <div class="eh-tab-content">
                <div class="eh-form-container">
                    <form method="post" class="eh-form">
                        <?php wp_nonce_field('eh_branch_action', 'eh_nonce'); ?>
                        <input type="hidden" name="action" value="add_branch">
                        <div class="eh-form-group">
                            <label for="eh_branch_name">New Branch Name:</label>
                            <input type="text" id="eh_branch_name" name="eh_branch_name" class="eh-input" required placeholder="e.g. Kadıköy, Bakırköy">
                        </div>
                        <div class="eh-button-container">
                            <button type="submit" class="eh-btn eh-btn-primary">Add Branch</button>
                        </div>
                    </form>
                </div>

                <?php if (empty($branches)): ?>
                    <p class="eh-no-groups">No branches yet. Add your first one above.</p>
                <?php else: ?>
                    <div class="eh-table-wrapper">
                        <table class="eh-table">
                            <thead>
                                <tr>
                                    <th>Branch Name</th>
                                    <th style="width: 80px; text-align: center;">Delete</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($branches as $branch): ?>
                                    <?php $bid = intval($branch['branchId']); ?>
                                    <tr>
                                        <td>
                                            <form method="post" class="eh-inline-form">
                                                <?php wp_nonce_field('eh_branch_action', 'eh_nonce'); ?>
                                                <input type="hidden" name="action" value="rename_branch">
                                                <input type="hidden" name="branch_id" value="<?php echo esc_attr($bid); ?>">
                                                <input type="text" name="branch_name" value="<?php echo esc_attr($branch['branchName']); ?>" class="eh-input">
                                                <button type="submit" class="eh-btn eh-btn-primary eh-btn-small">Save</button>
                                            </form>
                                        </td>
                                        <td style="text-align: center;">
                                            <form method="post" onsubmit="return confirm('Delete this branch? Only works if no groups or students are assigned to it.');">
                                                <?php wp_nonce_field('eh_branch_action', 'eh_nonce'); ?>
                                                <input type="hidden" name="action" value="delete_branch">
                                                <input type="hidden" name="branch_id" value="<?php echo esc_attr($bid); ?>">
                                                <button type="submit" class="eh-btn-delete" aria-label="Delete <?php echo esc_attr($branch['branchName']); ?>">×</button>
                                            </form>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </div>
        <?php
        return ob_get_clean();
    }

    private function handle_form_submission() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            return null;
        }
        if (!isset($_POST['eh_nonce']) || !wp_verify_nonce($_POST['eh_nonce'], 'eh_branch_action')) {
            return ['type' => 'eh-alert-error', 'text' => 'Security check failed.'];
        }

        $action = $_POST['action'] ?? '';

        if ($action === 'add_branch') {
            $name = sanitize_text_field($_POST['eh_branch_name'] ?? '');
            if ($name === '') {
                return ['type' => 'eh-alert-error', 'text' => 'Branch name cannot be empty.'];
            }
            $ok = EH_CM_Data::create_branch($name);
            return $ok
                ? ['type' => 'eh-alert-success', 'text' => 'Branch added.']
                : ['type' => 'eh-alert-error', 'text' => 'Could not add branch (name may already exist).'];
        }

        if ($action === 'rename_branch') {
            $branch_id = intval($_POST['branch_id'] ?? 0);
            $name = sanitize_text_field($_POST['branch_name'] ?? '');
            if (!EH_CM_Data::branch_exists($branch_id) || $name === '') {
                return ['type' => 'eh-alert-error', 'text' => 'Invalid branch or name.'];
            }
            EH_CM_Data::rename_branch($branch_id, $name);
            return ['type' => 'eh-alert-success', 'text' => 'Branch renamed.'];
        }

        if ($action === 'delete_branch') {
            $branch_id = intval($_POST['branch_id'] ?? 0);
            $result = EH_CM_Data::delete_branch($branch_id);
            return $result === true
                ? ['type' => 'eh-alert-success', 'text' => 'Branch deleted.']
                : ['type' => 'eh-alert-error', 'text' => $result];
        }

        return null;
    }
}
