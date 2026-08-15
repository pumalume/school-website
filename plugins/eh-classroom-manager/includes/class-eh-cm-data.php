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
    const T_BRANCHES        = 'ehBranches';

    /** All groups, with day/time/branch, newest-friendly ordering by name. */
    public static function get_all_groups() {
        global $wpdb;
        $groups   = self::T_GROUPS;
        $days     = self::T_PROGRAM_DAY;
        $branches = self::T_BRANCHES;
        return $wpdb->get_results("
            SELECT g.groupId, g.groupName, g.program_day_id, g.branchId,
                   d.day_name, d.start_time, b.branchName
            FROM {$groups} g
            LEFT JOIN {$days} d ON g.program_day_id = d.id
            LEFT JOIN {$branches} b ON g.branchId = b.branchId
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

        $groups   = self::T_GROUPS;
        $gt       = self::T_GROUP_TEACHERS;
        $days     = self::T_PROGRAM_DAY;
        $branches = self::T_BRANCHES;

        return $wpdb->get_results($wpdb->prepare("
            SELECT g.groupId, g.groupName, g.program_day_id, g.branchId,
                   d.day_name, d.start_time, b.branchName
            FROM {$groups} g
            INNER JOIN {$gt} gt ON gt.groupId = g.groupId
            LEFT JOIN {$days} d ON g.program_day_id = d.id
            LEFT JOIN {$branches} b ON g.branchId = b.branchId
            WHERE gt.teacherUserId = %d
            ORDER BY g.groupName ASC
        ", $user_id), ARRAY_A);
    }

    /**
     * Creates a group. If $creating_user_id is given and isn't an admin,
     * they're automatically assigned as a teacher of the new group -
     * otherwise a teacher could create a group and then immediately lose
     * access to it (only an admin could then assign it back to them).
     *
     * @return int|false new groupId, or false on failure
     */
    public static function create_group($group_name, $program_day_id, $branch_id, $creating_user_id = null) {
        global $wpdb;
        $inserted = $wpdb->insert(self::T_GROUPS, [
            'groupName'      => $group_name,
            'program_day_id' => $program_day_id,
            'branchId'       => $branch_id,
        ], ['%s', '%d', '%d']);

        if (!$inserted) {
            return false;
        }

        $new_group_id = (int) $wpdb->insert_id;

        if ($creating_user_id && !user_can($creating_user_id, 'manage_options')) {
            self::assign_teacher_to_group($new_group_id, $creating_user_id);
        }

        return $new_group_id;
    }

    /* ---------------------------------------------------------------
     * Branches
     * ------------------------------------------------------------- */

    public static function get_all_branches() {
        global $wpdb;
        $branches = self::T_BRANCHES;
        return $wpdb->get_results("SELECT branchId, branchName FROM {$branches} ORDER BY branchName ASC", ARRAY_A);
    }

    public static function branch_exists($branch_id) {
        global $wpdb;
        $branches = self::T_BRANCHES;
        $count = $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$branches} WHERE branchId = %d", $branch_id));
        return intval($count) > 0;
    }

    public static function create_branch($branch_name) {
        global $wpdb;
        return (bool) $wpdb->insert(self::T_BRANCHES, [
            'branchName'  => $branch_name,
            'dateCreated' => current_time('mysql'),
        ], ['%s', '%s']);
    }

    public static function rename_branch($branch_id, $branch_name) {
        global $wpdb;
        return $wpdb->update(self::T_BRANCHES, ['branchName' => $branch_name], ['branchId' => $branch_id], ['%s'], ['%d']) !== false;
    }

    /**
     * Deletes a branch only if nothing references it, so a branch can
     * never be removed out from under groups/students that still belong
     * to it (they'd be silently orphaned otherwise).
     *
     * @return true|string true on success, or an error message string.
     */
    public static function delete_branch($branch_id) {
        global $wpdb;

        $group_count = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM " . self::T_GROUPS . " WHERE branchId = %d", $branch_id
        ));
        $student_count = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM " . self::T_STUDENTS . " WHERE branchId = %d", $branch_id
        ));

        if ($group_count > 0 || $student_count > 0) {
            return sprintf(
                'Cannot delete: %d group(s) and %d student(s) are still assigned to this branch. Reassign them first.',
                $group_count, $student_count
            );
        }

        return $wpdb->delete(self::T_BRANCHES, ['branchId' => $branch_id], ['%d']) !== false ? true : 'Delete failed.';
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

    /** The branchId a group belongs to, or null if the group doesn't exist / has none. */
    public static function get_group_branch_id($group_id) {
        global $wpdb;
        $groups = self::T_GROUPS;
        $branch_id = $wpdb->get_var($wpdb->prepare("SELECT branchId FROM {$groups} WHERE groupId = %d", $group_id));
        return $branch_id !== null ? intval($branch_id) : null;
    }

    /** The branchId a student belongs to, or null if the student doesn't exist / has none. */
    public static function get_student_branch_id($student_id) {
        global $wpdb;
        $students = self::T_STUDENTS;
        $branch_id = $wpdb->get_var($wpdb->prepare("SELECT branchId FROM {$students} WHERE studentId = %d", $student_id));
        return $branch_id !== null ? intval($branch_id) : null;
    }

    /**
     * Whether a student is currently assigned to a specific group (not just
     * assigned to *some* group). Used to authorize "remove this student"
     * actions, where the group_id being checked for ownership and the
     * group_id the student is actually being removed from must be the same
     * one - otherwise a teacher authorized for group A could remove a
     * student from group B just by posting group_id=A alongside a
     * student_id that's actually in B.
     */
    public static function student_is_in_group($student_id, $group_id) {
        global $wpdb;
        $sg = self::T_STUDENT_GROUP;
        $count = $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$sg} WHERE studentId = %d AND groupId = %d",
            $student_id, $group_id
        ));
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

    /** All students in a branch, each with their current group_id (if any). */
    public static function get_students_by_branch($branch_id) {
        global $wpdb;
        $students = self::T_STUDENTS;
        $sg       = self::T_STUDENT_GROUP;

        $students_rows = $wpdb->get_results($wpdb->prepare(
            "SELECT studentId, firstName, lastName FROM {$students} WHERE branchId = %d ORDER BY firstName ASC",
            $branch_id
        ));
        $lookup_rows = $wpdb->get_results("SELECT studentId, groupId FROM {$sg}", ARRAY_A);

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

    /** Removes a student from whatever group they're currently in (no replacement). */
    public static function remove_student_from_group($student_id) {
        global $wpdb;
        return $wpdb->delete(self::T_STUDENT_GROUP, ['studentId' => $student_id], ['%d']) !== false;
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

    /* ---------------------------------------------------------------
     * Student-facing (student dashboard)
     * ------------------------------------------------------------- */

    /**
     * Looks up a student row by WordPress user ID. Existing convention
     * across this codebase (student-profile-plugin, the password changer)
     * is that a student's WP user ID equals their studentId, so that's
     * what's used here too - not introducing a new mapping.
     */
    public static function get_student_by_user_id($user_id) {
        global $wpdb;
        $students = self::T_STUDENTS;
        $branches = self::T_BRANCHES;
        return $wpdb->get_row($wpdb->prepare("
            SELECT s.studentId, s.firstName, s.lastName, s.branchId, b.branchName
            FROM {$students} s
            LEFT JOIN {$branches} b ON s.branchId = b.branchId
            WHERE s.studentId = %d
        ", $user_id), ARRAY_A);
    }

    /** The single group a student currently belongs to, with branch info. */
    public static function get_group_for_student($student_id) {
        global $wpdb;
        $groups   = self::T_GROUPS;
        $sg       = self::T_STUDENT_GROUP;
        $days     = self::T_PROGRAM_DAY;
        return $wpdb->get_row($wpdb->prepare("
            SELECT g.groupId, g.groupName, d.day_name, d.start_time
            FROM {$sg} sg
            INNER JOIN {$groups} g ON g.groupId = sg.groupId
            LEFT JOIN {$days} d ON g.program_day_id = d.id
            WHERE sg.studentId = %d
            LIMIT 1
        ", $student_id), ARRAY_A);
    }

    /**
     * Attendance summary for one student within their current group:
     * attended/total/percentage plus a present-or-absent flag per date.
     * Uses ehAttendance.groupId directly (added in v1.0) rather than
     * reconstructing "which group was this for" from the student's
     * *current* group assignment, so this stays accurate even if a
     * student changes groups later - unlike the older report/profile
     * plugins, which predate that column and still do it the old way.
     */
    public static function get_attendance_summary_for_student($student_id, $group_id) {
        global $wpdb;
        $attendance = self::T_ATTENDANCE;

        // Every date this group had attendance taken at all (by anyone in
        // it), left-joined against this student's own record for that date.
        $records = $wpdb->get_results($wpdb->prepare("
            SELECT d.attendanceDate, CASE WHEN s.studentId IS NULL THEN 0 ELSE 1 END AS present
            FROM (
                SELECT DISTINCT attendanceDate FROM {$attendance} WHERE groupId = %d
            ) d
            LEFT JOIN {$attendance} s
                ON s.attendanceDate = d.attendanceDate
               AND s.studentId = %d
               AND s.groupId = %d
            ORDER BY d.attendanceDate DESC
        ", $group_id, $student_id, $group_id), ARRAY_A);

        $total = count($records);
        $attended = 0;
        foreach ($records as $r) {
            $attended += (int) $r['present'];
        }
        $percentage = $total > 0 ? round(($attended / $total) * 100) : 0;

        return [
            'records'    => $records,
            'total'      => $total,
            'attended'   => $attended,
            'percentage' => $percentage,
        ];
    }
}
