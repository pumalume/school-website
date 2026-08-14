<?php
defined('ABSPATH') || exit;

if (!class_exists('SPP_Attendance')) {
    class SPP_Attendance {

        /**
         * Render attendance display for a student
         * 
         * @param int $student_id The student ID
         * @return string HTML output
         */
       public function render($student_id) {
            global $wpdb;
        
            // 1. Get the student's groupId
            $group_id = $wpdb->get_var($wpdb->prepare("
                SELECT groupId
                FROM ehStudentsGroup
                WHERE studentId = %d
                LIMIT 1
            ", $student_id));
        
            if (!$group_id) {
                return '<div class="spp-error">Group not found.</div>';
            }
        
            // 2. Get all class dates for this group + presence for this student
            $records = $wpdb->get_results($wpdb->prepare("
                SELECT
                    d.attendanceDate,
                    CASE
                        WHEN s.attendanceDate IS NULL THEN 0
                        ELSE 1
                    END AS present
                FROM (
                    SELECT DISTINCT a.attendanceDate
                    FROM ehAttendance a
                    JOIN ehStudentsGroup sg
                      ON a.studentId = sg.studentId
                    WHERE sg.groupId = %d
                ) d
                LEFT JOIN ehAttendance s
                  ON s.attendanceDate = d.attendanceDate
                 AND s.studentId = %d
                ORDER BY d.attendanceDate DESC
            ", $group_id, $student_id));
        
            if (empty($records)) {
                return '<div class="spp-no-data">No attendance records found.</div>';
            }
        
            // 3. Stats
            $total_classes  = count($records);
            $attended_count = array_sum(array_column($records, 'present'));
            $percentage     = round(($attended_count / $total_classes) * 100);
        
            // 4. Limit display to last 30 classes
            $display_records = array_slice($records, 0, 30);
        
            ob_start();
            ?>
        
            <h3>Attendance</h3>
        
            <div class="spp-stats">
                Attended <?php echo $attended_count; ?> of <?php echo $total_classes; ?> classes
                (<?php echo $percentage; ?>%)
            </div>
        
            <div class="eh-table-wrapper">
                <table class="eh-table">
                    <thead>
                        <tr>
                            <?php foreach ($display_records as $r): ?>

                                <th><?php echo esc_html(date('m/d', strtotime($r->attendanceDate))); ?></th>
                            <?php endforeach; ?>
                        </tr>
                    </thead>
                    <tbody>
                        <tr>
                            <?php foreach ($display_records as $r): ?>

                                <td>
                                    <?php if ($r->present): ?>
                                        <span class="present">✓</span>
                                    <?php else: ?>
                                        <span class="absent">✗</span>
                                    <?php endif; ?>
                                </td>
                            <?php endforeach; ?>
                        </tr>
                    </tbody>
                </table>
            </div>
        
            <?php if ($total_classes > 30): ?>
                <p style="margin-top:10px;font-size:14px;color:#666;">
                    Showing last 30 classes.
                </p>
            <?php endif; ?>
        
            <?php
            return ob_get_clean();
        }


        /**
         * Alternative method: Show attendance with expected days and absences
         * This requires knowing what days classes were held
         * You can switch to this if you have a class schedule table
         */
        private function render_with_absences($student_id, $start_date, $end_date) {
            global $wpdb;

            // Get all attendance records
            $attended_dates = $wpdb->get_col($wpdb->prepare("
                SELECT attendanceDate
                FROM ehAttendance
                WHERE studentId = %d
                AND attendanceDate BETWEEN %s AND %s
                ORDER BY attendanceDate DESC
            ", $student_id, $start_date, $end_date));

            // Convert to array for easy lookup
            $attended_lookup = array_flip($attended_dates);

            // Get all expected class days (you'd need a class schedule table for this)
            // For now, this is just a placeholder
            $expected_dates = []; // Would come from your schedule table

            ob_start();
            ?>
            <div class="eh-table-wrapper">
                <table class="eh-table">
                    <thead>
                        <tr>
                            <?php foreach ($expected_dates as $date): 
                                $formatted_date = date('m/d', strtotime($date));
                            ?>
                                <th><?php echo esc_html($formatted_date); ?></th>
                            <?php endforeach; ?>
                        </tr>
                    </thead>
                    <tbody>
                        <tr>
                            <?php foreach ($expected_dates as $date): ?>
                                <td>
                                    <?php if (isset($attended_lookup[$date])): ?>
                                        <span class="present">✓</span>
                                    <?php else: ?>
                                        <span class="absent">✗</span>
                                    <?php endif; ?>
                                </td>
                            <?php endforeach; ?>
                        </tr>
                    </tbody>
                </table>
            </div>
            <?php
            return ob_get_clean();
        }
    }
}