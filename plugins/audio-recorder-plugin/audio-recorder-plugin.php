<?php
/**
 * Plugin Name: My Audio Recorder Plugin
 * Description: Records and uploads audio via the browser.
 * Version: 1.2
 * Author: Spencer
 */
defined('ABSPATH') || exit;

error_log("=== ARP PLUGIN FILE LOADED AT " . date('Y-m-d H:i:s') . " ===");

// --- Setup plugin ---
function arp_setup_plugin() {

    error_log("ARP DEBUG — Starts here");

    // Shortcode to render recorder
    add_shortcode('audio_recorder', 'arp_render_audio_recorder');

    // Register AJAX handlers
    add_action('wp_ajax_arp_get_unrecorded_images', 'arp_get_unrecorded_images');
    add_action('wp_ajax_nopriv_arp_get_unrecorded_images', 'arp_get_unrecorded_images');

    add_action('wp_ajax_arp_upload_audio', 'arp_handle_audio_upload');
    add_action('wp_ajax_nopriv_arp_upload_audio', 'arp_handle_audio_upload');

    add_action('wp_enqueue_scripts', 'arp_enqueue_scripts');
}

add_action('init', 'arp_setup_plugin');


// --- Allow audio MIME types ---
add_filter('upload_mimes', function($mimes) {
    $mimes['mp4']  = 'audio/mp4';
    $mimes['m4a']  = 'audio/mp4';
    $mimes['webm'] = 'audio/webm';
    return $mimes;
});


// --- Enqueue JS and CSS ---
function arp_enqueue_scripts() {

    error_log("engque scripts");
    $post = get_post();
    if (!$post || $post->post_name !== 'audio-recorder') {
        error_log("ARP DEBUG — Not the recorder page, skipping enqueue.");
        return;
    }

    // Enqueue JS
    wp_enqueue_script(
        'arp-recorder-js',
        plugin_dir_url(__FILE__) . 'js/recorder.js',
        array(),
        '1.2',
        true
    );
    error_log("ARP DEBUG — Enqueued JS: " . plugin_dir_url(__FILE__) . "js/recorder.js");

    // Pass AJAX URL and user ID to JS
    wp_localize_script('arp-recorder-js', 'arp_vars', array(
        'ajax_url' => admin_url('admin-ajax.php'),
        'user_id'  => get_current_user_id(),
    ));
    error_log("ARP DEBUG — Localized JS variables: " . json_encode(array(
        'ajax_url' => admin_url('admin-ajax.php'),
        'user_id'  => get_current_user_id()
    )));

    // Enqueue CSS
    wp_enqueue_style(
        'arp-recorder-css',
        plugin_dir_url(__FILE__) . 'css/style.css'
    );
    error_log("ARP DEBUG — Enqueued CSS: " . plugin_dir_url(__FILE__) . "css/style.css");
}


// --- Render recorder HTML ---
function arp_render_audio_recorder() {
    if (!is_user_logged_in()) {
        return '<p>Ses kaydediciyi kullanmak için giriş yapmalısınız.</p>';
    }

    ob_start();

    $upload_base = wp_upload_dir();
    $chapter_dir = $upload_base['basedir'] . '/ie-chapter-media/ie-chapter-images/';
    $chapters = array_filter(glob($chapter_dir . '*'), 'is_dir');
    ?>
    <div class="eh-recorder-container arp-recorder-container">
        <div class="arp-section arp-chapter-select">
            <label for="arp-chapter-select" style="font-weight: bold;">Bölüm Seç:</label>
            <select id="arp-chapter-select">
                <option value="">-- Bir Bölüm Seçin --</option>
                <?php
                foreach ($chapters as $chapter) {
                    $folder_name = basename($chapter);
                    echo "<option value=\"" . esc_attr($folder_name) . "\">" . esc_html($folder_name) . "</option>";
                }
                ?>
            </select>
        </div>

        <div class="arp-section arp-image-container">
            <img id="arp-random-image" src="" alt="" />
        </div>

        <div class="arp-section arp-timer-container hidden">
            <p>Kalan Süre:</p>
            <span id="arp-timer-display"></span>
        </div>

        <div class="arp-section arp-audio-player hidden">
            <audio id="arp-audio-preview" controls></audio>
        </div>

        <div class="arp-section arp-button-controls">
            <button id="arp-start-btn" class="eh-btn" disabled>Start</button>
            <button id="arp-stop-btn" class="eh-btn" disabled>Stop</button>
        </div>

        <div class="arp-section arp-upload-controls hidden">
            <button id="arp-upload-btn" class="eh-btn" disabled>Upload</button>
            <button id="arp-cancel-btn" class="eh-btn" disabled>Cancel</button>
        </div>

        <div class="arp-section arp-status-display">
            <p><span id="arp-status-icon"></span> <span id="arp-status-msg"></span></p>
        </div>

        <input type="hidden" id="arp-selected-image" value="">
    </div>
    <?php

    return ob_get_clean();
}


// Include AJAX handlers
require_once plugin_dir_path(__FILE__) . 'php/handlers.php';