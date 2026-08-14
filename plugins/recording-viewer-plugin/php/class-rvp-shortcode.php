<?php
defined('ABSPATH') || exit;

if (!class_exists('RVP_Shortcode')) {
    class RVP_Shortcode {

        public function __construct() {
            add_shortcode('recording_viewer', [$this, 'render_ui']);
        }

        public function render_ui() {
            // Check if the user is an administrator
            if (!current_user_can('administrator')) {
                auth_redirect();
                return;
            }

            ob_start();
            global $wpdb;
            $initial_data = [];

            // Get all groups
            $groups = $wpdb->get_results("SELECT groupId, groupName FROM ehGroups ORDER BY groupName ASC");
            $initial_data['groups'] = $groups;

            // Get chapters by group (only chapters that have recordings)
            $chapters_by_group_query = "
                SELECT sg.groupId, a.chapter_id
                FROM ie_arp_audio_recordings a
                INNER JOIN ehStudents s ON a.student_id = s.studentId
                INNER JOIN ehStudentsGroup sg ON s.studentId = sg.studentId
                WHERE a.audio_url IS NOT NULL AND a.audio_url <> ''
                GROUP BY sg.groupId, a.chapter_id
                ORDER BY sg.groupId, a.chapter_id
            ";
            
            $chapters_raw = $wpdb->get_results($chapters_by_group_query);
            
            // Organize chapters by group
            $chapters_by_group = [];
            foreach ($chapters_raw as $row) {
                if (!isset($chapters_by_group[$row->groupId])) {
                    $chapters_by_group[$row->groupId] = [];
                }
                $chapters_by_group[$row->groupId][] = $row->chapter_id;
            }
            
            $initial_data['chaptersByGroup'] = $chapters_by_group;

            error_log("RVP Shortcode: Initial data loaded - Groups: " . count($groups) . ", Chapters by group: " . print_r($chapters_by_group, true));

            ?>
            <script>
                const rvpInitialData = <?php echo json_encode($initial_data); ?>;
                const rvpAjaxUrl = '<?php echo admin_url('admin-ajax.php'); ?>';
                const rvpAjaxNonce = '<?php echo wp_create_nonce('rvp_ajax_nonce'); ?>';
            </script>

            <div id="rvp-container" class="eh-container">
                <div id="rvp-breadcrumb" class="eh-list"></div>
                <div id="rvp-main-content" class="eh-list"></div>
            </div>
            <?php
            return ob_get_clean();
        }
    }
}