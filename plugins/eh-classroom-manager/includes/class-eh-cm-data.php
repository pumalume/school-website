<?php
defined('ABSPATH') || exit;

/**
 * Shared data-access layer. Every module (groups, teacher assignment,
 * student assignment, attendance, reporting) goes through these methods
 * instead of writing its own copy of these queries, so a schema change or
 * bug fix only has to happen in one place.
 */
class EH_CM_Data {

    const T_GROUPS          = 'ehGroups';
    const T_GROUP_TEACHERS  = 'ehGroupTeachers';
    const T_STUDENTS        = 'ehStudents';
    const T_STUDENT_GROUP   = 'ehStudentsGroup';
    const T_ATTENDANCE      = 'ehAttendance';
    const T_PROGRAM_DAY     = 'ie_program_day';

    /** All groups, with day/time, newest-friendly ordering by name. */
    public static function get_all_groups() {
        global $wpdb;
        $groups = self::T_GROUPS;
        $days   = self::T_PROGRAM_DAY;
        return $wpdb->get_results("
            SELECT g.groupId, g.groupName, g.program_day_id, d.day_name, d.start_time
            FROM {$groups} g
            LEFT JOIN {$days} d ON g.program_day_id = d.id
            ORDER BY g.groupName ASC
        ", ARRAY_A);
    }

    /**
     * Groups a given WordPress user is allowed to work with for
     * attendance purposes: administrators (manage_options) see every
     * group, everyone else sees only groups they're assigned to teach.
     */
    public static function get_groups_for_user($user_id) {
        global $wpdb;

        if (user_can($user_id, 'manage_options')) {
            return self::get_all_groups();
        }

        $groups = self::T_GROUPS;
        $gt     = self::T_GROUP_TEACHERS;
        $days   = self::T_PROGRAM_DAY;

        return $wpdb->get_results($wpdb->prepare("
            SELECT g.groupId, g.groupName, g.program_day_id, d.day_name, d.start_time
            FROM {$groups} g
            INNER JOIN {$gt} gt ON gt.groupId = g.groupId
            LEFT JOIN {$days} d ON g.program_day_id = d.id
            WHERE gt.teacherUserId = %d
            ORDER BY g.groupName ASC
        ", $user_id), ARRAY_A);
    }

    /** True if $user_id may take/view attendance for $group_id. */
    public static function user_can_access_group($user_id, $group_id) {
        if (user_can($user_id, 'manage_options')) {
            return true;
        }
        global $wpdb;
        $gt = self::T_GROUP_TEACHERS;
        $count = $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$gt} WHERE groupId = %d AND teacherUserId = %d",
            $group_id, $user_id
        ));
        return intval($count) > 0;
    }

