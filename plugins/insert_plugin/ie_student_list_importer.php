<?php
/*
Plugin Name: EH Student List Importer
Description: Imports the currently-enrolled student roster for a selected branch from a CSV exported from the Google Sheet master list, creating a WordPress login account for any brand-new student. Supports add/update or a branch-scoped full replace, with a dry run and a pre-flight impact report.
Version: 1.2
Author: Spencer Rhein
*/

if (!defined('ABSPATH')) exit;

define('EH_SLI_CAP', 'manage_options');
define('EH_SLI_MAX_BYTES', 5 * 1024 * 1024);
define('EH_SLI_TRANSIENT_TTL', 15 * MINUTE_IN_SECONDS);
// How long a freshly-generated batch of student passwords stays downloadable
// after an import. Short-lived and one-time-download on purpose - see
// eh_sli_maybe_send_new_accounts_csv().
define('EH_SLI_NEW_ACCOUNTS_TTL', 15 * MINUTE_IN_SECONDS);
// The WordPress role given to every new student account. 'subscriber' is
// WordPress's own lowest-privilege built-in role (just the 'read'
// capability - no wp-admin access, no editing anything). If this site ever
// defines its own dedicated "Student" role, change this one constant rather
// than hunting through the file.
define('EH_SLI_STUDENT_ROLE', 'subscriber');

define('EH_SLI_TABLE_STUDENTS', 'ehStudents');
define('EH_SLI_TABLE_GROUPS', 'ehStudentsGroup');
define('EH_SLI_TABLE_ATTENDANCE', 'ehAttendance');
define('EH_SLI_TABLE_BRANCHES', 'ehBranches');

/**
 * Header aliases -> canonical field. Matching is case-insensitive and ignores
 * spaces/underscores, so "Student ID", "student_id" and "studentid" all work.
 * Turkish column names are included because the sheet is maintained in Turkish.
 */
function eh_sli_header_map() {
    return [
        'studentid'  => 'student_id',
        'id'         => 'student_id',
        'ogrencino'  => 'student_id',
        'firstname'  => 'first_name',
        'first'      => 'first_name',
        'ad'         => 'first_name',
        'isim'       => 'first_name',
        'lastname'   => 'last_name',
        'last'       => 'last_name',
        'surname'    => 'last_name',
        'soyad'      => 'last_name',
        'soyisim'    => 'last_name',
    ];
}

function eh_sli_transient_key() {
    return 'eh_sli_pending_' . get_current_user_id();
}

function eh_sli_new_accounts_transient_key() {
    return 'eh_sli_new_accounts_' . get_current_user_id();
}

/* -------------------------------------------------------------------------
 * Branches
 *
 * This importer is deliberately independent of the EH Classroom Manager
 * plugin's classes (it only needs the ehBranches table, which that plugin's
 * migration creates) - it reads the table directly via $wpdb rather than
 * calling EH_CM_Data, so this page still works even if plugin load order
 * ever changes. If the table doesn't exist yet, eh_sli_get_branches()
 * returns null (distinct from an empty array) so the UI can tell the two
 * cases apart.
 * ---------------------------------------------------------------------- */

function eh_sli_branches_table_exists() {
    global $wpdb;
    return (bool) $wpdb->get_var($wpdb->prepare(
        'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s',
        DB_NAME, EH_SLI_TABLE_BRANCHES
    ));
}

function eh_sli_get_branches() {
    global $wpdb;
    if (!eh_sli_branches_table_exists()) {
        return null;
    }
    return $wpdb->get_results('SELECT branchId, branchName FROM ' . EH_SLI_TABLE_BRANCHES . ' ORDER BY branchName ASC', ARRAY_A);
}

function eh_sli_branch_exists($branch_id) {
    global $wpdb;
    if (!$branch_id || !eh_sli_branches_table_exists()) {
        return false;
    }
    return (bool) $wpdb->get_var($wpdb->prepare(
        'SELECT COUNT(*) FROM ' . EH_SLI_TABLE_BRANCHES . ' WHERE branchId = %d', $branch_id
    ));
}

/* -------------------------------------------------------------------------
 * Student login accounts
 *
 * A student's studentId IS their WordPress user ID (an existing convention
 * from student-profile-plugin and the password-changer tool, also relied on
 * by eh-classroom-manager's student dashboard). ehStudents.studentId isn't
 * a database auto-increment column though, so every insert needs an
 * explicit id up front - historically that came straight from the CSV's
 * own id column, but WordPress account IDs are assigned by WordPress
 * itself, not chosen by a plugin. So for a brand-new student, this creates
 * their WP account FIRST and uses whatever ID WordPress assigns as their
 * studentId; the CSV's own id (if it had one) is kept separately in
 * ehStudents.externalId purely as a reference back to the source sheet,
 * never as a lookup key.
 *
 * This also self-heals a gap you may have hit before: a student who
 * already has an ehStudents row but no matching WP account (their
 * studentId is fixed, since it's referenced by ehStudentsGroup/
 * ehAttendance, so their account has to be created with that *exact*
 * pre-existing id - wp_insert_user() can't do that, so
 * eh_sli_create_wp_account_with_id() writes to wp_users directly for that
 * one case). That self-heal only fires when the existing studentId is
 * actually a plausible WP user id (see eh_sli_looks_like_wp_user_id()) -
 * older rows from before this convention can hold non-numeric ids (e.g.
 * AppSheet's UNIQUEID() hex), which get flagged for manual handling
 * instead of being forced into an account id that isn't really theirs.
 * ---------------------------------------------------------------------- */

/**
 * Intentionally mirrors eh-student-password-changer-plugin's word list and
 * two-word-password algorithm exactly, so newly generated passwords look
 * and feel the same as that tool's. Not shared code, on purpose: these are
 * two independently-activatable WordPress plugins, and declaring the same
 * global function name in both would fatal-error the site the instant both
 * are active together (which they normally are here) - so this needs its
 * own name and its own copy. If the word list in the password-changer
 * plugin ever changes, update this one to match by hand.
 */
function eh_sli_password_word_list() {
    return ['soft', 'pink', 'fast', 'blue', 'green', 'happy', 'sun', 'rabbit', 'tree', 'cloud', 'sunny', 'star', 'moon', 'river', 'wind', 'fire', 'sky', 'stone', 'leaf', 'rain'];
}

