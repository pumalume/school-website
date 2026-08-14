<?php
defined('ABSPATH') || exit;

if (!class_exists('RVP_Ajax_Handler')) {
    class RVP_Ajax_Handler {

        public function __construct() {
            // Get students by group and chapter
            add_action('wp_ajax_rvp_get_students_by_group_chapter', [$this, 'get_students_by_group_chapter']);
            
            // Get chapter sentences (recordings)
            add_action('wp_ajax_rvp_get_chapter_sentences', [$this, 'get_chapter_sentences']);
            
            // Delete audio file
            add_action('wp_ajax_rvp_delete_audio_file', [$this, 'delete_audio_file']);
            
            // Save completion status
            add_action('wp_ajax_rvp_save_completion_status', [$this, 'save_completion_status']);
            
            // Bulk delete chapter for all students in group
            add_action('wp_ajax_rvp_bulk_delete_chapter', [$this, 'bulk_delete_chapter']);
            
            // Delete all recordings for a student in a chapter
            add_action('wp_ajax_rvp_delete_student_chapter', [$this, 'delete_student_chapter']);
        }

        private function verify_nonce() {
            if (!isset($_POST['nonce']) || !wp_verify_nonce($_POST['nonce'], 'rvp_ajax_nonce')) {
                wp_send_json_error(['message' => 'Invalid nonce']);
                exit;
            }
        }

        private function verify_admin() {
            if (!current_user_can('administrator')) {
                wp_send_json_error(['message' => 'Unauthorized']);
                exit;
            }
        }

        public function get_students_by_group_chapter() {
            $this->verify_nonce();
            $this->verify_admin();

            $group_id = intval($_POST['group_id'] ?? 0);
            $chapter_id = intval($_POST['chapter_id'] ?? 0);

            if (!$group_id || !$chapter_id) {
                wp_send_json_error(['message' => 'Missing groupId or chapterId']);
            }

            global $wpdb;

            $students = $wpdb->get_results($wpdb->prepare("
                SELECT 
                    s.studentId, 
                    s.firstName, 
                    s.lastName,
                    COUNT(a.media_string) as recordingCount,
                    COALESCE(c.completion_status, 'incomplete') as completion_status
                FROM ehStudents s
                INNER JOIN ehStudentsGroup sg ON s.studentId = sg.studentId
                INNER JOIN ie_arp_audio_recordings a ON s.studentId = a.student_id
                LEFT JOIN ie_student_chapter_completion c 
                    ON s.studentId = c.student_id 
                    AND a.chapter_id = c.chapter_id 
                    AND sg.groupId = c.group_id
                WHERE sg.groupId = %d 
                  AND a.chapter_id = %d
                  AND a.audio_url IS NOT NULL
                  AND a.audio_url <> ''
                GROUP BY s.studentId, s.firstName, s.lastName, c.completion_status
                HAVING recordingCount > 0
                ORDER BY s.firstName ASC
            ", $group_id, $chapter_id));

            wp_send_json_success(['students' => $students]);
        }

        public function get_chapter_sentences() {
            $this->verify_nonce();
            $this->verify_admin();
            
            $student_id = intval($_POST['student_id'] ?? 0);
            $chapter_id = intval($_POST['chapter_id'] ?? 0);
            
            if (!$student_id || !$chapter_id) {
                wp_send_json_error(['message' => 'Missing studentId or chapterId']);
            }
            
            global $wpdb;
        
            $query = $wpdb->prepare("
                SELECT 
                    a.media_string,
                    a.audio_url,
                    m.media_url AS png_url
                FROM ie_arp_audio_recordings a
                INNER JOIN ie_chapter_images m
                    ON a.chapter_id = m.chapter_number
                    AND a.media_string = m.media_string
                WHERE a.student_id = %d
                  AND a.chapter_id = %d 
                  AND a.audio_url IS NOT NULL
                  AND a.audio_url <> ''
                ORDER BY a.media_string ASC
            ", $student_id, $chapter_id);
        
            $results = $wpdb->get_results($query);
            
            $group_id = intval($_POST['group_id'] ?? 0);
            if (!$group_id) {
                $group_id = $wpdb->get_var($wpdb->prepare("SELECT groupId FROM ehStudentsGroup WHERE studentId = %d LIMIT 1", $student_id));
            }
            
            $completion_data = $wpdb->get_row($wpdb->prepare("
                SELECT 
                    c.completion_status,
                    c.teacher_notes,
                    c.reviewed_date,
                    u.display_name as reviewed_by_name
                FROM ie_student_chapter_completion c
                LEFT JOIN {$wpdb->users} u ON c.reviewed_by = u.ID
                WHERE c.student_id = %d 
                  AND c.chapter_id = %d
                  AND c.group_id = %d
            ", $student_id, $chapter_id, $group_id), ARRAY_A);
            
            if (!$completion_data) {
                $completion_data = [
                    'completion_status' => 'incomplete',
                    'teacher_notes' => '',
                    'reviewed_date' => null,
                    'reviewed_by_name' => null
                ];
            }
        
            wp_send_json_success([
                'sentences' => $results,
                'completion_data' => $completion_data
            ]);
        }

        public function save_completion_status() {
            $this->verify_nonce();
            $this->verify_admin();
            
            $student_id = intval($_POST['student_id'] ?? 0);
            $chapter_id = intval($_POST['chapter_id'] ?? 0);
            $group_id = intval($_POST['group_id'] ?? 0);
            $completion_status = sanitize_text_field($_POST['completion_status'] ?? 'incomplete');
            $teacher_notes = sanitize_textarea_field($_POST['teacher_notes'] ?? '');
            
            if (!$student_id || !$chapter_id || !$group_id) {
                wp_send_json_error(['message' => 'Missing required parameters']);
            }
            
            // Validate completion_status against allowed enum values
            $allowed_statuses = ['incomplete', 'completed', 'needs_revision'];
            if (!in_array($completion_status, $allowed_statuses)) {
                wp_send_json_error(['message' => 'Invalid completion status']);
            }
            
            global $wpdb;
            $table = 'ie_student_chapter_completion'; // FIXED: Direct table name
            $current_user_id = get_current_user_id();
            
            $exists = $wpdb->get_var($wpdb->prepare("SELECT id FROM {$table} WHERE student_id = %d AND chapter_id = %d AND group_id = %d", $student_id, $chapter_id, $group_id));
            
            $data = [
                'completion_status' => $completion_status,
                'teacher_notes' => $teacher_notes,
                'reviewed_by' => $current_user_id,
                'reviewed_date' => current_time('mysql')
            ];

            if ($exists) {
                $result = $wpdb->update($table, $data, ['id' => $exists]);
            } else {
                $data['student_id'] = $student_id;
                $data['chapter_id'] = $chapter_id;
                $data['group_id'] = $group_id;
                $result = $wpdb->insert($table, $data);
            }
            
            // Check for database errors
            if ($result === false) {
                error_log('RVP Save Error: ' . $wpdb->last_error);
                wp_send_json_error(['message' => 'Database error: ' . $wpdb->last_error]);
            }
            
            wp_send_json_success(['message' => 'Completion status saved successfully']);
        }

        public function bulk_delete_chapter() {
            $this->verify_nonce();
            $this->verify_admin();
            
            $group_id = intval($_POST['group_id'] ?? 0);
            $chapter_id = intval($_POST['chapter_id'] ?? 0);
            
            if (!$group_id || !$chapter_id) {
                wp_send_json_error(['message' => 'Missing required parameters']);
            }
            
            global $wpdb;
            $table = 'ie_arp_audio_recordings';
            
            $students = $wpdb->get_col($wpdb->prepare("
                SELECT DISTINCT s.studentId
                FROM ehStudents s
                INNER JOIN ehStudentsGroup sg ON s.studentId = sg.studentId
                WHERE sg.groupId = %d
            ", $group_id));
            
            if (empty($students)) {
                wp_send_json_error(['message' => 'No students found in this group']);
            }
            
            $files_deleted = 0;
            $upload_dir = wp_upload_dir();
            $formatted_chapter = str_pad($chapter_id, 2, '0', STR_PAD_LEFT);
            
            foreach ($students as $student_id) {
                $student_dir = $upload_dir['basedir'] . '/arp-audio-recordings/' . $formatted_chapter . '/' . $student_id;
                
                if (is_dir($student_dir)) {
                    $files = glob($student_dir . '/*.{webm,mp4,mp3,wav}', GLOB_BRACE);
                    foreach ($files as $file) {
                        if (unlink($file)) $files_deleted++;
                    }
                    @rmdir($student_dir);
                }
            }
            
            $student_placeholders = implode(',', array_fill(0, count($students), '%d'));
            $query = $wpdb->prepare("DELETE FROM {$table} WHERE chapter_id = %d AND student_id IN ($student_placeholders)", array_merge([$chapter_id], $students));
            $db_rows_deleted = $wpdb->query($query);
            
            wp_send_json_success([
                'message' => 'Chapter recordings deleted successfully',
                'files_deleted' => $files_deleted,
                'db_rows_deleted' => $db_rows_deleted
            ]);
        }

        public function delete_student_chapter() {
            $this->verify_nonce();
            $this->verify_admin();
            
            $student_id = intval($_POST['student_id'] ?? 0);
            $chapter_id = intval($_POST['chapter_id'] ?? 0);
            
            if (!$student_id || !$chapter_id) {
                wp_send_json_error(['message' => 'Missing required parameters']);
            }
            
            global $wpdb;
            $table = 'ie_arp_audio_recordings';
            
            $files_deleted = 0;
            $upload_dir = wp_upload_dir();
            $formatted_chapter = str_pad($chapter_id, 2, '0', STR_PAD_LEFT);
            $student_dir = $upload_dir['basedir'] . '/arp-audio-recordings/' . $formatted_chapter . '/' . $student_id;
            
            if (is_dir($student_dir)) {
                $files = glob($student_dir . '/*.{webm,mp4,mp3,wav}', GLOB_BRACE);
                foreach ($files as $file) {
                    if (unlink($file)) $files_deleted++;
                }
                @rmdir($student_dir);
            }
            
            $db_rows_deleted = $wpdb->delete($table, ['student_id' => $student_id, 'chapter_id' => $chapter_id], ['%d', '%d']);
            
            wp_send_json_success(['message' => 'Student chapter deleted', 'files_deleted' => $files_deleted]);
        }

        public function delete_audio_file() {
            $this->verify_nonce();
            $this->verify_admin();
        
            $student_id  = intval($_POST['student_id'] ?? 0);
            $chapter_id  = intval($_POST['chapter_id'] ?? 0);
            $media_string = sanitize_text_field($_POST['media_string'] ?? '');
        
            if (!$student_id || !$chapter_id || !$media_string) {
                wp_send_json_error(['message' => 'Missing required parameters']);
            }
        
            global $wpdb;
            $table = 'ie_arp_audio_recordings';
        
            // 1. Delete DB record first
            $deleted = $wpdb->delete($table, [
                'student_id'  => $student_id,
                'chapter_id'  => $chapter_id,
                'media_string' => $media_string
            ], ['%d', '%d', '%s']);
        
            // 2. Find and delete physical files (any extension)
            $upload_dir = wp_upload_dir();
            $formatted_chapter = str_pad($chapter_id, 2, '0', STR_PAD_LEFT);
            $base_folder = $upload_dir['basedir'] . '/arp-audio-recordings/' . $formatted_chapter . '/' . $student_id . '/';
            
            $files = glob($base_folder . $media_string . '.*');
        
            if ($files) {
                foreach ($files as $file_path) {
                    $expected_base = realpath($upload_dir['basedir'] . '/arp-audio-recordings/');
                    if (strpos(realpath($file_path), $expected_base) === 0) {
                        if (file_exists($file_path)) {
                            unlink($file_path);
                        }
                    }
                }
            }
        
            wp_send_json_success(['message' => 'Audio file and DB row deleted successfully']);
        }
    }
}