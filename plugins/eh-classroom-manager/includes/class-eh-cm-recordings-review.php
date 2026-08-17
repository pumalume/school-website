<?php
defined('ABSPATH') || exit;

/**
 * Two things, both about staff reviewing/managing student recordings:
 *
 *  - "Review Recordings" tab in [eh_teacher_portal]: drill down
 *    Group -> Chapter -> Student -> recordings, mark a chapter reviewed
 *    (complete / needs revision / incomplete) with notes, delete a single
 *    recording or a student's/group's whole chapter. Available to any
 *    teacher, scoped to their own groups (EH_CM_Data::get_reviewable_groups())
 *    - this replaces Recording Viewer Plugin, which was administrator-only
 *    and had NO group/branch scoping at all (any admin saw every group
 *    from every branch). That gap is what this rewrite fixes.
 *
 *  - "Season Reset" tab, same page, admin-only (manage_options): bulk-clear
 *    every recording (optionally scoped to one branch) for a fresh season,
 *    removing both the database rows and the files on disk. Requires
 *    typing a confirmation phrase, same pattern as the Student List
 *    Importer's "replace" mode.
 *
 * Every rendered value that comes from the database (student/group names,
 * picture labels, filenames) is written to the DOM via textContent, never
 * built into an HTML string and injected with innerHTML - Recording Viewer
 * Plugin's JS did the latter throughout, which meant an unusual student or
 * group name could execute script in whichever admin opened the review
 * screen next. Not repeating that here.
 */
class EH_CM_Recordings_Review {

    public function __construct() {
        // Review (teacher, scoped to their own groups)
        add_action('wp_ajax_eh_review_get_groups_data', [$this, 'ajax_get_groups_data']);
        add_action('wp_ajax_eh_review_get_students', [$this, 'ajax_get_students']);
        add_action('wp_ajax_eh_review_get_recordings', [$this, 'ajax_get_recordings']);
        add_action('wp_ajax_eh_review_save_completion', [$this, 'ajax_save_completion']);
        add_action('wp_ajax_eh_review_delete_recording', [$this, 'ajax_delete_recording']);
        add_action('wp_ajax_eh_review_delete_student_chapter', [$this, 'ajax_delete_student_chapter']);
        add_action('wp_ajax_eh_review_delete_group_chapter', [$this, 'ajax_delete_group_chapter']);

        // Season reset (admin only)
        add_action('wp_ajax_eh_review_reset_stats', [$this, 'ajax_reset_stats']);
        add_action('wp_ajax_eh_review_reset_apply', [$this, 'ajax_reset_apply']);
    }

    public static function enqueue_assets() {
        wp_enqueue_script('eh-cm-recordings-review', EH_CM_URL . 'js/eh-cm-recordings-review.js', [], EH_CM_VERSION, true);
        wp_localize_script('eh-cm-recordings-review', 'ehReviewAjax', [
            'ajax_url' => admin_url('admin-ajax.php'),
            'nonce'    => wp_create_nonce('eh_review_action'),
        ]);
    }

    /* ---------------------------------------------------------------
     * Review Recordings tab (teacher, own groups only)
     * ------------------------------------------------------------- */

    public static function render_review_tab($user_id) {
        $groups = EH_CM_Data::get_reviewable_groups($user_id);

        ob_start();
        ?>
        <div id="eh-review-container" class="eh-recordings-review">
            <?php if (empty($groups)): ?>
                <p class="eh-no-groups">None of your groups have any recordings yet.</p>
            <?php else: ?>
                <div id="eh-review-breadcrumb" class="eh-recordings-breadcrumb"></div>
                <div id="eh-review-main"></div>
            <?php endif; ?>
        </div>
        <?php
        return ob_get_clean();
    }

