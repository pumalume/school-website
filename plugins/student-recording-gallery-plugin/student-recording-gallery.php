<?php
/**
 * Plugin Name: Student Recording Gallery
 * Description: Mobile-first gallery for students to review their own audio recordings.
 * Version: 2.0.0
 * Author: Your Name
 */

defined('ABSPATH') || exit;

class Student_Recording_Gallery {

    public function __construct() {
        add_shortcode('student_recording_gallery', [$this, 'render_gallery']);
        add_action('wp_enqueue_scripts', [$this, 'enqueue_assets']);
    }

    public function enqueue_assets() {
        // Inline CSS — matches the RVP aesthetic (yellow capsules, card tiles, breadcrumbs)
        wp_add_inline_style('wp-block-library', '

            /* ==================== CONTAINER ==================== */
            #srg-container {
                max-width: 100%;
                margin: 10px auto;
                font-family: Arial, sans-serif;
                color: #333;
            }

            /* ==================== CAPSULE BREADCRUMBS ==================== */
            #srg-breadcrumb {
                display: flex;
                flex-wrap: wrap;
                align-items: center;
                gap: 4px;
                margin-bottom: 15px;
                padding: 5px;
                max-width: 100%;
            }

            .srg-crumb-capsule {
                background-color: #ffd700;
                border: 1px solid #333;
                border-radius: 10px;
                padding: 2px 6px;
                font-size: 11px;
                font-weight: bold;
                cursor: pointer;
                box-shadow: 0 1px 0px #333;
                text-transform: uppercase;
                max-width: 120px;
                overflow: hidden;
                text-overflow: ellipsis;
                white-space: nowrap;
            }

            .srg-crumb-capsule:active {
                transform: translateY(1px);
                box-shadow: none;
            }

            .srg-breadcrumb-icon {
                font-weight: bold;
                color: #666;
                font-size: 14px;
                margin: 0 4px;
            }

            /* ==================== CHAPTER GRID ==================== */
            .srg-chapter-grid {
                display: grid;
                grid-template-columns: repeat(auto-fill, minmax(100px, max-content));
                gap: 8px;
                margin-bottom: 20px;
            }

            .srg-chapter-tile {
                background-color: #ffd700;
                border: 2px solid #333;
                border-radius: 20px;
                padding: 6px 14px;
                font-size: 13px;
                font-weight: bold;
                display: inline-flex;
                align-items: center;
                justify-content: center;
                white-space: nowrap;
                cursor: pointer;
                box-shadow: 0 2px 0px #333;
            }

            .srg-chapter-tile:active {
                transform: translateY(2px);
                box-shadow: none;
            }

            /* ==================== RECORDING CARDS ==================== */
            /*
             * Each card is a horizontal row: [thumbnail] [label + audio player]
             * Matches the RVP sentence-card layout used in the teacher dashboard.
             */
            .srg-recording-card {
                display: flex;
                align-items: center;
                gap: 10px;
                border: 2px solid #ddd;
                border-radius: 8px;
                padding: 6px 8px;
                margin-bottom: 10px;
                background: #fff;
            }

            .srg-thumbnail {
                max-height: 80px;
                width: auto;
                object-fit: contain;
                border-radius: 4px;
                border: 1px solid #ccc;
                background: #f5f5f5;
                flex-shrink: 0;
            }

            .srg-thumbnail-placeholder {
                width: 60px;
                height: 60px;
                background: #f0f0f0;
                border: 1px solid #ccc;
                border-radius: 4px;
                flex-shrink: 0;
                display: flex;
                align-items: center;
                justify-content: center;
                font-size: 22px;
            }

            .srg-audio-wrap {
                flex-grow: 1;
                min-width: 0;
            }

            .srg-media-label {
                margin: 0 0 4px 0;
                font-size: 12px;
                font-weight: bold;
                color: #555;
                white-space: nowrap;
                overflow: hidden;
                text-overflow: ellipsis;
            }

            .srg-audio-wrap audio {
                width: 100%;
                height: 28px;
                display: block;
            }

            /* ==================== EMPTY / ERROR STATES ==================== */
            .srg-no-data {
                text-align: center;
                padding: 30px;
                color: #999;
                font-style: italic;
            }

