<?php
defined('ABSPATH') || exit;

if (!class_exists('SPP_Homework')) {

    class SPP_Homework {

        /**
         * Render simple homework progress list
         *
         * Shows:
         * - Chapter number
         * - Number of recordings submitted
         *
         * Only chapters with at least 1 recording are shown.
         *
         * @param int $student_id
         * @return string
         */
        public function render($student_id) {

            $chapters = $this->get_chapters_with_recordings($student_id);

            ob_start();
            ?>

            <h3>📚 My Homework</h3>

            <?php if (empty($chapters)): ?>

                <div class="spp-no-data">
                    No recordings submitted yet.
                </div>

            <?php else: ?>

                <div class="spp-chapter-list">

                    <?php foreach ($chapters as $chapter): ?>

                        <div class="spp-chapter-item">

                            <div class="spp-chapter-name">
                                Chapter <?php echo esc_html($chapter->chapter_id); ?>
                            </div>

                            <div style="margin-top: 5px; font-size: 14px; color: #666;">
                                <?php echo esc_html($chapter->recording_count); ?>
                                recording<?php echo $chapter->recording_count != 1 ? 's' : ''; ?> submitted
                            </div>

                        </div>

                    <?php endforeach; ?>

                </div>

            <?php endif; ?>

            <?php
            return ob_get_clean();
        }

        /**
         * Get chapters with at least one recording
         *
         * @param int $student_id
         * @return array
         */
        private function get_chapters_with_recordings($student_id) {

            global $wpdb;

            $query = $wpdb->prepare("
                SELECT
                    chapter_id,
                    COUNT(*) as recording_count
                FROM ie_arp_audio_recordings
                WHERE student_id = %d
                    AND audio_url IS NOT NULL
                    AND audio_url <> ''
                GROUP BY chapter_id
                HAVING COUNT(*) > 0
                ORDER BY chapter_id ASC
            ", $student_id);

            return $wpdb->get_results($query);
        }
    }
}