function eh_sli_generate_password() {
    $words = eh_sli_password_word_list();
    return $words[array_rand($words)] . $words[array_rand($words)];
}

/** Turkish characters -> their closest ASCII letter, for building usernames. */
function eh_sli_transliterate_for_username($text) {
    $map = [
        'ı' => 'i', 'İ' => 'i', 'ş' => 's', 'Ş' => 's', 'ğ' => 'g', 'Ğ' => 'g',
        'ç' => 'c', 'Ç' => 'c', 'ö' => 'o', 'Ö' => 'o', 'ü' => 'u', 'Ü' => 'u',
    ];
    $text = strtr($text, $map);
    $text = function_exists('mb_strtolower') ? mb_strtolower($text, 'UTF-8') : strtolower($text);
    return preg_replace('/[^a-z0-9]+/', '', $text);
}

/**
 * "firstname.lastname", lowercased and transliterated, with a numeric
 * suffix appended if that's already taken. Returns false in the
 * (extremely unlikely) case of 500 consecutive collisions, so a caller
 * never loops forever.
 */
function eh_sli_generate_username($first_name, $last_name) {
    $first = eh_sli_transliterate_for_username($first_name);
    $last  = eh_sli_transliterate_for_username($last_name);
    $base  = trim($first . '.' . $last, '.');
    if ($base === '') {
        $base = 'student';
    }

    // wp_users.user_login is varchar(60). eh_sli_transliterate_for_username()
    // already strips everything down to plain [a-z0-9], so a plain strlen()
    // is safe here (no multi-byte characters can survive it). Leave
    // headroom for the numeric collision suffix below so a long compound
    // name can never produce a username MySQL would silently truncate -
    // that would desync the credentials CSV from what's actually stored.
    $max_base_len = 55;
    if (strlen($base) > $max_base_len) {
        $base = substr($base, 0, $max_base_len);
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
 * Creates a brand-new WP account with an auto-assigned ID - the normal,
 * safe path (plain wp_insert_user()), used for a student with no
 * ehStudents row yet. The caller uses the returned user_id as that
 * student's new studentId.
 *
 * @return array{ok: bool, user_id?: int, username?: string, password?: string, error?: string}
 */
function eh_sli_create_wp_account_auto($first_name, $last_name) {
    $username = eh_sli_generate_username($first_name, $last_name);
    if ($username === false) {
        return ['ok' => false, 'error' => 'Could not generate a unique username.'];
    }
    $password = eh_sli_generate_password();

    $user_id = wp_insert_user([
        'user_login'   => $username,
        'user_pass'    => $password,
        'first_name'   => $first_name,
        'last_name'    => $last_name,
        'display_name' => trim($first_name . ' ' . $last_name),
        'nickname'     => trim($first_name . ' ' . $last_name),
        'role'         => EH_SLI_STUDENT_ROLE,
    ]);

    if (is_wp_error($user_id)) {
        return ['ok' => false, 'error' => $user_id->get_error_message()];
    }

    return ['ok' => true, 'user_id' => (int) $user_id, 'username' => $username, 'password' => $password];
}

/**
 * Creates a WP account with a SPECIFIC, pre-determined ID - only for
 * backfilling an account onto a student who already exists in ehStudents
 * (their studentId is fixed, referenced elsewhere) but has no WP account.
 * wp_insert_user() has no way to choose a new user's ID (passing 'ID' to
 * it only ever means "update this existing user"), so this writes to
 * wp_users directly instead, then uses WP_User::set_role() and the normal
 * user meta functions for everything else - so the resulting account is
 * set up exactly like one wp_insert_user() would have created, just with
 * an id we picked rather than one WordPress auto-assigned.
 *
 * Caller MUST have already confirmed get_userdata($student_id) is false.
 * Runs on the same $wpdb connection as the caller's transaction, so if
 * that transaction later rolls back, this account creation rolls back
 * with it too (relies on wp_users/wp_usermeta being InnoDB, which is the
 * case on any modern WordPress install).
 *
 * @return array{ok: bool, username?: string, password?: string, error?: string}
 */
function eh_sli_create_wp_account_with_id($student_id, $first_name, $last_name) {
    global $wpdb;

    $username = eh_sli_generate_username($first_name, $last_name);
    if ($username === false) {
        return ['ok' => false, 'error' => 'Could not generate a unique username.'];
    }
    $password = eh_sli_generate_password();

    $inserted = $wpdb->insert($wpdb->users, [
        'ID'              => $student_id,
        'user_login'      => $username,
        'user_pass'       => wp_hash_password($password),
        'user_nicename'   => sanitize_title($username),
        'user_email'      => '',
        'user_registered' => current_time('mysql', true),
        'display_name'    => trim($first_name . ' ' . $last_name),
    ], ['%d', '%s', '%s', '%s', '%s', '%s', '%s']);

    if ($inserted === false) {
        return ['ok' => false, 'error' => 'Could not create the account (' . $wpdb->last_error . ').'];
    }

    update_user_meta($student_id, 'first_name', $first_name);
    update_user_meta($student_id, 'last_name', $last_name);
    update_user_meta($student_id, 'nickname', trim($first_name . ' ' . $last_name));
    (new WP_User($student_id))->set_role(EH_SLI_STUDENT_ROLE);

    clean_user_cache($student_id);
    do_action('user_register', $student_id);

    return ['ok' => true, 'username' => $username, 'password' => $password];
}

/**
 * The self-healing check: if $student_id (an existing ehStudents row)
 * has no WP account yet, creates one. Returns null when there was nothing
 * to do (an account already exists), otherwise the create-result array.
 */
function eh_sli_ensure_account_for_existing_student($student_id, $first_name, $last_name) {
    if (get_userdata($student_id)) {
        return null;
    }
    return eh_sli_create_wp_account_with_id($student_id, $first_name, $last_name);
}

/**
 * True only when $value is a clean positive-integer string ("47"), i.e.
 * something that could plausibly BE a WordPress user id. studentId is
 * stored as an opaque string (see eh_sli_parse_csv()) and can still hold
 * pre-this-feature legacy values, including AppSheet UNIQUEID() hex
 * strings like "5f3a9c2b" - those are NOT valid wp_users.ID values.
 * (int) casting one silently truncates it at the first non-digit (e.g.
 * "5f3a9c2b" -> 5), which could force-create or "self-heal" an account
 * onto a completely unrelated, already-existing user id. Callers must
 * check this before treating a studentId as a WP user id.
 */
function eh_sli_looks_like_wp_user_id($value) {
    return is_string($value) && preg_match('/^[1-9][0-9]*$/', $value) === 1;
}

/* -------------------------------------------------------------------------
 * Admin menu
 * ---------------------------------------------------------------------- */

// The CSV download must run before any admin HTML is emitted, otherwise the
// Content-Disposition header arrives after output has already started.
add_action('admin_init', 'eh_sli_maybe_send_backup');
function eh_sli_maybe_send_backup() {
    if (!isset($_GET['page'], $_GET['eh_sli_backup']) || $_GET['page'] !== 'eh-student-list-importer') {
        return;
    }
    if (!current_user_can(EH_SLI_CAP)) {
        wp_die('You do not have permission to export the student list.');
    }
    check_admin_referer('eh_sli_backup');
    eh_sli_send_backup_csv();
}

/**
 * The one-time credentials download that follows an import which created
 * new student accounts. Reads from a short-lived transient (set by
 * eh_sli_handle_apply() right after the import runs) and deletes it
 * immediately after reading - so this link only ever works once, and
 * plaintext passwords don't sit around retrievable after that.
 */
add_action('admin_init', 'eh_sli_maybe_send_new_accounts_csv');
function eh_sli_maybe_send_new_accounts_csv() {
    if (!isset($_GET['page'], $_GET['eh_sli_new_accounts']) || $_GET['page'] !== 'eh-student-list-importer') {
        return;
    }
    if (!current_user_can(EH_SLI_CAP)) {
        wp_die('You do not have permission to export student credentials.');
    }
    check_admin_referer('eh_sli_new_accounts');

    $key = eh_sli_new_accounts_transient_key();
    $accounts = get_transient($key);

    if (empty($accounts)) {
        wp_die('This credentials link has expired or was already used. Run the import again to generate a new one.');
    }

    // Build the CSV fully in memory FIRST, and only delete the transient
    // once that's succeeded - so if something goes wrong while building it
    // (should never happen, but this is the only copy of these passwords),
    // the credentials aren't lost. Only after this point do we start
    // sending output.
    $csv = eh_sli_build_new_accounts_csv($accounts);
    delete_transient($key);
    eh_sli_send_new_accounts_csv($csv);
}

add_action('admin_menu', 'eh_sli_register_page');
function eh_sli_register_page() {
    add_management_page(
        'Student List Importer',
        'Student List Importer',
        EH_SLI_CAP,
        'eh-student-list-importer',
        'eh_sli_render_page'
    );
}

/* -------------------------------------------------------------------------
 * CSV parsing
 * ---------------------------------------------------------------------- */

/**
 * Read an uploaded CSV into canonical rows.
 *
 * Handles UTF-8 BOMs and both comma and semicolon delimiters - Excel in a
 * Turkish locale exports semicolon-separated files, which would otherwise
 * parse as a single unusable column.
 *
 * @return array{rows: array, errors: array, headers: array, delimiter: string}
 */
function eh_sli_parse_csv($path) {
    $result = ['rows' => [], 'errors' => [], 'headers' => [], 'delimiter' => ','];

    $handle = fopen($path, 'r');
    if (!$handle) {
        $result['errors'][] = 'Could not open the uploaded file.';
        return $result;
    }

    $first_line = fgets($handle);
    if ($first_line === false) {
        fclose($handle);
        $result['errors'][] = 'The file is empty.';
        return $result;
    }

    // Strip a UTF-8 BOM so the first header does not come through as "\xEF\xBB\xBFid".
    $first_line = preg_replace('/^\xEF\xBB\xBF/', '', $first_line);
    $delimiter = (substr_count($first_line, ';') > substr_count($first_line, ',')) ? ';' : ',';
    $result['delimiter'] = $delimiter;

    $raw_headers = str_getcsv(rtrim($first_line, "\r\n"), $delimiter);
    $map = eh_sli_header_map();
    $columns = [];
    foreach ($raw_headers as $index => $header) {
        $key = strtolower(preg_replace('/[\s_\-]+/', '', trim($header)));
        $result['headers'][] = $header;
        if (isset($map[$key])) {
            $columns[$map[$key]] = $index;
        }
    }

    if (!isset($columns['first_name'])) {
        fclose($handle);
        $result['errors'][] = 'No first-name column found. Expected one of: first_name, firstName, first, ad, isim. '
            . 'Found: ' . implode(', ', array_map('esc_html', $raw_headers));
        return $result;
    }

    $line_no = 1;
    while (($data = fgetcsv($handle, 0, $delimiter)) !== false) {
        $line_no++;

        // Skip blank spacer rows - the master list has them.
        if (count(array_filter($data, function ($v) { return trim((string) $v) !== ''; })) === 0) {
            continue;
        }

        $first = isset($columns['first_name']) ? trim((string) ($data[$columns['first_name']] ?? '')) : '';
        $last  = isset($columns['last_name'])  ? trim((string) ($data[$columns['last_name']]  ?? '')) : '';
        $rawid = isset($columns['student_id']) ? trim((string) ($data[$columns['student_id']] ?? '')) : '';

        if ($first === '' && $last === '') {
            continue;
        }
        if ($first === '') {
            $result['errors'][] = "Line {$line_no}: missing first name - skipped.";
            continue;
        }

        // studentId is treated as an opaque string, so AppSheet UNIQUEID() hex
        // values and the legacy integer ids can live in the same column.
        $student_id = ($rawid !== '') ? $rawid : null;

        $result['rows'][] = [
            'student_id' => $student_id,
            'first_name' => $first,
            'last_name'  => $last,
            'line'       => $line_no,
        ];
    }
    fclose($handle);

    if (!$result['rows'] && !$result['errors']) {
        $result['errors'][] = 'No usable rows found in the file.';
    }
    return $result;
}

/* -------------------------------------------------------------------------
 * Impact reporting
 * ---------------------------------------------------------------------- */

/**
 * Work out what applying these rows to a given branch would actually do,
 * without changing anything.
 *
 * Matching existing students by id or name is done GLOBALLY (across all
 * branches), because studentId is a global unique key and the same student
 * could already exist under a different branch (e.g. a real transfer, or a
 * correction). A matched existing student who currently belongs to a
 * different branch is flagged separately as "will_transfer_in" so that
 * isn't silent.
 *
 * Every row that doesn't match an existing student now results in a new
 * WP login account being created (their studentId comes from that account,
 * not from the CSV - see the "Student login accounts" section above), so
 * there's no more "unusable" case for a missing id - will_insert covers
 * every new student, with or without a source id in the file.
 *
 * "replace" mode only ever deletes/reports on students already in THIS
 * branch - other branches' rosters are never touched by an import.
 */
function eh_sli_impact($rows, $mode, $branch_id) {
    global $wpdb;

    $existing_rows = $wpdb->get_results(
        'SELECT studentId, firstName, lastName, branchId FROM ' . EH_SLI_TABLE_STUDENTS,
        ARRAY_A
    );

    $existing_ids = [];
    $existing_by_name = [];
    $branch_student_ids = [];
    foreach ($existing_rows as $row) {
        $sid = (string) $row['studentId'];
        $existing_ids[] = $sid;
        $existing_by_name[eh_sli_name_key($row['firstName'], $row['lastName'])] = $sid;
        if ((int) $row['branchId'] === (int) $branch_id) {
            $branch_student_ids[] = $sid;
        }
    }

    $incoming_ids = [];
    $rows_without_id = 0;
    $insert = $update = $transferred_in = 0;

    foreach ($rows as $row) {
        $matched_id = null;

        if ($row['student_id'] !== null) {
            $sid = (string) $row['student_id'];
            $incoming_ids[] = $sid;
            if (in_array($sid, $existing_ids, true)) {
                $matched_id = $sid;
            }
        } else {
            $rows_without_id++;
            $key = eh_sli_name_key($row['first_name'], $row['last_name']);
            if (isset($existing_by_name[$key])) {
                $matched_id = $existing_by_name[$key];
            }
        }

        if ($matched_id !== null) {
            $update++;
            if (!in_array($matched_id, $branch_student_ids, true)) {
                $transferred_in++;
            }
        } else {
            $insert++;
        }
    }

    $impact = [
        'incoming'            => count($rows),
        'existing_in_branch'  => count($branch_student_ids),
        'will_insert'         => $insert,
        'will_update'         => $update,
        'will_transfer_in'    => $transferred_in,
        'rows_without_id'     => $rows_without_id,
        'orphan_attendance'   => 0,
        'orphan_groups'       => 0,
        'deleted_students'    => 0,
        'permanently_removed' => 0,
    ];

    if ($mode !== 'replace') {
        return $impact;
    }

    // Replace mode: this branch's current students are deleted, then the
    // file is loaded. Anyone currently in the branch but NOT present in the
    // incoming file is permanently removed (not just deleted-then-reinserted),
    // and that's what would orphan their attendance/group rows.
    $incoming_unique = array_values(array_unique($incoming_ids));
    $ids_gone = array_values(array_diff($branch_student_ids, $incoming_unique));

    $impact['deleted_students']    = count($branch_student_ids);
    $impact['permanently_removed'] = count($ids_gone);
    $impact['orphan_attendance']   = eh_sli_count_orphans(EH_SLI_TABLE_ATTENDANCE, $ids_gone);
    $impact['orphan_groups']       = eh_sli_count_orphans(EH_SLI_TABLE_GROUPS, $ids_gone);

    return $impact;
}

/** Counts rows in $table referencing one of the given (permanently removed) student ids. */
function eh_sli_count_orphans($table, array $gone_ids) {
    global $wpdb;

    if (!$gone_ids) {
        return 0;
    }

    $placeholders = implode(',', array_fill(0, count($gone_ids), '%s'));
    $sql = $wpdb->prepare(
        "SELECT COUNT(*) FROM `{$table}` WHERE studentId IN ({$placeholders})",
        $gone_ids
    );
    return (int) $wpdb->get_var($sql);
}

function eh_sli_name_key($first, $last) {
    // Turkish-aware-ish folding: mb_strtolower handles the accented characters,
    // which plain strtolower would leave untouched.
    $raw = trim($first) . '|' . trim($last);
    return function_exists('mb_strtolower') ? mb_strtolower($raw, 'UTF-8') : strtolower($raw);
}

/**
 * Storage engine of a table. Rollback only works on InnoDB - on MyISAM a failed
 * import cannot be undone, and the UI says so rather than implying safety.
 */
function eh_sli_table_engine($table) {
    global $wpdb;
    $engine = $wpdb->get_var($wpdb->prepare(
        'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s',
        $table
    ));
    return $engine ? strtoupper($engine) : 'UNKNOWN';
}

/**
 * Whether a rollback of eh_sli_apply()'s transaction would also undo any WP
 * accounts it created. True on any normal modern WordPress install (WP core
 * itself has required InnoDB since the 4.2 emoji migration) - checked
 * explicitly rather than assumed, since eh_sli_apply() relies on it.
 */
function eh_sli_wp_accounts_are_transactional() {
    global $wpdb;
    return eh_sli_table_engine($wpdb->users) === 'INNODB' && eh_sli_table_engine($wpdb->usermeta) === 'INNODB';
}

/* -------------------------------------------------------------------------
 * Applying the import
 * ---------------------------------------------------------------------- */

function eh_sli_apply($rows, $mode, $branch_id) {
    global $wpdb;

    $summary = ['inserted' => 0, 'updated' => 0, 'deleted' => 0, 'failed' => 0, 'errors' => [], 'new_accounts' => []];

    // WP user ids touched by account creation this run, tracked so that if
    // we roll back below, we can also bust any persistent object-cache
    // entries a hook (e.g. something on user_register) may have populated
    // for them mid-transaction - otherwise a site with a persistent cache
    // (Redis/Memcached) could keep serving a cached "this user exists" hit
    // for an account that the ROLLBACK just erased from the database,
    // permanently blocking a legitimate self-heal retry.
    $touched_user_ids = [];

    $wpdb->query('START TRANSACTION');

    try {
        if ($mode === 'replace') {
            // Scoped to this branch only - other branches' students are
            // never touched by an import.
            $deleted = $wpdb->delete(EH_SLI_TABLE_STUDENTS, ['branchId' => $branch_id], ['%d']);
            if ($deleted === false) {
                throw new Exception('Failed to clear the existing branch roster.');
            }
            $summary['deleted'] = (int) $deleted;
        }

        // Built fresh (and in both modes) so matching reflects the state
        // right before this loop - including, in replace mode, the delete
        // that just ran above.
        $existing_by_name = [];
        foreach ($wpdb->get_results('SELECT studentId, firstName, lastName FROM ' . EH_SLI_TABLE_STUDENTS) as $row) {
            $existing_by_name[eh_sli_name_key($row->firstName, $row->lastName)] = (string) $row->studentId;
        }

        foreach ($rows as $row) {
            $target_id = $row['student_id'];

            if ($target_id === null) {
                $key = eh_sli_name_key($row['first_name'], $row['last_name']);
                if (isset($existing_by_name[$key])) {
                    $target_id = $existing_by_name[$key];
                }
            }

            $exists = false;
            if ($target_id !== null) {
                $exists = (bool) $wpdb->get_var($wpdb->prepare(
                    'SELECT COUNT(*) FROM ' . EH_SLI_TABLE_STUDENTS . ' WHERE studentId = %s',
                    $target_id
                ));
            }

            if ($exists) {
                // branchId is always set to the branch being imported into,
                // even for a matched student previously in another branch -
                // that's the "transfer" case flagged in the impact report.
                $update_data = ['firstName' => $row['first_name'], 'lastName' => $row['last_name'], 'branchId' => $branch_id];
                $update_formats = ['%s', '%s', '%d'];
                if ($row['student_id'] !== null) {
                    $update_data['externalId'] = $row['student_id'];
                    $update_formats[] = '%s';
                }

                $ok = $wpdb->update(
                    EH_SLI_TABLE_STUDENTS,
                    $update_data,
                    ['studentId' => $target_id],
                    $update_formats,
                    ['%s']
                );
                if ($ok === false) {
                    $summary['failed']++;
                    $summary['errors'][] = "Line {$row['line']}: update failed.";
                    continue;
                }
                $summary['updated']++;

                // Self-heal: this existing student might not have a WP
                // login account yet. Doesn't fail the row if this part has
                // trouble - their student record was saved fine either way.
                // Only attempted when studentId actually looks like a WP
                // user id - a legacy AppSheet UNIQUEID() hex studentId
                // can't be forced onto wp_users.ID, and int-casting one
                // would silently corrupt it onto an unrelated account
                // (see eh_sli_looks_like_wp_user_id()).
                if (eh_sli_looks_like_wp_user_id($target_id)) {
                    $account_id = (int) $target_id;
                    $touched_user_ids[] = $account_id;
                    $account = eh_sli_ensure_account_for_existing_student($account_id, $row['first_name'], $row['last_name']);
                    if ($account !== null) {
                        if ($account['ok']) {
                            $summary['new_accounts'][] = [
                                'student_id' => $account_id,
                                'first_name' => $row['first_name'],
                                'last_name'  => $row['last_name'],
                                'username'   => $account['username'],
                                'password'   => $account['password'],
                            ];
                        } else {
                            $summary['errors'][] = "Line {$row['line']}: student saved, but could not create a login account - {$account['error']}";
                        }
                    }
                } else {
                    $summary['errors'][] = "Line {$row['line']}: student saved, but studentId \"{$target_id}\" is a legacy id that isn't a valid WordPress account id, so a login account couldn't be created automatically - set this student up manually.";
                }
                continue;
            }

            // No existing match by id or name - a brand new student. Their
            // WP account is created FIRST (see the "Student login
            // accounts" section above for why), and its auto-assigned ID
            // becomes their studentId; the CSV's own id (if it had one) is
            // kept only as a reference in externalId.
            $account = eh_sli_create_wp_account_auto($row['first_name'], $row['last_name']);
            if (!$account['ok']) {
                $summary['failed']++;
                $summary['errors'][] = "Line {$row['line']}: could not create a login account - {$account['error']}";
                continue;
            }

            $new_student_id = $account['user_id'];
            $touched_user_ids[] = $new_student_id;
            $insert_data = [
                'studentId' => $new_student_id,
                'firstName' => $row['first_name'],
                'lastName'  => $row['last_name'],
                'branchId'  => $branch_id,
            ];
            $insert_formats = ['%d', '%s', '%s', '%d'];
            if ($row['student_id'] !== null) {
                $insert_data['externalId'] = $row['student_id'];
                $insert_formats[] = '%s';
            }

            $inserted = $wpdb->insert(EH_SLI_TABLE_STUDENTS, $insert_data, $insert_formats);

            if ($inserted === false) {
                $summary['failed']++;
                // Not esc_html()'d here - $summary['errors'] entries are
                // HTML-escaped once, at render time (see eh_sli_render_page()).
                $summary['errors'][] = "Line {$row['line']}: account created but student record failed to save - " . $wpdb->last_error;
                continue;
            }

            $summary['inserted']++;
            $summary['new_accounts'][] = [
                'student_id' => $new_student_id,
                'first_name' => $row['first_name'],
                'last_name'  => $row['last_name'],
                'username'   => $account['username'],
                'password'   => $account['password'],
            ];
        }

        if ($summary['failed'] > 0) {
            throw new Exception("{$summary['failed']} row(s) failed - nothing was written.");
        }

        $wpdb->query('COMMIT');
    } catch (Exception $e) {
        $wpdb->query('ROLLBACK');
        // Any WP accounts created earlier in this same run roll back too
        // (same $wpdb connection/transaction, and wp_users/wp_usermeta are
        // InnoDB on any modern WordPress install - the preview page warns
        // if they aren't) - so this list must not be reported as real when
        // a rollback happened.
        $summary['new_accounts'] = [];
        // Bust the object cache for every user id account-creation touched
        // this run. On a persistent cache (Redis/Memcached), something
        // hooked to user_register may have already read-and-cached that
        // user's row while it still existed inside this now-reverted
        // transaction; without this, a later self-heal retry could see a
        // stale cache hit and wrongly conclude the account already exists.
        foreach ($touched_user_ids as $uid) {
            clean_user_cache($uid);
        }
        $summary['errors'][] = 'Rolled back: ' . $e->getMessage();
        $summary['rolled_back'] = true;
    }

    return $summary;
}

/* -------------------------------------------------------------------------
 * Backup export
 * ---------------------------------------------------------------------- */

function eh_sli_send_backup_csv() {
    global $wpdb;

    $rows = $wpdb->get_results("
        SELECT s.studentId, s.firstName, s.lastName, s.branchId, b.branchName
        FROM " . EH_SLI_TABLE_STUDENTS . " s
        LEFT JOIN " . EH_SLI_TABLE_BRANCHES . " b ON s.branchId = b.branchId
        ORDER BY s.studentId
    ", ARRAY_A);

    nocache_headers();
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename=ehStudents-backup-' . gmdate('Ymd-His') . '.csv');

    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF"); // BOM so Excel opens Turkish characters correctly
    fputcsv($out, ['student_id', 'first_name', 'last_name', 'branch_id', 'branch_name']);
    foreach ($rows as $row) {
        fputcsv($out, [$row['studentId'], $row['firstName'], $row['lastName'], $row['branchId'], $row['branchName']]);
    }
    fclose($out);
    exit;
}

/**
 * Renders a one-time batch of usernames/passwords (as from the
 * new_accounts transient) to a CSV string. Never written to disk
 * server-side - built straight from the transient into the response.
 */
function eh_sli_build_new_accounts_csv($accounts) {
    $out = fopen('php://temp', 'w+');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['student_id', 'first_name', 'last_name', 'username', 'password']);
    foreach ($accounts as $account) {
        fputcsv($out, [
            $account['student_id'],
            $account['first_name'],
            $account['last_name'],
            $account['username'],
            $account['password'],
        ]);
    }
    rewind($out);
    $csv = stream_get_contents($out);
    fclose($out);
    return $csv;
}

function eh_sli_send_new_accounts_csv($csv) {
    nocache_headers();
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename=eh-new-student-logins-' . gmdate('Ymd-His') . '.csv');
    echo $csv;
    exit;
}

/* -------------------------------------------------------------------------
 * Admin page
 * ---------------------------------------------------------------------- */

function eh_sli_render_page() {
    if (!current_user_can(EH_SLI_CAP)) {
        wp_die('You do not have permission to import students.');
    }

    $notice = '';
    $summary = null;

    if (isset($_POST['eh_sli_action'])) {
        check_admin_referer('eh_sli_import');
        $action = sanitize_text_field(wp_unslash($_POST['eh_sli_action']));

        if ($action === 'upload') {
            $notice = eh_sli_handle_upload();
        } elseif ($action === 'cancel') {
            delete_transient(eh_sli_transient_key());
            $notice = '<div class="notice notice-info"><p>Pending import discarded.</p></div>';
        } elseif ($action === 'apply') {
            list($notice, $summary) = eh_sli_handle_apply();
        }
    }

    $pending = get_transient(eh_sli_transient_key());
    ?>
    <div class="wrap">
        <h1>Student List Importer</h1>
        <p>
            Import the currently-enrolled roster for one branch into <code><?php echo esc_html(EH_SLI_TABLE_STUDENTS); ?></code>
            from a CSV exported from the Google Sheet master list. Expected columns:
            <code>student_id</code> (optional), <code>first_name</code>, <code>last_name</code>.
        </p>

        <?php echo $notice; // phpcs:ignore - built from trusted markup above ?>

        <?php if ($summary): ?>
            <h2>Result</h2>
            <table class="widefat striped" style="max-width:480px">
                <tbody>
                    <tr><td>Inserted</td><td><?php echo (int) $summary['inserted']; ?></td></tr>
                    <tr><td>Updated</td><td><?php echo (int) $summary['updated']; ?></td></tr>
                    <tr><td>Deleted</td><td><?php echo (int) $summary['deleted']; ?></td></tr>
                    <tr><td>Failed</td><td><?php echo (int) $summary['failed']; ?></td></tr>
                    <tr><td>New login accounts</td><td><?php echo count($summary['new_accounts']); ?></td></tr>
                </tbody>
            </table>
            <?php if (!empty($summary['new_accounts'])): ?>
                <div class="notice notice-info" style="padding:10px 12px;margin-top:12px;max-width:480px">
                    <p>
                        <strong><?php echo count($summary['new_accounts']); ?> new student login account(s)</strong>
                        were created with generated usernames and passwords.
                    </p>
                    <p>
                        <a class="button button-primary" href="<?php echo esc_url(wp_nonce_url(admin_url('tools.php?page=eh-student-list-importer&eh_sli_new_accounts=1'), 'eh_sli_new_accounts')); ?>">
                            Download credentials CSV
                        </a>
                    </p>
                    <p style="margin-bottom:0">
                        This link works <strong>once</strong> and expires in 15 minutes - the passwords aren't stored
                        anywhere retrievable after that, so download it now and store it somewhere secure before
                        handing out logins. If an earlier import's credentials hadn't been downloaded yet, this
                        file includes those too - the count above is just for this import.
                    </p>
                </div>
            <?php endif; ?>
            <?php if (!empty($summary['errors'])): ?>
                <ul style="color:#b32d2e">
                    <?php foreach (array_slice($summary['errors'], 0, 25) as $err): ?>
                        <li><?php echo esc_html($err); ?></li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        <?php endif; ?>

        <?php if (!$pending): ?>
            <h2>1. Choose a branch and upload a CSV</h2>
            <?php $branches = eh_sli_get_branches(); ?>
            <?php if ($branches === null): ?>
                <div class="notice notice-error"><p>
                    The branches table doesn't exist yet. Activate/update the EH Classroom Manager plugin first
                    (its upgrade routine creates <code>ehBranches</code>), then come back here.
                </p></div>
            <?php elseif (empty($branches)): ?>
                <div class="notice notice-error"><p>
                    No branches exist yet. Add at least one branch using the EH Classroom Manager's Branch Manager
                    (<code>[eh_branch_manager]</code>) before importing students.
                </p></div>
            <?php else: ?>
                <form method="post" enctype="multipart/form-data">
                    <?php wp_nonce_field('eh_sli_import'); ?>
                    <input type="hidden" name="eh_sli_action" value="upload">
                    <p>
                        <label for="eh_sli_branch"><strong>Branch:</strong></label><br>
                        <select name="eh_sli_branch" id="eh_sli_branch" required>
                            <option value="">-- Select a branch --</option>
                            <?php foreach ($branches as $b): ?>
                                <option value="<?php echo esc_attr($b['branchId']); ?>"><?php echo esc_html($b['branchName']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </p>
                    <p>
                        <label for="eh_sli_file"><strong>CSV file:</strong></label><br>
                        <input type="file" name="eh_sli_file" id="eh_sli_file" accept=".csv,text/csv" required>
                    </p>
                    <?php submit_button('Upload and preview', 'primary', 'submit', false); ?>
                </form>
            <?php endif; ?>
        <?php else: eh_sli_render_preview($pending); endif; ?>

        <hr>
        <h2>Backup</h2>
        <p>Download the current contents of <code><?php echo esc_html(EH_SLI_TABLE_STUDENTS); ?></code> (all branches) before making changes.</p>
        <a class="button" href="<?php echo esc_url(wp_nonce_url(admin_url('tools.php?page=eh-student-list-importer&eh_sli_backup=1'), 'eh_sli_backup')); ?>">
            Download current list as CSV
        </a>
    </div>
    <?php
}

function eh_sli_render_preview($pending) {
    $rows      = $pending['rows'];
    $errors    = $pending['errors'];
    $branch_id = (int) ($pending['branch_id'] ?? 0);

    $branch_name = '';
    foreach ((array) eh_sli_get_branches() as $b) {
        if ((int) $b['branchId'] === $branch_id) {
            $branch_name = $b['branchName'];
            break;
        }
    }

    if (!eh_sli_branch_exists($branch_id)) {
        ?>
        <div class="notice notice-error"><p>
            The branch selected for this pending import no longer exists. Discard this upload and start again.
        </p></div>
        <form method="post" style="margin-top:8px">
            <?php wp_nonce_field('eh_sli_import'); ?>
            <input type="hidden" name="eh_sli_action" value="cancel">
            <button type="submit" class="button">Discard this upload</button>
        </form>
        <?php
        return;
    }
    ?>
    <h2>2. Review</h2>
    <p>
        Parsed <strong><?php echo count($rows); ?></strong> usable row(s)
        from <code><?php echo esc_html($pending['filename']); ?></code>
        (delimiter <code><?php echo esc_html($pending['delimiter']); ?></code>)
        for branch <strong><?php echo esc_html($branch_name); ?></strong>.
    </p>

    <?php if ($errors): ?>
        <div class="notice notice-warning">
            <p><strong><?php echo count($errors); ?> row(s) could not be read and will be ignored:</strong></p>
            <ul>
                <?php foreach (array_slice($errors, 0, 15) as $err): ?>
                    <li><?php echo esc_html($err); ?></li>
                <?php endforeach; ?>
                <?php if (count($errors) > 15): ?><li>… and <?php echo count($errors) - 15; ?> more.</li><?php endif; ?>
            </ul>
        </div>
    <?php endif; ?>

    <table class="widefat striped" style="max-width:640px">
        <thead><tr><th>student_id</th><th>first_name</th><th>last_name</th></tr></thead>
        <tbody>
        <?php foreach (array_slice($rows, 0, 10) as $row): ?>
            <tr>
                <td><?php echo $row['student_id'] === null ? '<em>(none)</em>' : esc_html($row['student_id']); ?></td>
                <td><?php echo esc_html($row['first_name']); ?></td>
                <td><?php echo esc_html($row['last_name']); ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?php if (count($rows) > 10): ?><p><em>Showing first 10 of <?php echo count($rows); ?>.</em></p><?php endif; ?>

    <h2>3. Choose how to apply it</h2>
    <form method="post" id="eh-sli-apply-form">
        <?php wp_nonce_field('eh_sli_import'); ?>
        <input type="hidden" name="eh_sli_action" value="apply">

        <?php
        $add  = eh_sli_impact($rows, 'add', $branch_id);
        $repl = eh_sli_impact($rows, 'replace', $branch_id);
        ?>

        <?php if (!eh_sli_wp_accounts_are_transactional()): ?>
            <div class="notice notice-warning" style="padding:8px 12px">
                <p>Your site's <code>wp_users</code>/<code>wp_usermeta</code> tables aren't using the InnoDB
                storage engine. If this import creates new login accounts and then fails partway through, those
                accounts will <strong>not</strong> be automatically undone along with the rest of the import -
                you'd need to remove them manually from Users in wp-admin.</p>
            </div>
        <?php endif; ?>

        <p><label>
            <input type="radio" name="eh_sli_mode" value="add" checked>
            <strong>Add and update</strong> &mdash; inserts <?php echo (int) $add['will_insert']; ?> new into
            <?php echo esc_html($branch_name); ?>, updates <?php echo (int) $add['will_update']; ?> existing
            <?php if ($add['will_transfer_in'] > 0): ?>
                (<?php echo (int) $add['will_transfer_in']; ?> of those will be moved into <?php echo esc_html($branch_name); ?> from another branch)
            <?php endif; ?>.
            Nothing is deleted, and other branches are not affected.
        </label></p>

        <?php if ($add['will_insert'] > 0): ?>
            <p class="notice notice-info" style="padding:8px 12px">
                <?php echo (int) $add['will_insert']; ?> row(s) will create a <strong>new student login
                account</strong> (a username and password are generated automatically). You'll get a
                one-time CSV download of those credentials after applying.
                <?php if ($add['rows_without_id'] > 0): ?>
                    <?php echo (int) $add['rows_without_id']; ?> incoming row(s) have no <code>student_id</code>
                    and matched no existing student by name, so they're treated as new students.
                <?php endif; ?>
            </p>
        <?php endif; ?>

        <p><label>
            <input type="radio" name="eh_sli_mode" value="replace">
            <strong>Replace <?php echo esc_html($branch_name); ?>'s roster</strong> &mdash; deletes all
            <?php echo (int) $repl['deleted_students']; ?> student(s) currently in this branch, then loads
            <?php echo count($rows); ?> from the file. Other branches are never touched.
        </label></p>

        <div class="notice notice-error" style="padding:8px 12px">
            <p><strong>Replace mode impact (this branch only):</strong></p>
            <ul style="margin-left:18px;list-style:disc">
                <li><strong><?php echo (int) $repl['permanently_removed']; ?> current student(s)</strong> in
                    <?php echo esc_html($branch_name); ?> are not in the new file and would be permanently removed
                    (not just reloaded).</li>
                <li><?php echo (int) $repl['orphan_attendance']; ?> row(s) in
                    <code><?php echo esc_html(EH_SLI_TABLE_ATTENDANCE); ?></code> would reference one of those removed students.</li>
                <li><?php echo (int) $repl['orphan_groups']; ?> row(s) in
                    <code><?php echo esc_html(EH_SLI_TABLE_GROUPS); ?></code> would be orphaned.</li>
                <?php if ($repl['rows_without_id'] > 0): ?>
                    <li><strong><?php echo (int) $repl['rows_without_id']; ?> incoming row(s) have no student_id</strong>
                        and match no existing student by name, so they'll get brand-new login accounts
                        (new usernames/passwords) rather than reusing an existing one.</li>
                <?php endif; ?>
            </ul>
            <p>These tables have no foreign keys, so nothing will stop this. Download a backup first.</p>
            <?php $engine = eh_sli_table_engine(EH_SLI_TABLE_STUDENTS); ?>
            <?php if ($engine !== 'INNODB'): ?>
                <p><strong>Note:</strong> <code><?php echo esc_html(EH_SLI_TABLE_STUDENTS); ?></code> uses the
                <code><?php echo esc_html($engine); ?></code> engine, which does not support transactions.
                A failure part-way through <em>cannot</em> be rolled back. The backup is your only undo.</p>
            <?php endif; ?>
            <p>
                <label>To use replace mode, type <code>REPLACE</code> here:
                    <input type="text" name="eh_sli_confirm" value="" autocomplete="off" placeholder="REPLACE">
                </label>
            </p>
        </div>

        <?php submit_button('Apply import', 'primary', 'submit', false); ?>
    </form>

    <form method="post" style="margin-top:8px">
        <?php wp_nonce_field('eh_sli_import'); ?>
        <input type="hidden" name="eh_sli_action" value="cancel">
        <button type="submit" class="button">Discard this upload</button>
    </form>
    <?php
}

function eh_sli_handle_upload() {
    $branch_id = isset($_POST['eh_sli_branch']) ? intval($_POST['eh_sli_branch']) : 0;
    if (!eh_sli_branch_exists($branch_id)) {
        return '<div class="notice notice-error"><p>Please select a valid branch.</p></div>';
    }

    if (empty($_FILES['eh_sli_file']['tmp_name']) || !is_uploaded_file($_FILES['eh_sli_file']['tmp_name'])) {
        return '<div class="notice notice-error"><p>No file was uploaded.</p></div>';
    }
    if ($_FILES['eh_sli_file']['size'] > EH_SLI_MAX_BYTES) {
        return '<div class="notice notice-error"><p>File is larger than 5 MB.</p></div>';
    }

    $parsed = eh_sli_parse_csv($_FILES['eh_sli_file']['tmp_name']);

    if (!$parsed['rows']) {
        $messages = $parsed['errors'] ? implode('<br>', array_map('esc_html', array_slice($parsed['errors'], 0, 10))) : 'No rows found.';
        return '<div class="notice notice-error"><p>' . $messages . '</p></div>';
    }

    set_transient(eh_sli_transient_key(), [
        'rows'      => $parsed['rows'],
        'errors'    => $parsed['errors'],
        'delimiter' => $parsed['delimiter'],
        'filename'  => sanitize_file_name($_FILES['eh_sli_file']['name']),
        'branch_id' => $branch_id,
    ], EH_SLI_TRANSIENT_TTL);

    return '';
}

function eh_sli_handle_apply() {
    $pending = get_transient(eh_sli_transient_key());
    if (!$pending) {
        return ['<div class="notice notice-error"><p>Nothing pending - the preview expired. Upload the file again.</p></div>', null];
    }

    // The branch is taken from the transient (set at upload time), never
    // from this POST - so there is nothing for a resubmitted/edited form to
    // tamper with to redirect the import at apply time.
    $branch_id = (int) ($pending['branch_id'] ?? 0);
    if (!eh_sli_branch_exists($branch_id)) {
        delete_transient(eh_sli_transient_key());
        return ['<div class="notice notice-error"><p>The selected branch no longer exists. Nothing was changed - upload again.</p></div>', null];
    }

    $mode = (isset($_POST['eh_sli_mode']) && $_POST['eh_sli_mode'] === 'replace') ? 'replace' : 'add';

    if ($mode === 'replace') {
        $confirm = isset($_POST['eh_sli_confirm']) ? trim(sanitize_text_field(wp_unslash($_POST['eh_sli_confirm']))) : '';
        if ($confirm !== 'REPLACE') {
            return ['<div class="notice notice-error"><p>Replace mode needs the word <code>REPLACE</code> typed to confirm. Nothing was changed.</p></div>', null];
        }
    }

    $summary = eh_sli_apply($pending['rows'], $mode, $branch_id);
    delete_transient(eh_sli_transient_key());

    // Full credentials (including plaintext passwords) live only in this
    // short-lived transient, never in the page HTML itself - the result
    // page below shows just a count, and eh_sli_maybe_send_new_accounts_csv()
    // is the one place that reads and immediately deletes it. Merged with
    // whatever's already pending (rather than overwritten) so that running
    // a second import before downloading the first batch's CSV can't
    // silently destroy those still-undelivered passwords - they're only
    // ever removed once actually downloaded.
    if (!empty($summary['new_accounts'])) {
        $accounts_key = eh_sli_new_accounts_transient_key();
        $pending_accounts = get_transient($accounts_key);
        $combined_accounts = is_array($pending_accounts)
            ? array_merge($pending_accounts, $summary['new_accounts'])
            : $summary['new_accounts'];
        set_transient($accounts_key, $combined_accounts, EH_SLI_NEW_ACCOUNTS_TTL);
    }

    $class = empty($summary['rolled_back']) ? 'notice-success' : 'notice-error';
    $text  = empty($summary['rolled_back']) ? 'Import complete.' : 'Import failed and was rolled back.';

    return ['<div class="notice ' . $class . '"><p>' . $text . '</p></div>', $summary];
}
