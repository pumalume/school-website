<?php
/**
 * Plugin Name: Student Profile Plugin
 * Description: Displays student attendance and homework summary for logged-in students
 * Version: 1.0.0
 * Author: Your Name
 * License: GPL-2.0+
 */

defined('ABSPATH') || exit;

// Define plugin paths
define('SPP_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('SPP_PLUGIN_URL', plugin_dir_url(__FILE__));

// Include class files
require_once SPP_PLUGIN_DIR . 'class-spp-shortcode.php';
require_once SPP_PLUGIN_DIR . 'class-spp-attendance.php';
require_once SPP_PLUGIN_DIR . 'class-spp-homework.php';

// Initialize shortcode
add_action('plugins_loaded', function() {
    if (class_exists('SPP_Shortcode')) {
        new SPP_Shortcode();
    }
});

// Enqueue styles
add_action('wp_enqueue_scripts', function() {

    // Add custom styles for student profile
    wp_add_inline_style('spp-css', '
        .spp-profile-header {
            background: #f8f9fa;
            padding: 20px;
            border-radius: 5px;
            margin-bottom: 30px;
            border-left: 4px solid #007bff;
        }
        
        .spp-profile-header h2 {
            margin: 0 0 5px 0;
            color: #333;
        }
        
        .spp-profile-header .spp-group-name {
            color: #666;
            font-size: 14px;
        }
        
        .spp-section {
            background: white;
            padding: 20px;
            margin-bottom: 20px;
            border: 1px solid #dee2e6;
            border-radius: 5px;
        }
        
        .spp-section h3 {
            margin-top: 0;
            color: #333;
            border-bottom: 2px solid #007bff;
            padding-bottom: 10px;
        }
        
        .spp-stats {
            background: #e7f3ff;
            padding: 15px;
            border-radius: 5px;
            margin: 15px 0;
            font-size: 16px;
            font-weight: 500;
        }
        
        .spp-chapter-list {
            margin-top: 20px;
        }
        
        .spp-chapter-item {
            padding: 15px;
            border: 1px solid #dee2e6;
            border-radius: 5px;
            margin-bottom: 10px;
            background: #f8f9fa;
        }
        
        .spp-chapter-name {
            font-weight: bold;
            font-size: 16px;
            color: #333;
        }
        
        .spp-teacher-note {
            margin-top: 8px;
            padding: 10px;
            background: white;
            border-left: 3px solid #ffc107;
            font-style: italic;
            color: #555;
        }
        
        .spp-no-data {
            text-align: center;
            padding: 30px;
            color: #999;
            font-style: italic;
        }
        
        .spp-error {
            background: #f8d7da;
            color: #721c24;
            padding: 15px;
            border-radius: 5px;
            border: 1px solid #f5c6cb;
        }
        
        /* Attendance table specific styles */
        .spp-attendance-section .eh-table-wrapper {
            margin-top: 15px;
        }
        
        .spp-attendance-section .eh-table td {
            text-align: center;
            font-size: 18px;
        }
        
        .spp-attendance-section .present {
            color: #28a745;
            font-weight: bold;
        }
        
        .spp-attendance-section .absent {
            color: #dc3545;
            font-weight: bold;
        }
    ');
});