<?php
/**
 * Plugin Name: Chapter Pictures Plugin
 * Description: A plugin to display a grid of images with sound on click, adapting to different layouts for desktop and mobile.
 * Version: 1.0
 * Author: Your Name
 */
 
// Enqueue necessary styles and scripts
function cpp_enqueue_styles_scripts() {
        wp_enqueue_style('cpp-styles', plugins_url('css/cpp-styles.css', __FILE__));
        wp_enqueue_script('cpp-scripts', plugins_url('js/cpp-scripts.js', __FILE__), array('jquery'), null, true);
    
        // Localize script for Ajax
        wp_localize_script('cpp-scripts', 'cppAjax', array(
            'ajax_url' => admin_url('admin-ajax.php')
        ));
}
add_action('wp_enqueue_scripts', 'cpp_enqueue_styles_scripts');
    
    // Shortcode to display the picture grid with dropdown
function cpp_display_picture_grid($atts) {
        
        ob_start();
        ?>
        <div>
            <select id="cpp-chapter-select" class="cpp-chapter-dropdown">
                <option value="">Select a Chapter...</option>
                <?php for ($i = 1; $i <= 34; $i++): ?>
                    <option value="<?php echo $i; ?>">Chapter <?php echo $i; ?></option>
                <?php endfor; ?>
            </select>
        </div>
        <div id="cpp-chapter-grid"></div> <!-- Container for the grid -->
    
        <?php
        return ob_get_clean();
}
add_shortcode('chapter_picture_grid', 'cpp_display_picture_grid');
    
    // Ajax handler to fetch chapter data
function cpp_fetch_chapter_data() {
    global $wpdb;
 
    $chapter_id = isset($_POST['chapter_id']) ? intval($_POST['chapter_id']) : 1;
    $chapter_digit = $chapter_id < 10 ? '0' . $chapter_id : $chapter_id;
     
    error_log('Chapter ID received: ' . $chapter_id); // Debug log
    
    $results = $wpdb->get_results($wpdb->prepare(
        "SELECT 
            i.media_string,
            i.media_url AS image_url,
            a.audio_url AS audio_url
         FROM ie_chapter_images i
         LEFT JOIN ie_chapter_audio a
            ON i.chapter_id = a.chapter_id
           AND i.media_string = a.media_string
         WHERE i.chapter_number = %d
         ORDER BY i.media_string",
        $chapter_id
    ));
    
    error_log('Query results: ' . print_r($results, true)); // Debug log to see what's returned
    
    $media_data = [];
    
    foreach ($results as $row) {
        $media_data[$row->media_string] = [
            'image' => $row->image_url,
            'mp3'   => $row->audio_url
        ];
    }

    
    error_log('Media data array: ' . print_r($media_data, true)); // Debug log to see final array
 
    $container_class = 'cpp-container';
    if ($chapter_id == 24) {
        $container_class = 'cpp-three-by-six-container';
    }
    if ($chapter_id == 11) {
        $container_class = 'cpp-very-narrow-container';
    }
    if ($chapter_id == 6) {
        $container_class = 'cpp-narrow-container';
    }
 
    ob_start();
    ?>
 
    <div class="<?php echo esc_attr($container_class); ?>">
        <?php foreach ($media_data as $media_string => $data): ?>
        <div class="cpp-item">
            <img 
                src="<?php echo esc_url($data['image']); ?>" 
                alt="<?php echo esc_attr($media_string); ?>" 
                class="cpp-image" 
                data-sound="<?php echo esc_url($data['mp3']); ?>"
            >
            <div class="cpp-label">
               <?php
                    $label = str_replace('_', ' ', $media_string);
                    echo esc_html($label);
                ?>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
    
    <?php
    wp_send_json_success(ob_get_clean());
}
add_action('wp_ajax_cpp_fetch_chapter_data', 'cpp_fetch_chapter_data');
add_action('wp_ajax_nopriv_cpp_fetch_chapter_data', 'cpp_fetch_chapter_data');
?>