    /** Initial groups list + chapter map for the logged-in teacher, for the JS drill-down. */
    public function ajax_get_groups_data() {
        check_ajax_referer('eh_review_action', 'nonce');
        if (!current_user_can('edit_posts')) {
            wp_send_json_error('You do not have permission to do this.');
        }

        $user_id = get_current_user_id();
        $groups = EH_CM_Data::get_reviewable_groups($user_id);

        $chapters_by_group = [];
        foreach ($groups as $group) {
            $chapters_by_group[(int) $group['groupId']] = EH_CM_Data::get_chapters_with_recordings_for_group((int) $group['groupId']);
        }

        wp_send_json_success([
            'groups'          => $groups,
            'chaptersByGroup' => $chapters_by_group,
        ]);
    }

    public function ajax_get_students() {
        check_ajax_referer('eh_review_action', 'nonce');
        if (!current_user_can('edit_posts')) {
            wp_send_json_error('You do not have permission to do this.');
        }

        $group_id = intval($_POST['group_id'] ?? 0);
        $chapter  = intval($_POST['chapter'] ?? 0);
        if (!$this->can_review_group($group_id) || $chapter <= 0) {
            wp_send_json_error('You are not assigned to this group.');
        }

        $students = EH_CM_Data::get_students_with_recordings($group_id, $chapter);
        wp_send_json_success(['students' => $students]);
    }

    public function ajax_get_recordings() {
        check_ajax_referer('eh_review_action', 'nonce');
        if (!current_user_can('edit_posts')) {
            wp_send_json_error('You do not have permission to do this.');
        }

        $group_id   = intval($_POST['group_id'] ?? 0);
        $chapter    = intval($_POST['chapter'] ?? 0);
        $student_id = intval($_POST['student_id'] ?? 0);

        if (!$this->can_review_group($group_id) || $chapter <= 0 || !$student_id) {
            wp_send_json_error('You are not assigned to this group.');
        }
        // The student being reviewed must actually belong to the group
        // being claimed - without this, a teacher authorized for group A
        // could pull any student's recordings just by posting group_id=A
        // alongside a student_id that's really in group B.
        if (!EH_CM_Data::student_is_in_group($student_id, $group_id)) {
            wp_send_json_error('That student is not in this group.');
        }

        $data = EH_CM_Data::get_chapter_review_data($student_id, $chapter, $group_id);

        // Attendance for this student in this same group, so a teacher
        // reviewing a student's practice recordings can see at a glance
        // whether they've been showing up - previously this required
        // leaving the tab entirely for the separate Attendance Report.
        // Only the summary numbers, not the full per-date grid - this is a
        // quick-context line, not a duplicate of that report.
        $attendance = EH_CM_Data::get_attendance_summary_for_student($student_id, $group_id);
        $data['attendance'] = [
            'percentage' => $attendance['percentage'],
            'attended'   => $attendance['attended'],
            'total'      => $attendance['total'],
        ];

        wp_send_json_success($data);
    }

    public function ajax_save_completion() {
        check_ajax_referer('eh_review_action', 'nonce');
        if (!current_user_can('edit_posts')) {
            wp_send_json_error('You do not have permission to do this.');
        }

        $group_id   = intval($_POST['group_id'] ?? 0);
        $chapter    = intval($_POST['chapter'] ?? 0);
        $student_id = intval($_POST['student_id'] ?? 0);
        $status     = sanitize_text_field($_POST['completion_status'] ?? 'incomplete');
        $notes      = sanitize_textarea_field($_POST['teacher_notes'] ?? '');

        if (!$this->can_review_group($group_id) || $chapter <= 0 || !$student_id) {
            wp_send_json_error('You are not assigned to this group.');
        }
        if (!EH_CM_Data::student_is_in_group($student_id, $group_id)) {
            wp_send_json_error('That student is not in this group.');
        }
        $allowed_statuses = ['incomplete', 'completed', 'needs_revision'];
        if (!in_array($status, $allowed_statuses, true)) {
            wp_send_json_error('Invalid status.');
        }

        $ok = EH_CM_Data::save_completion_review($student_id, $chapter, $group_id, $status, $notes, get_current_user_id());
        if (!$ok) {
            wp_send_json_error('Could not save. Please try again.');
        }
        wp_send_json_success(['message' => 'Review saved.']);
    }

