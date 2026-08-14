<?php
/**
 * Main plugin file for Recording Viewer Plugin.
 *
 * Plugin Name: Recording Viewer Plugin
 * Description: Admin-only plugin to view and manage student audio recordings by group and chapter.
 * Version: 1.0.0
 * Author: Your Name
 * License: GPL-2.0+
 */

defined('ABSPATH') || exit;

// Define plugin paths
define('RVP_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('RVP_PLUGIN_URL', plugin_dir_url(__FILE__));

// Include core classes
require_once RVP_PLUGIN_DIR . 'php/class-rvp-shortcode.php';
require_once RVP_PLUGIN_DIR . 'php/class-rvp-ajax-handler.php';

// Instantiate classes
add_action('plugins_loaded', function() {
    if (class_exists('RVP_Shortcode')) {
        new RVP_Shortcode();
    }
    if (class_exists('RVP_Ajax_Handler')) {
        new RVP_Ajax_Handler();
    }
});

// Enqueue scripts and styles
add_action('wp_enqueue_scripts', function() {
    global $post;

    // 1. Security check: Only admins
    if (!current_user_can('administrator')) {
        return;
    }

    // 2. Performance check: Only load if the shortcode [recording_viewer] is on the page
    if (isset($post->post_content) && has_shortcode($post->post_content, 'recording_viewer')) {

        // Enqueue JS
        wp_enqueue_script(
            'rvp-js',
            RVP_PLUGIN_URL . 'js/rvp-script.js',
            ['jquery'],
            '1.0.0',
            true
        );

        // This makes the data available to your rvp-script.js file
        wp_localize_script('rvp-js', 'rvp_ajax_obj', [
            'ajax_url' => admin_url('admin-ajax.php'),
            'nonce'    => wp_create_nonce('rvp_ajax_nonce')
        ]);

        // Enqueue CSS
        wp_enqueue_style(
            'rvp-css',
            RVP_PLUGIN_URL . 'css/rvp-style.css', // Ensure filename matches your .css file
            [],
            '1.0.0'
        );
    }
});