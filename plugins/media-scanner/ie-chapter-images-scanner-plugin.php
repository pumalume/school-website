<?php
/**
 * Plugin Name: IE Chapter Media Scanner
 * Description: Scans uploads/ie-chapter-media folder structure and creates database records for all image and audio files found.
 * Version: 2.0.0
 * Author: Your Name
 */

defined('ABSPATH') || exit;

class IE_Chapter_Media_Scanner {

    private $images_table;
    private $audio_table;
    private $base_path;
    private $base_url;

    public function __construct() {
        global $wpdb;
        $this->images_table = 'ie_chapter_images';
        $this->audio_table = 'ie_chapter_audio';
        
        $upload_dir = wp_upload_dir();
        $this->base_path = $upload_dir['basedir'] . '/ie-chapter-media';
        $this->base_url = $upload_dir['baseurl'] . '/ie-chapter-media';

        // Hooks
        add_action('admin_menu', [$this, 'add_admin_menu']);
        add_action('wp_ajax_ie_scan_chapter_media', [$this, 'handle_scan_request']);
        
        register_activation_hook(__FILE__, [$this, 'create_tables']);
    }

    public function create_tables() {
        global $wpdb;
        $charset_collate = $wpdb->get_charset_collate();

        // Images table
        $sql_images = "CREATE TABLE {$this->images_table} (
            chapter_id VARCHAR(100) NOT NULL,
            chapter_number INT NOT NULL,
            media_string VARCHAR(255) NOT NULL,
            media_url TEXT NOT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (chapter_id, media_string)
        ) $charset_collate;";