    public function ajax_delete_recording() {
        check_ajax_referer('eh_review_action', 'nonce');
        if (!current_user_can('edit_posts')) {
            wp_send_json_error('You do not have permission to do this.');
        }

        $group_id     = intval($_POST['group_id'] ?? 0);
        $chapter      = intval($_POST['chapter'] ?? 0);
        $student_id   = intval($_POST['student_id'] ?? 0);
        $media_string = sanitize_file_name($_POST['media_string'] ?? '');

        if (!$this->can_review_group($group_id) || $chapter <= 0 || !$student_id || $media_string === '') {
            wp_send_json_error('Missing or invalid parameters.');
        }
        if (!EH_CM_Data::student_is_in_group($student_id, $group_id)) {
            wp_send_json_error('That student is not in this group.');
        }

        EH_CM_Data::delete_recording($student_id, $chapter, $media_string);
        self::delete_recording_file($chapter, $student_id, $media_string);

        wp_send_json_success(['message' => 'Recording deleted.']);
    }

    public function ajax_delete_student_chapter() {
        check_ajax_referer('eh_review_action', 'nonce');
        if (!current_user_can('edit_posts')) {
            wp_send_json_error('You do not have permission to do this.');
        }

        $group_id   = intval($_POST['group_id'] ?? 0);
        $chapter    = intval($_POST['chapter'] ?? 0);
        $student_id = intval($_POST['student_id'] ?? 0);

        if (!$this->can_review_group($group_id) || $chapter <= 0 || !$student_id) {
            wp_send_json_error('Missing or invalid parameters.');
        }
        if (!EH_CM_Data::student_is_in_group($student_id, $group_id)) {
            wp_send_json_error('That student is not in this group.');
        }

        $count = EH_CM_Data::delete_student_chapter_recordings($student_id, $chapter);
        self::delete_student_chapter_folder($chapter, $student_id);

        wp_send_json_success(['message' => 'Deleted ' . $count . ' recording(s).']);
    }

    public function ajax_delete_group_chapter() {
        check_ajax_referer('eh_review_action', 'nonce');
        if (!current_user_can('edit_posts')) {
            wp_send_json_error('You do not have permission to do this.');
        }

        $group_id = intval($_POST['group_id'] ?? 0);
        $chapter  = intval($_POST['chapter'] ?? 0);

        if (!$this->can_review_group($group_id) || $chapter <= 0) {
            wp_send_json_error('Missing or invalid parameters.');
        }

        $affected_student_ids = EH_CM_Data::delete_group_chapter_recordings($group_id, $chapter);
        foreach ($affected_student_ids as $student_id) {
            self::delete_student_chapter_folder($chapter, $student_id);
        }

        wp_send_json_success(['message' => 'Deleted recordings for ' . count($affected_student_ids) . ' student(s).']);
    }

    /** A teacher may review group_id if they're assigned to it (admins: any group). */
    private function can_review_group($group_id) {
        if (!$group_id) {
            return false;
        }
        return EH_CM_Data::user_can_access_group(get_current_user_id(), $group_id);
    }

    /* ---------------------------------------------------------------
     * File cleanup helpers - shared path convention with
     * EH_CM_Practice::recording_dir(), not re-derived here.
     * ------------------------------------------------------------- */

    private static function delete_recording_file($chapter, $student_id, $media_string) {
        $dir = EH_CM_Practice::recording_dir($chapter, $student_id);
        $matches = glob($dir . '/' . $media_string . '.*');
        if (!$matches) {
            return;
        }
        $real_dir = realpath(dirname($dir)); // .../arp-audio-recordings
        foreach ($matches as $file) {
            $real_file = realpath($file);
            // Defense in depth: even though $chapter/$student_id are
            // int-cast and $media_string is filename-sanitized above,
            // never unlink anything outside the recordings folder.
            if ($real_file !== false && $real_dir !== false && strpos($real_file, $real_dir) === 0) {
                @unlink($real_file);
            }
        }
    }

