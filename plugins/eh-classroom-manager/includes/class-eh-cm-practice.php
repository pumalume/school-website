<?php
defined('ABSPATH') || exit;

/**
 * Student-facing practice/recording: look at a picture, record yourself
 * saying it, upload it. Rendered as the "Practice" and "My Recordings"
 * tabs inside [eh_student_dashboard] (see class-eh-cm-student-dashboard.php)
 * - this class owns the markup/AJAX for both tabs, the dashboard just
 * embeds them, the same way the teacher portal embeds EH_CM_Attendance's
 * widget rather than duplicating it.
 *
 * Replaces three previously separate, unrelated plugins (My Audio Recorder
 * Plugin, Student Recording Gallery) that shared two database tables but no
 * code and no consistent chapter identifier (see FILE STORAGE below and
 * EH_CM_Data's "Practice recordings" section for the bug that caused).
 *
 * ACCESS MODEL
 * ------------
 * Same as the rest of the student dashboard: every lookup is keyed off
 * get_current_user_id() -> EH_CM_Data::get_student_by_user_id(), never off
 * a client-supplied student id, so there is nothing for a student to
 * tamper with to record as, or see the recordings of, someone else. No
 * wp_ajax_nopriv_ hooks anywhere in this file - recording requires being a
 * real logged-in student, full stop.
 *
 * FILE STORAGE
 * ------------
 * Recordings are saved to
 *   wp-content/uploads/arp-audio-recordings/{chapter, 2-digit}/{studentId}/{media_string}.{ext}
 * - the exact same path convention the plugin this replaces used, kept
 * unchanged on purpose so every recording already on disk stays valid and
 * reachable (nothing needs to move). recording_dir() below is the one
 * place that convention is defined; the admin-only season reset tool
 * (class-eh-cm-recordings-review.php) reuses it rather than re-deriving
 * its own copy of the path. Unlike the old plugin, re-recording the same
 * picture overwrites that file in place (wp_handle_upload's 'overwrite'
 * option) instead of piling up a new timestamped file every take.
 */
class EH_CM_Practice {

    const RECORDING_SUBDIR = 'arp-audio-recordings';

    public function __construct() {
        add_action('wp_ajax_eh_practice_get_unrecorded', [$this, 'ajax_get_unrecorded']);
        add_action('wp_ajax_eh_practice_upload_recording', [$this, 'ajax_upload_recording']);
        add_action('wp_ajax_eh_practice_get_my_recordings', [$this, 'ajax_get_my_recordings']);
    }

    public function allow_recording_mime_types($mimes) {
        $mimes['mp4']  = 'audio/mp4';
        $mimes['m4a']  = 'audio/mp4';
        $mimes['webm'] = 'audio/webm';
        return $mimes;
    }

    public static function enqueue_assets() {
        wp_enqueue_style('eh-cm-shared');
        wp_enqueue_style('eh-cm-brand');
        wp_enqueue_style('eh-cm-practice', EH_CM_URL . 'css/eh-cm-practice.css', ['eh-cm-brand'], EH_CM_VERSION);
        wp_enqueue_script('eh-cm-practice', EH_CM_URL . 'js/eh-cm-practice.js', [], EH_CM_VERSION, true);
        wp_localize_script('eh-cm-practice', 'ehPracticeAjax', [
            'ajax_url' => admin_url('admin-ajax.php'),
            'nonce'    => wp_create_nonce('eh_practice_action'),
        ]);
    }

    /** The path a recording lives at (or would live at) on disk. */
    public static function recording_dir($chapter_number, $student_id) {
        $upload_dir = wp_upload_dir();
        $formatted_chapter = str_pad((int) $chapter_number, 2, '0', STR_PAD_LEFT);
        return $upload_dir['basedir'] . '/' . self::RECORDING_SUBDIR . '/' . $formatted_chapter . '/' . (int) $student_id;
    }