            .srg-error {
                background: #f8d7da;
                color: #721c24;
                padding: 12px;
                border-radius: 6px;
                border: 1px solid #f5c6cb;
            }

            /* ==================== HEADING ==================== */
            .srg-section-heading {
                font-family: Arial, sans-serif;
                font-size: 15px;
                font-weight: bold;
                text-transform: uppercase;
                letter-spacing: 0.05em;
                color: #333;
                margin: 0 0 12px 0;
                padding-bottom: 6px;
                border-bottom: 2px solid #ffd700;
            }
        ');

        // Inline JS — same navigation pattern as rvp-script.js
        wp_add_inline_script('jquery', '
jQuery(document).ready(function($) {

    var $container = $("#srg-container");
    var $breadcrumb = $("#srg-breadcrumb");
    var $main      = $("#srg-main");

    // srg_data is localised from PHP (chapters list)
    var chapters = (typeof srg_data !== "undefined") ? srg_data.chapters : [];

    var currentPath = []; // [{level:"chapters"}, {level:"recordings", chapter_id:X}]

    /* ========== RENDER ROUTER ========== */
    function renderView() {
        $main.empty();
        updateBreadcrumb();

        if (currentPath.length === 0) {
            renderChapterGrid();
        } else {
            renderRecordings(currentPath[0].chapter_id);
        }
    }

    /* ========== BREADCRUMB ========== */
    function updateBreadcrumb() {
        var html = "<div class=\"srg-crumb-capsule srg-nav\" data-level=\"0\" title=\"My Recordings\">My Recordings</div>";
        if (currentPath.length > 0) {
            html += " <span class=\"srg-breadcrumb-icon\">\u00bb</span> ";
            html += "<div class=\"srg-crumb-capsule srg-nav\" data-level=\"1\" title=\"Chapter " + currentPath[0].chapter_id + "\">Ch. " + currentPath[0].chapter_id + "</div>";
        }
        $breadcrumb.html(html);
    }

    /* ========== CHAPTER GRID ========== */
    function renderChapterGrid() {
        if (!chapters || chapters.length === 0) {
            $main.html("<div class=\"srg-no-data\">You haven\'t made any recordings yet. Keep practicing!</div>");
            return;
        }

        var html = "<p class=\"srg-section-heading\">My Practice Sessions</p><div class=\"srg-chapter-grid\">";
        chapters.forEach(function(ch) {
            html += "<div class=\"srg-chapter-tile srg-select-chapter\" data-chapter=\"" + ch + "\" title=\"Chapter " + ch + "\">Chapter " + ch + "</div>";
        });
        html += "</div>";
        $main.html(html);
    }

    /* ========== RECORDINGS LIST ========== */
    function renderRecordings(chapterId) {
        $main.html("<div class=\"srg-no-data\">Loading...</div>");

        $.post(
            (typeof srg_data !== "undefined" ? srg_data.ajax_url : ""),
            {
                action: "srg_get_recordings",
                nonce:  (typeof srg_data !== "undefined" ? srg_data.nonce : ""),
                chapter_id: chapterId
            },
            function(res) {
                $main.empty();
                if (!res.success || !res.data || res.data.length === 0) {
                    $main.html("<div class=\"srg-no-data\">No recordings found for this chapter.</div>");
                    return;
                }

                $main.append("<p class=\"srg-section-heading\">Chapter " + chapterId + " &mdash; Review</p>");

                res.data.forEach(function(rec) {
                    var thumb = rec.png_url
                        ? "<img src=\"" + rec.png_url + "\" class=\"srg-thumbnail\" onerror=\"this.style.display=\'none\'\">"
                        : "<div class=\"srg-thumbnail-placeholder\">\uD83C\uDFB5</div>";

                    $main.append(
                        "<div class=\"srg-recording-card\">" +
                            thumb +
                            "<div class=\"srg-audio-wrap\">" +
                                "<p class=\"srg-media-label\">" + rec.media_string + "</p>" +
                                "<audio controls controlsList=\"nodownload\" preload=\"none\">" +
                                    "<source src=\"" + rec.audio_url + "\" type=\"audio/mpeg\">" +
                                "</audio>" +
                            "</div>" +
                        "</div>"
                    );
                });
            }
        ).fail(function() {
            $main.html("<div class=\"srg-error\">Could not load recordings. Please try again.</div>");
        });
    }

    /* ========== CLICK: select chapter ========== */
    $main.on("click", ".srg-select-chapter", function() {
        var chId = $(this).data("chapter");
        currentPath = [{ chapter_id: chId }];
        renderView();
    });

    /* ========== CLICK: breadcrumb nav ========== */
    $breadcrumb.on("click", ".srg-nav", function() {
        var level = parseInt($(this).data("level"), 10);
        currentPath = currentPath.slice(0, level);
        renderView();
    });

    /* ========== BOOT ========== */
    renderView();
});
        ');
    }

