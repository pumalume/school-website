<?php

function cpp_display_picture_table($atts) {
    global $wpdb;

    $chapter_id = isset($atts['chapter_id']) ? intval($atts['chapter_id']) : 1;

    $results = $wpdb->get_results($wpdb->prepare(
        "SELECT media_string, media_type, media_url
         FROM ie_chapter_media
         WHERE chapter_id = %d",
         $chapter_id
    ));

    $media = [];
    foreach ($results as $row) {
        $media[$row->media_string][$row->media_type] = $row->media_url;
    }

    ob_start();
    ?>
    <table class="cpp-picture-table">
        <?php
        $counter = 0;
        foreach ($media as $media_string => $urls) {
            if ($counter % 5 == 0) {
                echo '<tr>';
            }
            ?>
            <td>
                <img src="<?php echo esc_url($urls['png']); ?>" alt="<?php echo esc_attr($media_string); ?>" class="cpp-image" data-sound="<?php echo esc_url($urls['mp3']); ?>">
            </td>
            <?php
            $counter++;
            if ($counter % 5 == 0) {
                echo '</tr>';
            }
        }
        ?>
    </table>
    <?php

    return ob_get_clean();
}

// New function for displaying the mobile-friendly grid
function cpp_display_picture_grid($atts) {
    global $wpdb;

    $chapter_id = isset($atts['chapter_id']) ? intval($atts['chapter_id']) : 1;

    $results = $wpdb->get_results($wpdb->prepare(
        "SELECT media_string, media_type, media_url
         FROM ie_chapter_media
         WHERE chapter_id = %d",
         $chapter_id
    ));

    $media = [];
    foreach ($results as $row) {
        $media[$row->media_string][$row->media_type] = $row->media_url;
    }

    ob_start();
    ?>
    <div class="cpp-picture-grid">
        <?php
        foreach ($media as $media_string => $urls) {
            ?>
            <div class="cpp-grid-item">
                <img src="<?php echo esc_url($urls['png']); ?>" alt="<?php echo esc_attr($media_string); ?>" class="cpp-image" data-sound="<?php echo esc_url($urls['mp3']); ?>">
            </div>
            <?php
        }
        ?>
    </div>
    <?php

    return ob_get_clean();
}