        // Audio table
        $sql_audio = "CREATE TABLE {$this->audio_table} (
            media_string VARCHAR(255) NOT NULL,
            chapter_id VARCHAR(100) NOT NULL,
            audio_url VARCHAR(500) NOT NULL,
            chapter_number INT(11) NOT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (chapter_id, media_string)
        ) $charset_collate;";

        require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
        dbDelta($sql_images);
        dbDelta($sql_audio);
    }

    public function add_admin_menu() {
        add_menu_page(
            'Chapter Media Scanner',
            'Chapter Media Scanner',
            'manage_options',
            'ie-chapter-media-scanner',
            [$this, 'render_admin_page'],
            'dashicons-images-alt2',
            81
        );
    }

    public function render_admin_page() {
        if (!current_user_can('manage_options')) {
            return;
        }
        ?>
        <div class="wrap">
            <h1>IE Chapter Media Scanner</h1>
            <p>Scan the folder structure at <code>uploads/ie-chapter-media/</code> and sync all images and audio files to the database.</p>
            
            <div class="card" style="max-width: 600px; margin-top: 20px;">
                <h2>Scan Options</h2>
                <button id="ie-scan-btn" class="button button-primary button-large">
                    <span class="dashicons dashicons-update" style="margin-top: 3px;"></span>
                    Scan All Chapters
                </button>
                <p class="description">This will scan both ie-chapter-images and ie-chapter-audio folders and add missing files to the database.</p>
            </div>

            <div id="ie-scan-results" style="margin-top: 30px;"></div>
        </div>

        <script>
        jQuery(document).ready(function($) {
            $('#ie-scan-btn').on('click', function() {
                const btn = $(this);
                btn.prop('disabled', true).text('Scanning...');
                $('#ie-scan-results').html('<div class="notice notice-info"><p>Scanning folders...</p></div>');

                $.ajax({
                    url: ajaxurl,
                    type: 'POST',
                    data: {
                        action: 'ie_scan_chapter_media',
                        nonce: '<?php echo wp_create_nonce('ie_scan_nonce'); ?>'
                    },
                    
                    success: function(response) {
                        if (response.success) {
                            let html = '<div class="notice notice-success"><p><strong>Scan Complete!</strong></p></div>';
                            
                            // Images Summary
                            html += '<div class="card">';
                            html += '<h3>📷 Images Summary</h3>';
                            html += '<ul>';
                            html += '<li><strong>Folders Found:</strong> ' + response.data.images.folders_found + '</li>';
                            html += '<li><strong>Total Files:</strong> ' + response.data.images.total_files + '</li>';
                            html += '<li><strong>New Records Created:</strong> ' + response.data.images.inserted_count + '</li>';
                            html += '<li><strong>Already Existed:</strong> ' + response.data.images.skipped_count + '</li>';
                            html += '</ul>';
                            html += '</div>';

                            // Audio Summary
                            html += '<div class="card" style="margin-top: 20px;">';
                            html += '<h3>🔊 Audio Summary</h3>';
                            html += '<ul>';
                            html += '<li><strong>Folders Found:</strong> ' + response.data.audio.folders_found + '</li>';
                            html += '<li><strong>Total Files:</strong> ' + response.data.audio.total_files + '</li>';
                            html += '<li><strong>New Records Created:</strong> ' + response.data.audio.inserted_count + '</li>';
                            html += '<li><strong>Already Existed:</strong> ' + response.data.audio.skipped_count + '</li>';
                            html += '</ul>';
                            html += '</div>';
                            
                            // Detailed Chapter Breakdown
                            if (response.data.images.chapters.length > 0 || response.data.audio.chapters.length > 0) {
                                html += '<div class="card" style="margin-top: 20px;">';
                                html += '<h3>Chapter Details</h3>';
                                html += '<table class="wp-list-table widefat fixed striped">';
                                html += '<thead><tr><th>Chapter</th><th>Images Found</th><th>Images Added</th><th>Audio Found</th><th>Audio Added</th></tr></thead>';
                                html += '<tbody>';
                                
                                // Combine data from both scans
                                const allChapters = {};
                                
                                response.data.images.chapters.forEach(function(chapter) {
                                    allChapters[chapter.folder_name] = {
                                        name: chapter.folder_name,
                                        images_found: chapter.files_found,
                                        images_added: chapter.inserted,
                                        audio_found: 0,
                                        audio_added: 0
                                    };
                                });
                                
                                response.data.audio.chapters.forEach(function(chapter) {
                                    if (!allChapters[chapter.folder_name]) {
                                        allChapters[chapter.folder_name] = {
                                            name: chapter.folder_name,
                                            images_found: 0,
                                            images_added: 0,
                                            audio_found: chapter.files_found,
                                            audio_added: chapter.inserted
                                        };
                                    } else {
                                        allChapters[chapter.folder_name].audio_found = chapter.files_found;
                                        allChapters[chapter.folder_name].audio_added = chapter.inserted;
                                    }
                                });
                                
                                Object.values(allChapters).forEach(function(chapter) {
                                    html += '<tr>';
                                    html += '<td><strong>' + chapter.name + '</strong></td>';
                                    html += '<td>' + chapter.images_found + '</td>';
                                    html += '<td>' + chapter.images_added + '</td>';
                                    html += '<td>' + chapter.audio_found + '</td>';
                                    html += '<td>' + chapter.audio_added + '</td>';
                                    html += '</tr>';
                                });
                                
                                html += '</tbody></table>';
                                html += '</div>';
                            }
                            
                            $('#ie-scan-results').html(html);
                        } else {
                            $('#ie-scan-results').html('<div class="notice notice-error"><p>Error: ' + response.data.message + '</p></div>');
                        }
                    },
                    error: function(xhr) {
                        $('#ie-scan-results').html('<div class="notice notice-error"><p>AJAX Error: ' + xhr.responseText + '</p></div>');
                    },
                    complete: function() {
                        btn.prop('disabled', false).html('<span class="dashicons dashicons-update" style="margin-top: 3px;"></span> Scan All Chapters');
                    }
                });
            });
        });
        </script>

        <style>
            .card { padding: 20px; background: #fff; border: 1px solid #ccd0d4; box-shadow: 0 1px 1px rgba(0,0,0,.04); }
            .card h2, .card h3 { margin-top: 0; }
            .card ul { list-style: disc; padding-left: 20px; }
        </style>
        <?php
    }

    public function handle_scan_request() {
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Permission denied.'], 403);
        }

        if (!check_ajax_referer('ie_scan_nonce', 'nonce', false)) {
            wp_send_json_error(['message' => 'Security check failed.'], 403);
        }

        $results = [
            'images' => $this->scan_media_folder('ie-chapter-images', $this->images_table, ['jpg', 'jpeg', 'png', 'gif']),
            'audio' => $this->scan_media_folder('ie-chapter-audio', $this->audio_table, ['mp3', 'wav', 'ogg'])
        ];

        wp_send_json_success($results);
    }

    private function scan_media_folder($folder_name, $table_name, $extensions) {
        global $wpdb;
    
        $folder_path = $this->base_path . '/' . $folder_name;
        
        // Check if directory exists
        if (!is_dir($folder_path)) {
            return [
                'success' => false,
                'message' => "Directory does not exist: {$folder_path}",
                'folders_found' => 0,
                'total_files' => 0,
                'inserted_count' => 0,
                'skipped_count' => 0,
                'chapters' => []
            ];
        }
    
        // Get all subdirectories (chapter folders)
        $chapter_folders = glob($folder_path . '/*', GLOB_ONLYDIR);
    
        if (empty($chapter_folders)) {
            return [
                'success' => false,
                'message' => 'No chapter folders found.',
                'folders_found' => 0,
                'total_files' => 0,
                'inserted_count' => 0,
                'skipped_count' => 0,
                'chapters' => []
            ];
        }
    
        $total_inserted = 0;
        $total_skipped = 0;
        $total_files = 0;
        $chapter_details = [];
        
        // Build glob pattern for extensions
        $ext_pattern = '{' . implode(',', array_merge($extensions, array_map('strtoupper', $extensions))) . '}';
    
        foreach ($chapter_folders as $chapter_path) {
            $chapter_id = basename($chapter_path);
            $chapter_number = intval(preg_replace('/[^0-9]/', '', $chapter_id));
            
            // Get all files matching extensions
            $files = glob($chapter_path . '/*.' . $ext_pattern, GLOB_BRACE);
            
            $chapter_inserted = 0;
            $chapter_skipped = 0;
    
            if (!empty($files)) {
                foreach ($files as $file_path) {
                    $filename = basename($file_path);
                    $media_string = pathinfo($filename, PATHINFO_FILENAME);
                    $file_url = $this->base_url . '/' . $folder_name . '/' . $chapter_id . '/' . $filename;
    
                    // Check if record already exists
                    if ($table_name === $this->audio_table) {
                        // For audio table, check by chapter_id and media_string
                        $exists = $wpdb->get_var($wpdb->prepare(
                            "SELECT COUNT(*) FROM {$table_name} 
                             WHERE chapter_id = %s AND media_string = %s",
                            $chapter_id,
                            $media_string
                        ));
                    } else {
                        // For images table, use existing primary key check
                        $exists = $wpdb->get_var($wpdb->prepare(
                            "SELECT COUNT(*) FROM {$table_name} 
                             WHERE chapter_id = %s AND media_string = %s",
                            $chapter_id,
                            $media_string
                        ));
                    }
    
                    if ($exists) {
                        $chapter_skipped++;
                        continue;
                    }
    
                    // Insert new record
                    if ($table_name === $this->audio_table) {
                        $result = $wpdb->insert(
                            $table_name,
                            [
                                'media_string' => $media_string,
                                'chapter_id' => $chapter_id,
                                'audio_url' => $file_url,
                                'chapter_number' => $chapter_number
                            ],
                            ['%s', '%s', '%s', '%s', '%d']
                        );
                    } else {
                        $result = $wpdb->insert(
                            $table_name,
                            [
                                'chapter_id' => $chapter_id,
                                'chapter_number' => $chapter_number,
                                'media_string' => $media_string,
                                'media_url' => $file_url
                            ],
                            ['%s', '%d', '%s', '%s']
                        );
                    }
    
                    if ($result) {
                        $chapter_inserted++;
                    } else {
                        error_log("IE Chapter Scanner: Failed to insert {$filename} - " . $wpdb->last_error);
                    }
                }
    
                $total_files += count($files);
            }
    
            $total_inserted += $chapter_inserted;
            $total_skipped += $chapter_skipped;
    
            $chapter_details[] = [
                'chapter_id' => $chapter_id,
                'folder_name' => $chapter_id,
                'files_found' => empty($files) ? 0 : count($files),
                'inserted' => $chapter_inserted,
                'skipped' => $chapter_skipped
            ];
        }
    
        return [
            'success' => true,
            'folders_found' => count($chapter_folders),
            'total_files' => $total_files,
            'inserted_count' => $total_inserted,
            'skipped_count' => $total_skipped,
            'chapters' => $chapter_details
        ];
    }
}

new IE_Chapter_Media_Scanner();