    /* ------------------------------------------------------------------
     * Shortcode — renders the shell; JS fills in the content
     * ------------------------------------------------------------------ */
    public function render_gallery() {
        if (!is_user_logged_in()) {
            return '<div class="srg-error">Please log in to view your recordings.</div>';
        }

        global $wpdb;
        $student_id = get_current_user_id();

        // Fetch distinct chapters that have recordings for this student
        $wpdb->hide_errors();
        $chapters = $wpdb->get_col($wpdb->prepare("
            SELECT DISTINCT chapter_id
            FROM ie_arp_audio_recordings
            WHERE student_id = %d
              AND audio_url IS NOT NULL
              AND audio_url <> ''
            ORDER BY chapter_id ASC
        ", $student_id));

        if ($wpdb->last_error) {
            error_log('SRG DB error (chapters): ' . $wpdb->last_error);
            return '<div class="srg-error">Could not load your recordings. Please contact your administrator.</div>';
        }

        // Pass data to JS via wp_localize_script equivalent (inline)
        $ajax_url = admin_url('admin-ajax.php');
        $nonce    = wp_create_nonce('srg_nonce');

        ob_start();
        ?>
        <script>
            var srg_data = <?php echo wp_json_encode([
                'chapters' => array_map('intval', $chapters),
                'ajax_url' => $ajax_url,
                'nonce'    => $nonce,
            ]); ?>;
        </script>

        <div id="srg-container">
            <div id="srg-breadcrumb"></div>
            <div id="srg-main"></div>
        </div>
        <?php
        return ob_get_clean();
    }

    /* ------------------------------------------------------------------
     * AJAX — returns recordings for a chapter (logged-in student only)
     * ------------------------------------------------------------------ */
    public function ajax_get_recordings() {
        // Verify nonce
        if (!isset($_POST['nonce']) || !wp_verify_nonce($_POST['nonce'], 'srg_nonce')) {
            wp_send_json_error(['message' => 'Invalid nonce']);
        }

        if (!is_user_logged_in()) {
            wp_send_json_error(['message' => 'Not logged in']);
        }

        $student_id = get_current_user_id();
        $chapter_id = intval($_POST['chapter_id'] ?? 0);

        if (!$chapter_id) {
            wp_send_json_error(['message' => 'Missing chapter_id']);
        }

        global $wpdb;
        $wpdb->hide_errors();

        $recordings = $wpdb->get_results($wpdb->prepare("
            SELECT
                a.media_string,
                a.audio_url,
                i.media_url AS png_url
            FROM ie_arp_audio_recordings a
            LEFT JOIN ie_chapter_images i
                ON  a.chapter_id   = i.chapter_number
                AND a.media_string = i.media_string
            WHERE a.student_id = %d
              AND a.chapter_id = %d
              AND a.audio_url IS NOT NULL
              AND a.audio_url <> ''
            ORDER BY a.media_string ASC
        ", $student_id, $chapter_id));

        if ($wpdb->last_error) {
            error_log('SRG DB error (recordings): ' . $wpdb->last_error);
            wp_send_json_error(['message' => 'Database error']);
        }

        wp_send_json_success($recordings);
    }
}

// Boot
$srg = new Student_Recording_Gallery();

// Register AJAX hooks (must be outside the class instantiation to fire correctly)
add_action('wp_ajax_srg_get_recordings', [$srg, 'ajax_get_recordings']);
// Non-logged-in users should not see recordings, but hook is required by WP
add_action('wp_ajax_nopriv_srg_get_recordings', function() {
    wp_send_json_error(['message' => 'Please log in']);
});