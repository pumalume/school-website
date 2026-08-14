<?php
defined('ABSPATH') || exit;

// Fetch all unrecorded images for a chapter
function arp_get_unrecorded_images() {
    global $wpdb;

    $chapter = sanitize_text_field($_GET['chapter'] ?? '');
    $student_id = get_current_user_id();

    if (!$chapter) {
        wp_send_json_error(['message' => 'Bölüm seçilmedi.']);
    }

    $media_table = 'ie_chapter_images';
    $audio_table = 'ie_arp_audio_recordings';

    // Get unrecorded images
    $query = $wpdb->prepare(
        "
        SELECT m.media_string, m.media_url
        FROM $media_table m
        LEFT JOIN $audio_table a
            ON a.media_string = m.media_string
            AND a.student_id = %d
            AND a.chapter_id = %s
        WHERE m.chapter_id = %s
        AND a.id IS NULL
        ",
        $student_id,
        $chapter,
        $chapter
    );

    $images = $wpdb->get_results($query);

    // Get count of already completed recordings
    $completed_query = $wpdb->prepare(
        "
        SELECT COUNT(*)
        FROM $audio_table
        WHERE student_id = %d
        AND chapter_id = %s
        ",
        $student_id,
        $chapter
    );
    $completed_count = (int) $wpdb->get_var($completed_query);

    if (empty($images)) {
        wp_send_json_error([
            'message'         => 'Bu bölümdeki tüm görseller zaten kaydedildi.',
            'completed_count' => $completed_count
        ]);
    }

    error_log('ARP AJAX RESPONSE: ' . print_r([
        'images'          => $images,
        'completed_count' => $completed_count
    ], true));

    wp_send_json_success([
        'images'          => $images,
        'completed_count' => $completed_count
    ]);
}


// Handle audio file upload AND log it to the database
function arp_handle_audio_upload() {
    global $wpdb;

    // 1. Validate file
    if (empty($_FILES['audio_data'])) {
        wp_send_json_error(['message' => 'Ses dosyası bulunamadı.']);
    }

    // 2. Get current user
    $student_id = get_current_user_id();
    if (!$student_id) {
        wp_send_json_error(['message' => 'Kullanıcı girişi yapılmamış.']);
    }

    error_log("ARP HANDLER STUDENT " . $student_id . " student");

    // 3. Normalize chapter ID (e.g. "chapter03" → 3)
    $chapter_raw = $_POST['chapter'] ?? '';
    $chapter = (int) preg_replace('/\D+/', '', $chapter_raw);

    error_log("ARP HANDLER chapter raw: " . $chapter_raw);
    error_log("ARP HANDLER chapter INT: " . $chapter);

    if ($chapter < 1) {
        wp_send_json_error(['message' => 'Geçersiz bölüm.']);
    }

    // 4. Normalize media string
    $media_string = sanitize_text_field($_POST['image_name'] ?? 'recording');

    // 5. Register upload directory filter
    $upload_filter = function ($dirs) use ($chapter, $student_id) {
        $formatted_chapter = str_pad($chapter, 2, '0', STR_PAD_LEFT);
        error_log("ARP HANDLER formatted chapter " . $formatted_chapter);

        $custom_subdir = "/arp-audio-recordings/{$formatted_chapter}/{$student_id}";

        $dirs['subdir'] = $custom_subdir;
        $dirs['path']   = $dirs['basedir'] . $custom_subdir;
        $dirs['url']    = $dirs['baseurl'] . $custom_subdir;

        return $dirs;
    };

    add_filter('upload_dir', $upload_filter);

    // 6. Prepare file
    $file       = $_FILES['audio_data'];
    $ext        = pathinfo($file['name'], PATHINFO_EXTENSION);
    $file['name'] = sanitize_file_name($media_string . '.' . $ext);

    // 7. Handle upload
    $upload = wp_handle_upload($file, ['test_form' => false]);

    error_log('ARP UPLOAD DEBUG: ' . print_r($upload, true));

    // 8. Remove upload filter immediately
    remove_filter('upload_dir', $upload_filter);

    if (empty($upload['url'])) {
        wp_send_json_error([
            'message' => 'Yükleme başarısız.',
            'error'   => $upload['error'] ?? 'Bilinmeyen hata.'
        ]);
    }

    // 9. Insert database record
    $table_name = 'ie_arp_audio_recordings';

    $data = [
        'student_id'   => $student_id,
        'chapter_id'   => $chapter,
        'media_string' => $media_string,
        'audio_url'    => $upload['url'],
        'timestamp'    => current_time('mysql'),
    ];

    $format = ['%d', '%d', '%s', '%s', '%s'];

    $wpdb->insert($table_name, $data, $format);

    if ($wpdb->last_error) {
        error_log('ARP audio insert failed: ' . $wpdb->last_error);
        wp_send_json_error(['message' => 'Veritabanı hatası.']);
    }

    // 10. Success
    wp_send_json_success([
        'url'        => $upload['url'],
        'chapter_id' => $chapter
    ]);
}