    /* ---------------------------------------------------------------
     * Practice tab (record)
     * ------------------------------------------------------------- */

    public static function render_practice_tab($student) {
        $chapters = EH_CM_Data::get_available_chapter_numbers();

        ob_start();
        ?>
        <div class="eh-practice-container" id="eh-practice-container">
            <?php if (empty($chapters)): ?>
                <p class="eh-student-dash-empty">No practice chapters are available yet - check back soon.</p>
            <?php else: ?>
                <div class="eh-practice-section eh-practice-chapter-select">
                    <label for="eh-practice-chapter">Choose a chapter:</label>
                    <select id="eh-practice-chapter">
                        <option value="">-- Choose a chapter --</option>
                        <?php foreach ($chapters as $number): ?>
                            <option value="<?php echo esc_attr($number); ?>">Chapter <?php echo esc_html($number); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="eh-practice-section eh-practice-image-container">
                    <img id="eh-practice-image" src="" alt="" />
                </div>

                <div class="eh-practice-section eh-practice-timer-container hidden">
                    <p id="eh-practice-timer-label">Time left:</p>
                    <span id="eh-practice-timer"></span>
                </div>

                <div class="eh-practice-section eh-practice-audio-player hidden">
                    <audio id="eh-practice-preview" controls></audio>
                </div>

                <div class="eh-practice-section eh-practice-button-controls">
                    <button type="button" id="eh-practice-start-btn" class="eh-btn" disabled>Start Recording</button>
                    <button type="button" id="eh-practice-stop-btn" class="eh-btn" disabled>Stop</button>
                </div>

                <div class="eh-practice-section eh-practice-upload-controls hidden">
                    <button type="button" id="eh-practice-upload-btn" class="eh-btn" disabled>Upload</button>
                    <button type="button" id="eh-practice-cancel-btn" class="eh-btn" disabled>Cancel</button>
                </div>

                <div class="eh-practice-section eh-practice-status-display">
                    <p><span id="eh-practice-status-icon"></span> <span id="eh-practice-status-msg"></span></p>
                </div>

                <input type="hidden" id="eh-practice-selected-media" value="">
            <?php endif; ?>
        </div>
        <?php
        return ob_get_clean();
    }

    /** Chapter number this student was recording (already validated to have media), pictures they haven't recorded yet. */
    public function ajax_get_unrecorded() {
        check_ajax_referer('eh_practice_action', 'nonce');
        $student = $this->require_student();

        $chapter_number = intval($_GET['chapter'] ?? 0);
        if ($chapter_number <= 0) {
            wp_send_json_error(['message' => 'No chapter selected.']);
        }

        $images = EH_CM_Data::get_unrecorded_media_for_student($student['studentId'], $chapter_number);
        $completed_count = EH_CM_Data::count_student_chapter_recordings($student['studentId'], $chapter_number);

        wp_send_json_success([
            'images'          => $images,
            'completed_count' => $completed_count,
        ]);
    }

