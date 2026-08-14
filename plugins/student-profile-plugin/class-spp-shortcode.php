<?php
defined('ABSPATH') || exit;

if (!class_exists('SPP_Shortcode')) {
    class SPP_Shortcode {

        public function __construct() {
            add_shortcode('student_profile', [$this, 'render_profile']);
        }

        public function render_profile() {
            // Check if user is logged in
            if (!is_user_logged_in()) {
                return '<div class="spp-error">Profilinizi görüntülemek için lütfen giriş yapın.</div>';
            }

            // Get current user ID (which equals student ID)
            $student_id = get_current_user_id();

            // Verify student exists in database
            global $wpdb;
            $student = $wpdb->get_row($wpdb->prepare("
                SELECT s.firstName, s.lastName, g.groupName
                FROM ehStudents s
                LEFT JOIN ehStudentsGroup sg ON s.studentId = sg.studentId
                LEFT JOIN ehGroups g ON sg.groupId = g.groupId
                WHERE s.studentId = %d
            ", $student_id));

            if (!$student) {
                return '<div class="spp-error">No student profile found for your account. Please contact your administrator.</div>';
            }

            // Start output buffering
            ob_start();
            ?>

            <div class="eh-container">
                <!-- Profile Header -->
                <div class="spp-profile-header">
                    <h2>👋 Welcome!, <?php echo esc_html($student->firstName . ' ' . $student->lastName); ?>!</h2>
                    <?php if ($student->groupName): ?>
                        <div class="spp-group-name">Group: <?php echo esc_html($student->groupName); ?></div>
                    <?php endif; ?>
                </div>

                <!-- Attendance Section -->
                <div class="spp-section spp-attendance-section">
                    <?php
                    $attendance_module = new SPP_Attendance();
                    echo $attendance_module->render($student_id);
                    ?>
                </div>

                <!-- Homework Section -->
                <div class="spp-section spp-homework-section">
                    <?php
                    $homework_module = new SPP_Homework();
                    echo $homework_module->render($student_id);
                    ?>
                </div>
            </div>

            <?php
            return ob_get_clean();
        }
    }
}