    public static function group_exists($group_id) {
        global $wpdb;
        $groups = self::T_GROUPS;
        $count = $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$groups} WHERE groupId = %d", $group_id));
        return intval($count) > 0;
    }

    public static function get_available_days() {
        global $wpdb;
        $days = self::T_PROGRAM_DAY;
        $rows = $wpdb->get_results("SELECT id, day_name, start_time FROM {$days} ORDER BY day_name, start_time ASC", ARRAY_A);
        return !empty($rows) ? $rows : [];
    }

    /** Teachers (WP users) currently assigned to a group. */
    public static function get_teachers_for_group($group_id) {
        global $wpdb;
        $gt = self::T_GROUP_TEACHERS;
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT gt.id AS assignmentId, u.ID AS userId, u.display_name
             FROM {$gt} gt
             INNER JOIN {$wpdb->users} u ON u.ID = gt.teacherUserId
             WHERE gt.groupId = %d
             ORDER BY u.display_name ASC",
            $group_id
        ), ARRAY_A);
        return !empty($rows) ? $rows : [];
    }

    /** WP users eligible to be assigned as a teacher (staff = can edit_posts). */
    public static function get_eligible_teachers() {
        return get_users([
            'capability' => 'edit_posts',
            'orderby'    => 'display_name',
            'order'      => 'ASC',
        ]);
    }

    public static function assign_teacher_to_group($group_id, $teacher_user_id) {
        global $wpdb;
        $gt = self::T_GROUP_TEACHERS;
        $already = $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$gt} WHERE groupId = %d AND teacherUserId = %d",
            $group_id, $teacher_user_id
        ));
        if ($already) {
            return true; // idempotent
        }
        return (bool) $wpdb->insert($gt, [
            'groupId'       => $group_id,
            'teacherUserId' => $teacher_user_id,
            'dateAssigned'  => current_time('mysql'),
        ], ['%d', '%d', '%s']);
    }

    public static function remove_teacher_assignment($assignment_id) {
        global $wpdb;
        $gt = self::T_GROUP_TEACHERS;
        return (bool) $wpdb->delete($gt, ['id' => $assignment_id], ['%d']);
    }

    /** Students belonging to a group, alphabetical by first name. */
    public static function get_students_in_group($group_id) {
        global $wpdb;
        $students = self::T_STUDENTS;
        $sg       = self::T_STUDENT_GROUP;
        return $wpdb->get_results($wpdb->prepare("
            SELECT s.studentId, s.firstName, s.lastName
            FROM {$sg} sg
            INNER JOIN {$students} s ON s.studentId = sg.studentId
            WHERE sg.groupId = %d
            ORDER BY s.firstName ASC, s.lastName ASC
        ", $group_id), ARRAY_A);
    }

    public static function get_all_students_with_current_group() {
        global $wpdb;
        $students = self::T_STUDENTS;
        $sg       = self::T_STUDENT_GROUP;

        $students_rows = $wpdb->get_results("SELECT studentId, firstName, lastName FROM {$students} ORDER BY firstName ASC");
        $lookup_rows   = $wpdb->get_results("SELECT studentId, groupId FROM {$sg}", ARRAY_A);

        $lookup = [];
        foreach ($lookup_rows as $row) {
            $lookup[$row['studentId']] = $row['groupId'];
        }
        foreach ($students_rows as $student) {
            $student->group_id = isset($lookup[$student->studentId]) ? $lookup[$student->studentId] : null;
        }
        return $students_rows;
    }

    public static function assign_student_to_group($student_id, $group_id) {
        global $wpdb;
        $sg = self::T_STUDENT_GROUP;
        $exists = $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$sg} WHERE studentId = %d", $student_id));
        if ($exists) {
            return $wpdb->update($sg, ['groupId' => $group_id], ['studentId' => $student_id], ['%d'], ['%d']) !== false;
        }
        return (bool) $wpdb->insert($sg, ['studentId' => $student_id, 'groupId' => $group_id], ['%d', '%d']);
    }

    /**
     * Records attendance for a set of "present" students in a group on
     * today's date, tagging each new record with which group and which
     * teacher took it. Rows already recorded today are left alone (matches
     * the original plugin's behavior) but backfilled with group/teacher if
     * those happen to be missing.
     */
    public static function record_attendance($group_id, array $present_student_ids, $taken_by_user_id) {
        global $wpdb;
        $attendance = self::T_ATTENDANCE;
        $date       = current_time('Y-m-d');
        $timestamp  = current_time('mysql');

        $saved = 0;
        $already_exists = 0;

        foreach ($present_student_ids as $student_id) {
            $student_id = intval($student_id);
            if ($student_id <= 0) {
                continue;
            }

            $exists = $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$attendance} WHERE studentId = %d AND attendanceDate = %s",
                $student_id, $date
            ));

            if ($exists) {
                $wpdb->query($wpdb->prepare(
                    "UPDATE {$attendance}
                     SET groupId = COALESCE(groupId, %d), takenBy = COALESCE(takenBy, %d)
                     WHERE studentId = %d AND attendanceDate = %s",
                    $group_id, $taken_by_user_id, $student_id, $date
                ));
                $already_exists++;
                continue;
            }

            $inserted = $wpdb->insert($attendance, [
                'studentId'      => $student_id,
                'attendanceDate' => $date,
                'timeStamp'      => $timestamp,
                'groupId'        => $group_id,
                'takenBy'        => $taken_by_user_id,
            ], ['%d', '%s', '%s', '%d', '%d']);

            if ($inserted) {
                $saved++;
            }
        }

        return ['saved' => $saved, 'already_exists' => $already_exists];
    }

    /**
     * Attendance grid for a group: every date anyone in the group was
     * marked present, and a present/absent flag per student per date.
     */
    public static function get_attendance_grid_for_group($group_id) {
        global $wpdb;
        $students_table = self::T_STUDENTS;
        $sg_table       = self::T_STUDENT_GROUP;
        $attendance     = self::T_ATTENDANCE;

        $students = $wpdb->get_results($wpdb->prepare("
            SELECT s.studentId, CONCAT(s.firstName, ' ', s.lastName) AS name
            FROM {$students_table} s
            INNER JOIN {$sg_table} sg ON s.studentId = sg.studentId
            WHERE sg.groupId = %d
            ORDER BY name ASC
        ", $group_id));

        if (empty($students)) {
            return ['students' => [], 'dates' => [], 'attendance' => []];
        }

        $student_ids = wp_list_pluck($students, 'studentId');
        $placeholders = implode(',', array_fill(0, count($student_ids), '%d'));

        $attendance_data = $wpdb->get_results($wpdb->prepare("
            SELECT studentId, attendanceDate
            FROM {$attendance}
            WHERE studentId IN ({$placeholders})
            ORDER BY attendanceDate DESC
        ", $student_ids));

        $attendance_map = [];
        $dates = [];
        foreach ($attendance_data as $row) {
            $attendance_map[$row->studentId][$row->attendanceDate] = true;
            if (!in_array($row->attendanceDate, $dates, true)) {
                $dates[] = $row->attendanceDate;
            }
        }
        rsort($dates);

        return ['students' => $students, 'dates' => $dates, 'attendance' => $attendance_map];
    }
}