    public function ajax_upload_recording() {
        check_ajax_referer('eh_practice_action', 'nonce');
        $student = $this->require_student();

        if (empty($_FILES['audio_data'])) {
            wp_send_json_error(['message' => 'No audio file was received.']);
        }

        $chapter_number = intval($_POST['chapter'] ?? 0);
        $media_string   = sanitize_file_name($_POST['media_string'] ?? '');

        if ($chapter_number <= 0 || $media_string === '') {
            wp_send_json_error(['message' => 'Missing chapter or picture.']);
        }

        // The picture being recorded must be a real one in this chapter -
        // the old version of this trusted whatever media_string the
        // client sent with no check, which would have let a tampered
        // request write a recording row (and a file) for a picture that
        // doesn't exist.
        if (!self::chapter_has_media($chapter_number, $media_string)) {
            wp_send_json_error(['message' => 'That picture was not found in this chapter.']);
        }

        $student_id = (int) $student['studentId'];

        $upload_filter = function ($dirs) use ($chapter_number, $student_id) {
            $dirs['subdir'] = '';
            $dirs['path']   = EH_CM_Practice::recording_dir($chapter_number, $student_id);
            $dirs['url']    = str_replace($dirs['basedir'], $dirs['baseurl'], $dirs['path']);
            return $dirs;
        };
        add_filter('upload_dir', $upload_filter);
        // Scoped to just this upload, same as upload_dir above - widening
        // the site-wide mime whitelist should only apply while this
        // specific request is in flight, not for the lifetime of the page.
        add_filter('upload_mimes', [$this, 'allow_recording_mime_types']);

        $file = $_FILES['audio_data'];
        $ext  = pathinfo($file['name'], PATHINFO_EXTENSION);
        // Deterministic filename (no timestamp) + overwrite:true below -
        // re-recording the same picture replaces the file in place rather
        // than piling up a new one per take.
        $file['name'] = sanitize_file_name($media_string . '.' . $ext);

        $upload = wp_handle_upload($file, ['test_form' => false, 'overwrite' => true]);
        remove_filter('upload_dir', $upload_filter);
        remove_filter('upload_mimes', [$this, 'allow_recording_mime_types']);

        if (empty($upload['url'])) {
            wp_send_json_error(['message' => 'Upload failed: ' . ($upload['error'] ?? 'unknown error.')]);
        }

        $saved = EH_CM_Data::save_recording($student_id, $chapter_number, $media_string, $upload['url']);
        if (!$saved) {
            wp_send_json_error(['message' => 'Your recording uploaded, but could not be saved. Please try again.']);
        }

        wp_send_json_success(['url' => $upload['url']]);
    }

    private static function chapter_has_media($chapter_number, $media_string) {
        global $wpdb;
        $images = EH_CM_Data::T_CHAPTER_IMAGES;
        $count = $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$images} WHERE chapter_number = %d AND media_string = %s",
            $chapter_number, $media_string
        ));
        return intval($count) > 0;
    }

    /* ---------------------------------------------------------------
     * My Recordings tab (review your own)
     * ------------------------------------------------------------- */

    public static function render_my_recordings_tab($student) {
        ob_start();
        ?>
        <div class="eh-practice-container" id="eh-my-recordings-container">
            <div id="eh-my-recordings-breadcrumb" class="eh-recordings-breadcrumb"></div>
            <div id="eh-my-recordings-main"></div>
        </div>
        <?php
        return ob_get_clean();
    }

    public function ajax_get_my_recordings() {
        check_ajax_referer('eh_practice_action', 'nonce');
        $student = $this->require_student();

        $chapter_number = intval($_POST['chapter'] ?? 0);

        if ($chapter_number <= 0) {
            // No chapter yet - just the list of chapters they've recorded in.
            $chapters = EH_CM_Data::get_student_recorded_chapters($student['studentId']);
            wp_send_json_success(['mode' => 'chapters', 'chapters' => $chapters]);
        }

        $recordings = EH_CM_Data::get_student_recordings_for_chapter($student['studentId'], $chapter_number);
        $review     = EH_CM_Data::get_student_chapter_review($student['studentId'], $chapter_number);
        wp_send_json_success(['mode' => 'recordings', 'recordings' => $recordings, 'review' => $review]);
    }

    /**
     * Every AJAX handler in this class calls this first. Dies (via
     * wp_send_json_error, which exits) unless the current WP user is both
     * logged in and has a real ehStudents row - a teacher/admin account
     * browsing while logged in should not be treated as "some student"
     * just because it's a valid WP user id.
     */
    private function require_student() {
        if (!is_user_logged_in()) {
            wp_send_json_error(['message' => 'Please log in.']);
        }
        $student = EH_CM_Data::get_student_by_user_id(get_current_user_id());
        if (empty($student)) {
            wp_send_json_error(['message' => 'No student record was found for this account.']);
        }
        return $student;
    }
}