    private static function delete_student_chapter_folder($chapter, $student_id) {
        $dir = EH_CM_Practice::recording_dir($chapter, $student_id);
        if (!is_dir($dir)) {
            return;
        }
        $files = glob($dir . '/*');
        foreach ((array) $files as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
        @rmdir($dir);
    }

    /** Every per-chapter recordings folder a student has, across all chapters - for season reset. */
    private static function delete_all_files_for_student($student_id) {
        $upload_dir = wp_upload_dir();
        $base = $upload_dir['basedir'] . '/' . EH_CM_Practice::RECORDING_SUBDIR;
        $matches = glob($base . '/*/' . (int) $student_id, GLOB_ONLYDIR);
        foreach ((array) $matches as $dir) {
            $files = glob($dir . '/*');
            foreach ((array) $files as $file) {
                if (is_file($file)) {
                    @unlink($file);
                }
            }
            @rmdir($dir);
        }
    }

    /* ---------------------------------------------------------------
     * Season Reset tab (admin only)
     * ------------------------------------------------------------- */

    public static function render_season_reset_tab() {
        $branches = EH_CM_Data::get_all_branches();

        ob_start();
        ?>
        <div id="eh-season-reset" class="eh-form-container">
            <h3>Clear recordings for a new season</h3>
            <p class="eh-alert eh-alert-error" style="display:block;">
                This permanently deletes recordings (and any teacher review notes on them) from the
                database <strong>and</strong> the audio files from the server. There is no undo -
                download a backup first if you want one.
            </p>

            <div class="eh-form-group">
                <label for="eh-reset-branch">Branch:</label>
                <select id="eh-reset-branch" class="eh-select">
                    <option value="0">All branches</option>
                    <?php foreach ($branches as $branch): ?>
                        <option value="<?php echo esc_attr($branch['branchId']); ?>"><?php echo esc_html($branch['branchName']); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div id="eh-reset-stats" class="eh-recordings-empty">Choose a branch to see what would be affected.</div>

            <div class="eh-form-group" id="eh-reset-confirm-group" style="display:none;">
                <label for="eh-reset-confirm">Type <code>RESET</code> to confirm:</label>
                <input type="text" id="eh-reset-confirm" class="eh-input" autocomplete="off" placeholder="RESET">
            </div>

            <div class="eh-button-container">
                <button type="button" id="eh-reset-apply-btn" class="eh-btn eh-btn-danger" disabled>Clear these recordings</button>
            </div>
            <div id="eh-reset-result"></div>
        </div>
        <?php
        return ob_get_clean();
    }

    public function ajax_reset_stats() {
        check_ajax_referer('eh_review_action', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error('You do not have permission to do this.');
        }

        $branch_id = intval($_POST['branch_id'] ?? 0);
        $student_ids = $branch_id > 0
            ? EH_CM_Data::get_student_ids_for_branch($branch_id)
            : EH_CM_Data::get_all_student_ids();

        $stats = EH_CM_Data::get_recording_reset_stats($student_ids);
        wp_send_json_success($stats);
    }

    public function ajax_reset_apply() {
        check_ajax_referer('eh_review_action', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error('You do not have permission to do this.');
        }

        $confirm = sanitize_text_field($_POST['confirm'] ?? '');
        if ($confirm !== 'RESET') {
            wp_send_json_error('Type RESET (all capitals) to confirm.');
        }

        $branch_id = intval($_POST['branch_id'] ?? 0);
        $student_ids = $branch_id > 0
            ? EH_CM_Data::get_student_ids_for_branch($branch_id)
            : EH_CM_Data::get_all_student_ids();

        if (empty($student_ids)) {
            wp_send_json_error('No students found for that branch.');
        }

        $deleted = EH_CM_Data::delete_recordings_for_students($student_ids);
        foreach ($student_ids as $student_id) {
            self::delete_all_files_for_student($student_id);
        }

        wp_send_json_success(['message' => 'Cleared ' . $deleted . ' recording(s) and their files.']);
    }
}
