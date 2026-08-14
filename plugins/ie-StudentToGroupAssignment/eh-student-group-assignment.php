<?php
/*
Plugin Name: Assign Students to Groups
Description: Allows assigning students to existing groups, showing current group if assigned.
Version: 1.5
*/

add_shortcode('assign_students_to_groups', 'eh_assign_students_to_groups');

function eh_assign_students_to_groups() {
    global $wpdb;

    // This view lists every student by name and lets the viewer rewrite class
    // rosters, so it is staff only - both the form and the POST handler below.
    if (!current_user_can('edit_posts')) {
        return '<p>You do not have permission to assign students to groups.</p>';
    }

    // Enqueue CSS directly when shortcode is called
    $css_url = plugin_dir_url(__FILE__) . 'css/eh-group.css';
    $css_path = plugin_dir_path(__FILE__) . 'css/eh-group.css';
    
    // Check if file exists before enqueueing
    if (file_exists($css_path)) {
        wp_enqueue_style(
            'eh-shared-styles',
            $css_url,
            array(),
            filemtime($css_path)
        );
    }

    $table_groups = 'ehGroups';
    $table_student_group = 'ehStudentsGroup';
    $table_students = 'ehStudents';

    // Handle POST (bulk assignment)
    if (isset($_POST['assign_groups'])) {
        check_admin_referer('eh_assign_groups');

        $submitted = (isset($_POST['student_group']) && is_array($_POST['student_group']))
            ? $_POST['student_group']
            : [];

        // ehStudentsGroup has no foreign key, so validate group ids here rather
        // than trusting whatever the form posted back.
        $valid_group_ids = array_map(
            'intval',
            $wpdb->get_col("SELECT groupId FROM $table_groups")
        );

        foreach ($submitted as $student_id => $group_id) {
            $student_id = intval($student_id);
            $group_id   = intval($group_id);

            if ($student_id <= 0 || !in_array($group_id, $valid_group_ids, true)) {
                continue;
            }

            $exists = $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM $table_student_group WHERE studentId = %d",
                $student_id
            ));

            if ($exists) {
                $wpdb->update(
                    $table_student_group,
                    ['groupId' => $group_id],
                    ['studentId' => $student_id],
                    ['%d'],
                    ['%d']
                );
            } else {
                $wpdb->insert(
                    $table_student_group,
                    ['studentId' => $student_id, 'groupId' => $group_id],
                    ['%d', '%d']
                );
            }
        }
        wp_safe_redirect(add_query_arg('updated', '1', esc_url_raw($_SERVER['REQUEST_URI'])));
        exit;
    }


   $output = '<div class="eh-container">';


    // Show success message
    if (isset($_GET['updated']) && $_GET['updated'] == 1) {
        $output .= '<div class="eh-success">Groups updated successfully!</div>';
    }

    // Load groups
    $groups = $wpdb->get_results("SELECT groupId, groupName FROM $table_groups ORDER BY groupName ASC", ARRAY_A);
    $groups_by_id = [];
    foreach ($groups as $group) {
        $groups_by_id[$group['groupId']] = $group['groupName'];
    }

    // Load student-to-group assignments
    $student_groups = $wpdb->get_results("SELECT studentId, groupId FROM $table_student_group", ARRAY_A);
    $student_group_lookup = [];
    foreach ($student_groups as $row) {
        $student_group_lookup[$row['studentId']] = $row['groupId'];
    }

    // Load all students
    $students = $wpdb->get_results("SELECT studentId, firstName, lastName FROM $table_students ORDER BY firstName ASC");

    foreach ($students as $student) {
        $student->group_id = isset($student_group_lookup[$student->studentId]) ? $student_group_lookup[$student->studentId] : null;
    }

    // Sorting toggle
    $current_url = esc_url_raw(remove_query_arg('updated'));
    $toggle_url = add_query_arg('sort', (isset($_GET['sort']) && $_GET['sort'] === 'alpha') ? 'group' : 'alpha', $current_url);

    if (isset($_GET['sort']) && $_GET['sort'] === 'alpha') {
        usort($students, function($a, $b) {
            return strcasecmp($a->firstName, $b->firstName);
        });
    } else {
        usort($students, function($a, $b) {
            if (empty($a->group_id) && !empty($b->group_id)) return -1;
            if (!empty($a->group_id) && empty($b->group_id)) return 1;
            return strcasecmp($a->firstName, $b->firstName);
        });
    }

    // Scrollable container
    $output .= '<div class="eh-groups-scrollable">';
    $output .= '<form method="post" id="eh-group-form">';
    $output .= wp_nonce_field('eh_assign_groups', '_wpnonce', true, false);
    $output .= '<table class="eh-groups-table">';

    // Table header
    $output .= '
                <thead>
                    <tr>
                        <th>Name</th>
                        <th>Select</th>
                        <th>Group</th>
                    </tr>
                </thead>';

    // Table rows
    foreach ($students as $student) {
        $current_group_name = isset($groups_by_id[$student->group_id]) ? $groups_by_id[$student->group_id] : '';
        $output .= '<tr>';
        $output .= '<td>' . esc_html($student->firstName . ' ' . $student->lastName) . '</td>';
        $output .= '<td>
                        <select name="student_group[' . esc_attr($student->studentId) . ']" class="eh-group-select">
                            <option value="">-- Select Group --</option>';
        foreach ($groups as $group) {
            $selected = ($group['groupId'] == $student->group_id) ? 'selected' : '';
            $output .= '<option value="' . esc_attr($group['groupId']) . '" ' . $selected . '>' . esc_html($group['groupName']) . '</option>';
        }
        $output .= '</select>
                    </td>';
        $output .= '<td>' . esc_html($current_group_name) . '</td>';
        $output .= '</tr>';
    }

    $output .= '</table>';
    $output .= '</div>'; // scrollable div

    // Button container
    $output .= '<div class="eh-button-container">';
    $output .= '<input type="submit" name="assign_groups" id="eh-assign-button" class="eh-btn eh-btn-primary" value="Assign Groups" disabled>';
    $output .= '</div>';

    $output .= '</form>';

    // JS for enabling/disabling button
    $output .= "
    <script>
    document.addEventListener('DOMContentLoaded', function() {
        const form = document.getElementById('eh-group-form');
        const assignButton = document.getElementById('eh-assign-button');
        const groupSelects = form.querySelectorAll('.eh-group-select');

        const initialValues = {};
        groupSelects.forEach(select => initialValues[select.name] = select.value);

        function checkChanges() {
            let changed = false;
            groupSelects.forEach(select => {
                if (select.value !== initialValues[select.name]) changed = true;
            });
            assignButton.disabled = !changed;
        }

        groupSelects.forEach(select => select.addEventListener('change', checkChanges));
    });
    </script>
    ";

    $output .= '</div>'; // main container

    return $output;
}