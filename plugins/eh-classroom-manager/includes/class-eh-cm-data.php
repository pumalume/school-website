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

    // Owned by media-scanner (IE Chapter Media Scanner), not this plugin -
    // read-only here. chapter_id on this table is the source folder NAME
    // (e.g. "chapter_03"), which is a different thing from chapter_number
    // (a plain int) even though the column name is easy to confuse with
    // T_RECORDINGS.chapter_id below, which IS a plain int. Every query in
    // this file uses chapter_number, on purpose - see the "Practice
    // recordings" section for the bug that mixing these up used to cause.
    const T_CHAPTER_IMAGES  = 'ie_chapter_images';

    const T_RECORDINGS         = 'ie_arp_audio_recordings';
    const T_CHAPTER_COMPLETION = 'ie_student_chapter_completion';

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

    /** How many groups a teacher is currently assigned to. */
    public static function count_groups_for_teacher($user_id) {
        global $wpdb;
        $gt = self::T_GROUP_TEACHERS;
        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$gt} WHERE teacherUserId = %d",
            $user_id
        ));
    }

    /* ---------------------------------------------------------------
     * Teacher accounts (Admin tab, [eh_teacher_portal])
     *
     * "Teacher" here = anyone who currently has edit_posts (the same
     * capability get_eligible_teachers() and every current_user_can(
     * 'edit_posts') gate in this plugin already check), plus anyone this
     * dashboard has previously deactivated (see deactivate_teacher() below)
     * - those accounts are demoted to 'subscriber' so they no longer show
     * up as eligible, but still need to appear here so they can be found
     * and reactivated. Plain students are always 'subscriber' with no
     * eh_cm_teacher_deactivated meta, so they never show up in this list.
     * ------------------------------------------------------------- */

    /** Every WP account this Admin tab should list, active or deactivated. */
    public static function get_all_teacher_accounts() {
        $deactivated_ids = wp_list_pluck(get_users([
            'meta_key'   => 'eh_cm_teacher_deactivated',
            'meta_value' => '1',
            'fields'     => ['ID'],
        ]), 'ID');

        $active_ids = wp_list_pluck(get_users([
            'capability' => 'edit_posts',
            'fields'     => ['ID'],
        ]), 'ID');

        $all_ids = array_unique(array_merge($active_ids, $deactivated_ids));
        if (empty($all_ids)) {
            return [];
        }

        $users = get_users([
            'include' => $all_ids,
            'orderby' => 'display_name',
            'order'   => 'ASC',
        ]);

        $accounts = [];
        foreach ($users as $u) {
            $accounts[] = [
                'ID'           => $u->ID,
                'display_name' => $u->display_name,
                'user_email'   => $u->user_email,
                'deactivated'  => in_array($u->ID, $deactivated_ids, true),
                // Administrators can teach too and so can legitimately show
                // up here via the edit_posts check above, but deactivating
                // one is never the right tool (see deactivate_teacher()) -
                // the UI hides that button for them rather than offering an
                // action the server will just reject.
                'is_admin'     => user_can($u, 'manage_options'),
                'group_count'  => self::count_groups_for_teacher($u->ID),
            ];
        }
        return $accounts;
    }

    /**
     * Creates a new staff WP account (role: 'author' - the least-privileged
     * built-in role that still grants edit_posts, which is all this plugin
     * actually needs; no reason to also hand out 'editor's edit_others_posts,
     * manage_categories, etc.). Mirrors the Student List Importer's account
     * creation approach (username = transliterated firstname.lastname,
     * auto-generated password) but is intentionally self-contained here
     * rather than calling into that plugin, which is a separate plugin that
     * may not even be active.
     *
     * @return array{ok: bool, user_id?: int, username?: string, password?: string, error?: string}
     */
    public static function create_teacher_account($first_name, $last_name, $email) {
        // $_POST values are usually strings, but a crafted request can send
        // first_name[]=x and turn this into an array - sanitize_text_field()
        // and trim() both throw a TypeError on that in PHP 8, so catch it
        // here as a normal validation failure instead of a fatal error.
        if (!is_string($first_name) || !is_string($last_name) || !is_string($email)) {
            return ['ok' => false, 'error' => 'Invalid input.'];
        }
        $first_name = sanitize_text_field($first_name);
        $last_name  = sanitize_text_field($last_name);
        $email      = sanitize_email($email);

        if ($first_name === '' || $last_name === '') {
            return ['ok' => false, 'error' => 'First and last name are required.'];
        }
        if ($email === '' || !is_email($email)) {
            return ['ok' => false, 'error' => 'A valid email address is required.'];
        }
        if (email_exists($email)) {
            return ['ok' => false, 'error' => 'That email address is already in use by another account.'];
        }

        $username = self::generate_unique_username($first_name, $last_name);
        if ($username === false) {
            return ['ok' => false, 'error' => 'Could not generate a unique username.'];
        }
        $password = wp_generate_password(12, false);

        $user_id = wp_insert_user([
            'user_login'   => $username,
            'user_pass'    => $password,
            'user_email'   => $email,
            'first_name'   => $first_name,
            'last_name'    => $last_name,
            'display_name' => trim($first_name . ' ' . $last_name),
            'nickname'     => trim($first_name . ' ' . $last_name),
            'role'         => 'author',
        ]);

        if (is_wp_error($user_id)) {
            return ['ok' => false, 'error' => $user_id->get_error_message()];
        }

        return ['ok' => true, 'user_id' => (int) $user_id, 'username' => $username, 'password' => $password];
    }

    /**
     * "firstname.lastname", transliterated/lowercased, with a numeric
     * suffix appended on collision. Same approach the Student List
     * Importer uses for students, kept as its own copy here rather than a
     * cross-plugin call - see create_teacher_account()'s docblock.
     *
     * @return string|false
     */
    public static function generate_unique_username($first_name, $last_name) {
        $map = [
            'ı' => 'i', 'İ' => 'i', 'ş' => 's', 'Ş' => 's', 'ğ' => 'g', 'Ğ' => 'g',
            'ç' => 'c', 'Ç' => 'c', 'ö' => 'o', 'Ö' => 'o', 'ü' => 'u', 'Ü' => 'u',
        ];
        $transliterate = function ($text) use ($map) {
            $text = strtr($text, $map);
            $text = function_exists('mb_strtolower') ? mb_strtolower($text, 'UTF-8') : strtolower($text);
            return preg_replace('/[^a-z0-9]+/', '', $text);
        };

        $base = trim($transliterate($first_name) . '.' . $transliterate($last_name), '.');
        if ($base === '') {
            $base = 'teacher';
        }
        if (strlen($base) > 55) {
            $base = substr($base, 0, 55);
        }

        $username = $base;
        $suffix = 1;
        while (username_exists($username)) {
            $suffix++;
            $username = $base . $suffix;
            if ($suffix > 500) {
                return false;
            }
        }
        return $username;
    }

    /**
     * "Remove a teacher" = deactivate, not delete: strips their group
     * assignments (so they immediately stop showing up anywhere attendance/
     * recordings/roster access is scoped by group) and demotes their role
     * to 'subscriber' (so every current_user_can('edit_posts') gate in this
     * plugin, including get_eligible_teachers(), now excludes them) - but
     * the WP account itself, and every historical row that references their
     * user id (ehAttendance.takenBy, ie_student_chapter_completion.
     * reviewed_by), is untouched. reactivate_teacher() below reverses this
     * exactly using the role snapshot taken here.
     *
     * @return array{ok: bool, message: string}
     */
    public static function deactivate_teacher($user_id) {
        $user = get_userdata($user_id);
        if (!$user) {
            return ['ok' => false, 'message' => 'Account not found.'];
        }
        // Administrators are staff too and can legitimately appear in this
        // list, but demoting one to 'subscriber' here would strip
        // manage_options along with everything else - a much bigger and
        // more dangerous action than "this person stopped teaching." Not
        // what this button is for.
        if (user_can($user, 'manage_options')) {
            return ['ok' => false, 'message' => "Administrators can't be deactivated from here."];
        }
        // The UI only ever offers this button for a row get_all_teacher_accounts()
        // already listed (edit_posts or already-deactivated), but the AJAX
        // handler doesn't re-check that - so re-check it here rather than
        // let an arbitrary user_id get tagged as a "teacher" by whoever
        // happens to have manage_options.
        if (!user_can($user, 'edit_posts') && !get_user_meta($user_id, 'eh_cm_teacher_deactivated', true)) {
            return ['ok' => false, 'message' => 'That account is not a teacher account.'];
        }

        global $wpdb;
        $gt = self::T_GROUP_TEACHERS;
        $wpdb->delete($gt, ['teacherUserId' => $user_id], ['%d']);

        // Snapshot their current roles exactly once, so a later reactivate
        // restores what they actually had - don't overwrite this if they're
        // somehow deactivated a second time while already deactivated.
        if (!get_user_meta($user_id, '_eh_cm_prior_roles', true)) {
            update_user_meta($user_id, '_eh_cm_prior_roles', $user->roles);
        }
        $user->set_role('subscriber');
        update_user_meta($user_id, 'eh_cm_teacher_deactivated', '1');

        return [
            'ok'      => true,
            'message' => 'Teacher deactivated: their group assignments were removed and they can no longer access teacher tools. Their account and history are unchanged.',
        ];
    }

    /** @return array{ok: bool, message: string} */
    public static function reactivate_teacher($user_id) {
        $user = get_userdata($user_id);
        if (!$user) {
            return ['ok' => false, 'message' => 'Account not found.'];
        }
        // Mirrors deactivate_teacher()'s own guards rather than trusting the
        // UI (which only ever renders a Reactivate button for a row that's
        // both flagged deactivated and not an admin). Without this, a
        // crafted request naming any other account - including a current
        // administrator - would fall through to the 'author' fallback below
        // and call set_role() on an account that was never deactivated by
        // this plugin, which for an admin target means silently stripping
        // manage_options.
        if (!get_user_meta($user_id, 'eh_cm_teacher_deactivated', true)) {
            return ['ok' => false, 'message' => 'That account is not currently deactivated.'];
        }
        if (user_can($user, 'manage_options')) {
            return ['ok' => false, 'message' => "Administrators can't be reactivated from here."];
        }

        $prior_roles = get_user_meta($user_id, '_eh_cm_prior_roles', true);
        if (empty($prior_roles) || !is_array($prior_roles)) {
            $prior_roles = ['author'];
        }
        // A role stored at deactivation time could have since been deleted
        // (a site admin renamed/removed a custom role) - get_role() returns
        // null for those, and set_role()/add_role() on an unknown role name
        // silently grants zero capabilities, which would leave this account
        // looking "reactivated" but with no access at all. Drop anything
        // that no longer exists and fall back to 'author' if that empties
        // the whole list.
        $prior_roles = array_values(array_filter($prior_roles, function ($role) {
            return get_role($role) !== null;
        }));
        if (empty($prior_roles)) {
            $prior_roles = ['author'];
        }
        $primary_role = array_shift($prior_roles);
        $user->set_role($primary_role);
        foreach ($prior_roles as $role) {
            $user->add_role($role);
        }

        delete_user_meta($user_id, 'eh_cm_teacher_deactivated');
        delete_user_meta($user_id, '_eh_cm_prior_roles');

        return [
            'ok'      => true,
            'message' => 'Teacher reactivated. Re-assign them to their groups from the "My Groups" / teacher assignment tools - group assignments are not restored automatically.',
        ];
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

    /**
     * All students in a branch, each with their current group_id and
     * group_name (both null if unassigned). group_name is included (a
     * join, not a separate lookup) so the Assign Students UI can show
     * "currently in <group>" for a student who belongs to some OTHER
     * teacher's group at this branch, without an extra query per row.
     */
    public static function get_students_by_branch($branch_id) {
        global $wpdb;
        $students = self::T_STUDENTS;
        $sg       = self::T_STUDENT_GROUP;
        $groups   = self::T_GROUPS;

        $students_rows = $wpdb->get_results($wpdb->prepare(
            "SELECT studentId, firstName, lastName FROM {$students} WHERE branchId = %d ORDER BY firstName ASC",
            $branch_id
        ));
        $lookup_rows = $wpdb->get_results("
            SELECT sg.studentId, sg.groupId, g.groupName
            FROM {$sg} sg
            LEFT JOIN {$groups} g ON g.groupId = sg.groupId
        ", ARRAY_A);

        $lookup = [];
        foreach ($lookup_rows as $row) {
            $lookup[$row['studentId']] = ['groupId' => $row['groupId'], 'groupName' => $row['groupName']];
        }
        foreach ($students_rows as $student) {
            $student->group_id   = isset($lookup[$student->studentId]) ? $lookup[$student->studentId]['groupId'] : null;
            $student->group_name = isset($lookup[$student->studentId]) ? $lookup[$student->studentId]['groupName'] : null;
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

    /**
     * Quick-glance stats for one group, for the My Groups tab: an overall
     * attendance percentage (present marks against current roster x dates
     * attendance was taken, same "row exists = present" model as
     * get_attendance_summary_for_student()) and a recording count/coverage
     * for the group's current roster. Not meant to be authoritative - the
     * dedicated attendance report and Review Recordings tab remain the
     * source of truth - this is a badge, not a report.
     */
    public static function get_group_stats($group_id) {
        global $wpdb;
        $sg         = self::T_STUDENT_GROUP;
        $attendance = self::T_ATTENDANCE;
        $rec        = self::T_RECORDINGS;

        $roster_count = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$sg} WHERE groupId = %d", $group_id
        ));

        $dates_taken = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(DISTINCT attendanceDate) FROM {$attendance} WHERE groupId = %d", $group_id
        ));
        // Only count present-marks belonging to students still on the
        // current roster, so a student who's since left the group doesn't
        // skew this above what the roster size can actually account for.
        $present_count = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$attendance} a
             INNER JOIN {$sg} sg ON sg.studentId = a.studentId
             WHERE a.groupId = %d AND sg.groupId = %d",
            $group_id, $group_id
        ));
        $attendance_percentage = ($roster_count > 0 && $dates_taken > 0)
            ? min(100, round(($present_count / ($roster_count * $dates_taken)) * 100))
            : null;

        $recording_stats = $wpdb->get_row($wpdb->prepare("
            SELECT COUNT(*) AS recording_count, COUNT(DISTINCT r.student_id) AS students_with_recordings
            FROM {$rec} r
            INNER JOIN {$sg} sg ON sg.studentId = r.student_id
            WHERE sg.groupId = %d
        ", $group_id), ARRAY_A);

        return [
            'roster_count'             => $roster_count,
            'attendance_percentage'    => $attendance_percentage,
            'recording_count'          => (int) ($recording_stats['recording_count'] ?? 0),
            'students_with_recordings' => (int) ($recording_stats['students_with_recordings'] ?? 0),
        ];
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

    /* ---------------------------------------------------------------
     * Practice recordings (a student looks at a picture, records
     * themselves saying it; a teacher reviews it)
     *
     * chapter_id in T_RECORDINGS / T_CHAPTER_COMPLETION is always a plain
     * chapter NUMBER (matches T_CHAPTER_IMAGES.chapter_number), never
     * T_CHAPTER_IMAGES.chapter_id (a folder-name string, e.g.
     * "chapter_03"). Those got mixed up in the plugins this replaced -
     * one query compared a recording's chapter number against the folder
     * name instead of the number, so a student's completed recordings
     * never matched and kept being offered again as "not yet recorded."
     * Every method below is written against chapter_number consistently,
     * on purpose, to not repeat that.
     * ------------------------------------------------------------- */

    /** Every chapter number that has at least one picture, in order. */
    public static function get_available_chapter_numbers() {
        global $wpdb;
        $images = self::T_CHAPTER_IMAGES;
        $rows = $wpdb->get_col("SELECT DISTINCT chapter_number FROM {$images} ORDER BY chapter_number ASC");
        return array_map('intval', $rows);
    }

    /** Pictures in a chapter this student has not yet recorded themselves saying. */
    public static function get_unrecorded_media_for_student($student_id, $chapter_number) {
        global $wpdb;
        $images = self::T_CHAPTER_IMAGES;
        $rec    = self::T_RECORDINGS;
        return $wpdb->get_results($wpdb->prepare("
            SELECT i.media_string, i.media_url
            FROM {$images} i
            LEFT JOIN {$rec} r
                ON r.media_string = i.media_string
               AND r.chapter_id   = i.chapter_number
               AND r.student_id   = %d
            WHERE i.chapter_number = %d
              AND r.id IS NULL
            ORDER BY i.media_string ASC
        ", $student_id, $chapter_number), ARRAY_A);
    }

    public static function count_student_chapter_recordings($student_id, $chapter_number) {
        global $wpdb;
        $rec = self::T_RECORDINGS;
        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$rec} WHERE student_id = %d AND chapter_id = %d",
            $student_id, $chapter_number
        ));
    }

    /**
     * Saves a recording. Re-recording the same picture replaces the
     * previous take (updates in place) rather than accumulating duplicate
     * rows - a student re-doing one they weren't happy with shouldn't
     * leave an old, worse take sitting in ie_arp_audio_recordings for a
     * teacher to review by mistake.
     */
    public static function save_recording($student_id, $chapter_number, $media_string, $audio_url) {
        global $wpdb;
        $rec = self::T_RECORDINGS;
        $existing_id = $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM {$rec} WHERE student_id = %d AND chapter_id = %d AND media_string = %s",
            $student_id, $chapter_number, $media_string
        ));

        $data = [
            'audio_url' => $audio_url,
            'timestamp' => current_time('mysql'),
        ];

        if ($existing_id) {
            return $wpdb->update($rec, $data, ['id' => $existing_id], ['%s', '%s'], ['%d']) !== false;
        }

        $data['student_id']   = $student_id;
        $data['chapter_id']   = $chapter_number;
        $data['media_string'] = $media_string;
        return (bool) $wpdb->insert($rec, $data, ['%s', '%s', '%d', '%d', '%s']);
    }

    /** Chapter numbers this student has at least one recording in, for "My Recordings". */
    public static function get_student_recorded_chapters($student_id) {
        global $wpdb;
        $rec = self::T_RECORDINGS;
        $rows = $wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT chapter_id FROM {$rec} WHERE student_id = %d ORDER BY chapter_id ASC",
            $student_id
        ));
        return array_map('intval', $rows);
    }

    /** A student's own recordings for one chapter, with each picture's URL for display. */
    public static function get_student_recordings_for_chapter($student_id, $chapter_number) {
        global $wpdb;
        $rec    = self::T_RECORDINGS;
        $images = self::T_CHAPTER_IMAGES;
        return $wpdb->get_results($wpdb->prepare("
            SELECT a.media_string, a.audio_url, i.media_url AS picture_url
            FROM {$rec} a
            LEFT JOIN {$images} i
                ON i.chapter_number = a.chapter_id
               AND i.media_string   = a.media_string
            WHERE a.student_id = %d AND a.chapter_id = %d
            ORDER BY a.media_string ASC
        ", $student_id, $chapter_number), ARRAY_A);
    }

    /**
     * The teacher's review (status/notes) for one of this student's
     * chapters, if one has actually been left yet - shown on the
     * student's own My Recordings tab so a review isn't a write-only
     * destination (previously: a teacher could mark a chapter reviewed
     * via the Review Recordings tab, and the student had no way to ever
     * see that - it only lived in ie_student_chapter_completion, read
     * only by teacher-side code).
     *
     * Looked up against the student's CURRENT group - ehStudentsGroup
     * keeps no history, and a review row is keyed by student+chapter+
     * group (see save_completion_review()) - so this is the same
     * scoping a teacher already sees on the Review Recordings side, not
     * a new limitation. In the rare case a student changed groups after
     * a review was left, that old review stops surfacing here, exactly
     * as it would stop surfacing for a teacher browsing by group too.
     *
     * @return array{completion_status: string, teacher_notes: string, reviewed_date: ?string, reviewed_by_name: ?string}|null
     *   null if the student has no current group, or nothing has been
     *   reviewed yet - callers should treat null as "don't show anything"
     *   rather than defaulting to an "incomplete" status, since most
     *   chapters simply haven't been looked at by a teacher yet and
     *   showing an "incomplete" badge for that would read as a mark
     *   against the student rather than "not reviewed yet."
     */
    public static function get_student_chapter_review($student_id, $chapter_number) {
        global $wpdb;
        $sg = self::T_STUDENT_GROUP;
        $group_id = $wpdb->get_var($wpdb->prepare(
            "SELECT groupId FROM {$sg} WHERE studentId = %d",
            $student_id
        ));
        if (!$group_id) {
            return null;
        }

        $comp = self::T_CHAPTER_COMPLETION;
        $review = $wpdb->get_row($wpdb->prepare("
            SELECT c.completion_status, c.teacher_notes, c.reviewed_date, u.display_name AS reviewed_by_name
            FROM {$comp} c
            LEFT JOIN {$wpdb->users} u ON u.ID = c.reviewed_by
            WHERE c.student_id = %d AND c.chapter_id = %d AND c.group_id = %d
        ", $student_id, $chapter_number, (int) $group_id), ARRAY_A);

        return $review ?: null;
    }

    /* ---------------------------------------------------------------
     * Teacher/admin review of recordings
     * ------------------------------------------------------------- */

    /**
     * Groups this user may review recordings for: same scoping as
     * get_groups_for_user() (an admin sees every group, a teacher only
     * their own), further filtered to groups that actually have at least
     * one recording, so a teacher isn't shown a pile of empty groups.
     */
    public static function get_reviewable_groups($user_id) {
        $groups = self::get_groups_for_user($user_id);
        if (empty($groups)) {
            return [];
        }
        global $wpdb;
        $sg  = self::T_STUDENT_GROUP;
        $rec = self::T_RECORDINGS;
        $group_ids = array_map('intval', wp_list_pluck($groups, 'groupId'));
        $placeholders = implode(',', array_fill(0, count($group_ids), '%d'));
        $with_recordings = $wpdb->get_col($wpdb->prepare("
            SELECT DISTINCT sg.groupId
            FROM {$sg} sg
            INNER JOIN {$rec} r ON r.student_id = sg.studentId
            WHERE sg.groupId IN ({$placeholders})
        ", $group_ids));
        $with_recordings = array_map('intval', $with_recordings);
        return array_values(array_filter($groups, function ($g) use ($with_recordings) {
            return in_array((int) $g['groupId'], $with_recordings, true);
        }));
    }

    /** Chapter numbers with at least one recording among a group's current students. */
    public static function get_chapters_with_recordings_for_group($group_id) {
        global $wpdb;
        $sg  = self::T_STUDENT_GROUP;
        $rec = self::T_RECORDINGS;
        $rows = $wpdb->get_col($wpdb->prepare("
            SELECT DISTINCT r.chapter_id
            FROM {$rec} r
            INNER JOIN {$sg} sg ON sg.studentId = r.student_id
            WHERE sg.groupId = %d
            ORDER BY r.chapter_id ASC
        ", $group_id));
        return array_map('intval', $rows);
    }

    /** Students in a group with recordings for a chapter, plus their review status. */
    public static function get_students_with_recordings($group_id, $chapter_number) {
        global $wpdb;
        $students = self::T_STUDENTS;
        $sg       = self::T_STUDENT_GROUP;
        $rec      = self::T_RECORDINGS;
        $comp     = self::T_CHAPTER_COMPLETION;
        return $wpdb->get_results($wpdb->prepare("
            SELECT
                s.studentId, s.firstName, s.lastName,
                COUNT(r.id) AS recordingCount,
                COALESCE(c.completion_status, 'incomplete') AS completion_status
            FROM {$students} s
            INNER JOIN {$sg} sg ON sg.studentId = s.studentId
            INNER JOIN {$rec} r ON r.student_id = s.studentId AND r.chapter_id = %d
            LEFT JOIN {$comp} c
                ON c.student_id = s.studentId AND c.chapter_id = %d AND c.group_id = sg.groupId
            WHERE sg.groupId = %d
            GROUP BY s.studentId, s.firstName, s.lastName, c.completion_status
            ORDER BY s.firstName ASC, s.lastName ASC
        ", $chapter_number, $chapter_number, $group_id), ARRAY_A);
    }

    /** One student's recordings for one chapter (for the teacher review screen) plus the current review, if any. */
    public static function get_chapter_review_data($student_id, $chapter_number, $group_id) {
        global $wpdb;
        $recordings = self::get_student_recordings_for_chapter($student_id, $chapter_number);

        $comp = self::T_CHAPTER_COMPLETION;
        $review = $wpdb->get_row($wpdb->prepare("
            SELECT c.completion_status, c.teacher_notes, c.reviewed_date, u.display_name AS reviewed_by_name
            FROM {$comp} c
            LEFT JOIN {$wpdb->users} u ON u.ID = c.reviewed_by
            WHERE c.student_id = %d AND c.chapter_id = %d AND c.group_id = %d
        ", $student_id, $chapter_number, $group_id), ARRAY_A);

        if (!$review) {
            $review = [
                'completion_status' => 'incomplete',
                'teacher_notes'     => '',
                'reviewed_date'     => null,
                'reviewed_by_name'  => null,
            ];
        }

        return ['recordings' => $recordings, 'review' => $review];
    }

    public static function save_completion_review($student_id, $chapter_number, $group_id, $status, $notes, $reviewer_id) {
        global $wpdb;
        $comp = self::T_CHAPTER_COMPLETION;
        $existing_id = $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM {$comp} WHERE student_id = %d AND chapter_id = %d AND group_id = %d",
            $student_id, $chapter_number, $group_id
        ));

        $data = [
            'completion_status' => $status,
            'teacher_notes'     => $notes,
            'reviewed_by'       => $reviewer_id,
            'reviewed_date'     => current_time('mysql'),
        ];

        if ($existing_id) {
            return $wpdb->update($comp, $data, ['id' => $existing_id]) !== false;
        }

        $data['student_id'] = $student_id;
        $data['chapter_id'] = $chapter_number;
        $data['group_id']   = $group_id;
        return (bool) $wpdb->insert($comp, $data);
    }

    /** Deletes one recording (DB row only - the caller is responsible for the file on disk). */
    public static function delete_recording($student_id, $chapter_number, $media_string) {
        global $wpdb;
        $rec = self::T_RECORDINGS;
        return $wpdb->delete($rec, [
            'student_id'   => $student_id,
            'chapter_id'   => $chapter_number,
            'media_string' => $media_string,
        ], ['%d', '%d', '%s']) !== false;
    }

    /** Deletes every recording (and completion review) a student has for one chapter. */
    public static function delete_student_chapter_recordings($student_id, $chapter_number) {
        global $wpdb;
        $rec  = self::T_RECORDINGS;
        $comp = self::T_CHAPTER_COMPLETION;
        $deleted = $wpdb->delete($rec, ['student_id' => $student_id, 'chapter_id' => $chapter_number], ['%d', '%d']);
        $wpdb->delete($comp, ['student_id' => $student_id, 'chapter_id' => $chapter_number], ['%d', '%d']);
        return (int) $deleted;
    }

    /**
     * Deletes every recording (and completion review) for every student
     * currently in a group, for one chapter. Returns the affected
     * student ids so the caller can also clean up files on disk (one
     * folder per student per chapter - see class-eh-cm-practice.php).
     */
    public static function delete_group_chapter_recordings($group_id, $chapter_number) {
        global $wpdb;
        $sg   = self::T_STUDENT_GROUP;
        $rec  = self::T_RECORDINGS;
        $comp = self::T_CHAPTER_COMPLETION;

        $student_ids = $wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT r.student_id FROM {$rec} r
             INNER JOIN {$sg} sg ON sg.studentId = r.student_id
             WHERE sg.groupId = %d AND r.chapter_id = %d",
            $group_id, $chapter_number
        ));
        $student_ids = array_map('intval', $student_ids);
        if (empty($student_ids)) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($student_ids), '%d'));
        $wpdb->query($wpdb->prepare(
            "DELETE FROM {$rec} WHERE chapter_id = %d AND student_id IN ({$placeholders})",
            array_merge([$chapter_number], $student_ids)
        ));
        $wpdb->query($wpdb->prepare(
            "DELETE FROM {$comp} WHERE chapter_id = %d AND student_id IN ({$placeholders})",
            array_merge([$chapter_number], $student_ids)
        ));

        return $student_ids;
    }

    /** Every WP user id (= studentId) currently assigned to a branch. */
    public static function get_student_ids_for_branch($branch_id) {
        global $wpdb;
        $students = self::T_STUDENTS;
        $rows = $wpdb->get_col($wpdb->prepare("SELECT studentId FROM {$students} WHERE branchId = %d", $branch_id));
        return array_map('intval', $rows);
    }

    public static function get_all_student_ids() {
        global $wpdb;
        $students = self::T_STUDENTS;
        $rows = $wpdb->get_col("SELECT studentId FROM {$students}");
        return array_map('intval', $rows);
    }

    /**
     * Counts what a "season reset" would affect, without changing
     * anything - used to show the admin exactly what they're about to
     * clear before they have to type the confirmation phrase.
     */
    public static function get_recording_reset_stats(array $student_ids) {
        global $wpdb;
        $rec = self::T_RECORDINGS;
        if (empty($student_ids)) {
            return ['recordings' => 0, 'students' => 0, 'chapters' => 0];
        }
        $placeholders = implode(',', array_fill(0, count($student_ids), '%d'));
        $row = $wpdb->get_row($wpdb->prepare("
            SELECT COUNT(*) AS recordings,
                   COUNT(DISTINCT student_id) AS students,
                   COUNT(DISTINCT chapter_id) AS chapters
            FROM {$rec}
            WHERE student_id IN ({$placeholders})
        ", $student_ids), ARRAY_A);
        return [
            'recordings' => (int) ($row['recordings'] ?? 0),
            'students'   => (int) ($row['students'] ?? 0),
            'chapters'   => (int) ($row['chapters'] ?? 0),
        ];
    }

    /**
     * The actual "season reset" delete - every recording and completion
     * review for the given student ids. DB rows only; the caller (the
     * admin-only season reset tool) is responsible for also removing the
     * matching files on disk, since this class has no knowledge of the
     * upload directory. Wrapped in a transaction so a mid-way failure
     * doesn't leave the two tables inconsistent with each other.
     *
     * @return int number of recording rows deleted
     */
    public static function delete_recordings_for_students(array $student_ids) {
        global $wpdb;
        if (empty($student_ids)) {
            return 0;
        }
        $rec  = self::T_RECORDINGS;
        $comp = self::T_CHAPTER_COMPLETION;
        $placeholders = implode(',', array_fill(0, count($student_ids), '%d'));

        $wpdb->query('START TRANSACTION');
        $deleted = $wpdb->query($wpdb->prepare("DELETE FROM {$rec} WHERE student_id IN ({$placeholders})", $student_ids));
        $wpdb->query($wpdb->prepare("DELETE FROM {$comp} WHERE student_id IN ({$placeholders})", $student_ids));
        $wpdb->query('COMMIT');

        return (int) $deleted;
    }
}
