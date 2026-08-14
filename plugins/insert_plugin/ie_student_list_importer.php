<?php
/*
Plugin Name: EH Student List Importer
Description: Imports the student roster from a CSV exported from the Google Sheet master list. Supports add/update or a full replace, with a dry run and a pre-flight impact report.
Version: 1.0
Author: Spencer Rhein
*/

if (!defined('ABSPATH')) exit;

define('EH_SLI_CAP', 'manage_options');
define('EH_SLI_MAX_BYTES', 5 * 1024 * 1024);
define('EH_SLI_TRANSIENT_TTL', 15 * MINUTE_IN_SECONDS);

define('EH_SLI_TABLE_STUDENTS', 'ehStudents');
define('EH_SLI_TABLE_GROUPS', 'ehStudentsGroup');
define('EH_SLI_TABLE_ATTENDANCE', 'ehAttendance');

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
 * Work out what applying these rows would actually do, without changing anything.
 */
function eh_sli_impact($rows, $mode) {
    global $wpdb;

    $existing_ids = array_map('strval', $wpdb->get_col('SELECT studentId FROM ' . EH_SLI_TABLE_STUDENTS));
    $existing_by_name = [];
    foreach ($wpdb->get_results('SELECT studentId, firstName, lastName FROM ' . EH_SLI_TABLE_STUDENTS) as $row) {
        $existing_by_name[eh_sli_name_key($row->firstName, $row->lastName)] = (string) $row->studentId;
    }

    $incoming_ids = [];
    $rows_without_id = 0;
    $insert = $update = $unusable = 0;

    foreach ($rows as $row) {
        if ($row['student_id'] !== null) {
            $incoming_ids[] = $row['student_id'];
            if (in_array((string) $row['student_id'], $existing_ids, true)) {
                $update++;
            } else {
                $insert++;
            }
            continue;
        }

        $rows_without_id++;
        if (isset($existing_by_name[eh_sli_name_key($row['first_name'], $row['last_name'])])) {
            $update++;
        } else {
            // With a text key there is no auto-increment to fall back on, so a
            // brand new student with no id in the CSV cannot be inserted.
            $unusable++;
        }
    }

    $impact = [
        'incoming'          => count($rows),
        'existing'          => count($existing_ids),
        'will_insert'       => $insert,
        'will_update'       => $update,
        'unusable'          => $unusable,
        'rows_without_id'   => $rows_without_id,
        'orphan_attendance' => 0,
        'orphan_groups'     => 0,
        'deleted_students'  => 0,
    ];

    if ($mode !== 'replace') {
        return $impact;
    }

    // In replace mode every current student is deleted, so anything referencing
    // a studentId not present in the incoming file becomes an orphan.
    $impact['deleted_students'] = count($existing_ids);
    $surviving = array_values(array_unique(array_map('strval', $incoming_ids)));

    $impact['orphan_attendance'] = eh_sli_count_orphans(EH_SLI_TABLE_ATTENDANCE, $surviving);
    $impact['orphan_groups']     = eh_sli_count_orphans(EH_SLI_TABLE_GROUPS, $surviving);

    return $impact;
}

function eh_sli_count_orphans($table, array $surviving_ids) {
    global $wpdb;

    if (!$surviving_ids) {
        return (int) $wpdb->get_var("SELECT COUNT(*) FROM `{$table}`");
    }

    $placeholders = implode(',', array_fill(0, count($surviving_ids), '%s'));
    $sql = $wpdb->prepare(
        "SELECT COUNT(*) FROM `{$table}` WHERE studentId NOT IN ({$placeholders})",
        $surviving_ids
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

/* -------------------------------------------------------------------------
 * Applying the import
 * ---------------------------------------------------------------------- */

function eh_sli_apply($rows, $mode) {
    global $wpdb;

    $summary = ['inserted' => 0, 'updated' => 0, 'deleted' => 0, 'failed' => 0, 'errors' => []];

    $wpdb->query('START TRANSACTION');

    try {
        if ($mode === 'replace') {
            $deleted = $wpdb->query('DELETE FROM ' . EH_SLI_TABLE_STUDENTS);
            if ($deleted === false) {
                throw new Exception('Failed to clear the existing student list.');
            }
            $summary['deleted'] = (int) $deleted;
        }

        $existing_by_name = [];
        if ($mode !== 'replace') {
            foreach ($wpdb->get_results('SELECT studentId, firstName, lastName FROM ' . EH_SLI_TABLE_STUDENTS) as $row) {
                $existing_by_name[eh_sli_name_key($row->firstName, $row->lastName)] = (string) $row->studentId;
            }
        }

        foreach ($rows as $row) {
            $target_id = $row['student_id'];

            if ($target_id === null && $mode !== 'replace') {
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
                $ok = $wpdb->update(
                    EH_SLI_TABLE_STUDENTS,
                    ['firstName' => $row['first_name'], 'lastName' => $row['last_name']],
                    ['studentId' => $target_id],
                    ['%s', '%s'],
                    ['%s']
                );
                if ($ok === false) {
                    $summary['failed']++;
                    $summary['errors'][] = "Line {$row['line']}: update failed.";
                } else {
                    $summary['updated']++;
                }
                continue;
            }

            if ($target_id === null) {
                // studentId is a text key, so there is no auto-increment to fall
                // back on - a new student without an id cannot be created.
                $summary['failed']++;
                $summary['errors'][] = "Line {$row['line']}: no student_id and no existing student by that name - cannot insert.";
                continue;
            }

            $inserted = $wpdb->insert(
                EH_SLI_TABLE_STUDENTS,
                ['studentId' => $target_id, 'firstName' => $row['first_name'], 'lastName' => $row['last_name']],
                ['%s', '%s', '%s']
            );

            if ($inserted === false) {
                $summary['failed']++;
                $summary['errors'][] = "Line {$row['line']}: insert failed - " . esc_html($wpdb->last_error);
            } else {
                $summary['inserted']++;
            }
        }

        if ($summary['failed'] > 0) {
            throw new Exception("{$summary['failed']} row(s) failed - nothing was written.");
        }

        $wpdb->query('COMMIT');
    } catch (Exception $e) {
        $wpdb->query('ROLLBACK');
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

    $rows = $wpdb->get_results('SELECT studentId, firstName, lastName FROM ' . EH_SLI_TABLE_STUDENTS . ' ORDER BY studentId', ARRAY_A);

    nocache_headers();
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename=ehStudents-backup-' . gmdate('Ymd-His') . '.csv');

    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF"); // BOM so Excel opens Turkish characters correctly
    fputcsv($out, ['student_id', 'first_name', 'last_name']);
    foreach ($rows as $row) {
        fputcsv($out, [$row['studentId'], $row['firstName'], $row['lastName']]);
    }
    fclose($out);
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
            Import the roster into <code><?php echo esc_html(EH_SLI_TABLE_STUDENTS); ?></code> from a CSV
            exported from the Google Sheet master list. Expected columns:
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
                </tbody>
            </table>
            <?php if (!empty($summary['errors'])): ?>
                <ul style="color:#b32d2e">
                    <?php foreach (array_slice($summary['errors'], 0, 25) as $err): ?>
                        <li><?php echo esc_html($err); ?></li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        <?php endif; ?>

        <?php if (!$pending): ?>
            <h2>1. Upload a CSV</h2>
            <form method="post" enctype="multipart/form-data">
                <?php wp_nonce_field('eh_sli_import'); ?>
                <input type="hidden" name="eh_sli_action" value="upload">
                <input type="file" name="eh_sli_file" accept=".csv,text/csv" required>
                <?php submit_button('Upload and preview', 'primary', 'submit', false); ?>
            </form>
        <?php else: eh_sli_render_preview($pending); endif; ?>

        <hr>
        <h2>Backup</h2>
        <p>Download the current contents of <code><?php echo esc_html(EH_SLI_TABLE_STUDENTS); ?></code> before making changes.</p>
        <a class="button" href="<?php echo esc_url(wp_nonce_url(admin_url('tools.php?page=eh-student-list-importer&eh_sli_backup=1'), 'eh_sli_backup')); ?>">
            Download current list as CSV
        </a>
    </div>
    <?php
}

function eh_sli_render_preview($pending) {
    $rows   = $pending['rows'];
    $errors = $pending['errors'];
    ?>
    <h2>2. Review</h2>
    <p>
        Parsed <strong><?php echo count($rows); ?></strong> usable row(s)
        from <code><?php echo esc_html($pending['filename']); ?></code>
        (delimiter <code><?php echo esc_html($pending['delimiter']); ?></code>).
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
        $add   = eh_sli_impact($rows, 'add');
        $repl  = eh_sli_impact($rows, 'replace');
        ?>

        <p><label>
            <input type="radio" name="eh_sli_mode" value="add" checked>
            <strong>Add and update</strong> &mdash; inserts <?php echo (int) $add['will_insert']; ?> new,
            updates <?php echo (int) $add['will_update']; ?> existing. Nothing is deleted.
        </label></p>

        <?php if (!empty($add['unusable'])): ?>
            <p class="notice notice-warning" style="padding:8px 12px">
                <?php echo (int) $add['unusable']; ?> row(s) have no <code>student_id</code> and match no
                existing student by name. Because <code>studentId</code> is a text key there is no
                auto-increment, so these cannot be inserted and will be reported as failures.
            </p>
        <?php endif; ?>

        <p><label>
            <input type="radio" name="eh_sli_mode" value="replace">
            <strong>Replace the entire list</strong> &mdash; deletes all
            <?php echo (int) $repl['deleted_students']; ?> current students, then inserts
            <?php echo count($rows); ?>.
        </label></p>

        <div class="notice notice-error" style="padding:8px 12px">
            <p><strong>Replace mode impact:</strong></p>
            <ul style="margin-left:18px;list-style:disc">
                <li><?php echo (int) $repl['orphan_attendance']; ?> row(s) in
                    <code><?php echo esc_html(EH_SLI_TABLE_ATTENDANCE); ?></code> would reference a student that no longer exists.</li>
                <li><?php echo (int) $repl['orphan_groups']; ?> row(s) in
                    <code><?php echo esc_html(EH_SLI_TABLE_GROUPS); ?></code> would be orphaned.</li>
                <?php if ($repl['rows_without_id'] > 0): ?>
                    <li><strong><?php echo (int) $repl['rows_without_id']; ?> incoming row(s) have no student_id</strong>,
                        so they get fresh auto-increment ids that will not match existing attendance history.</li>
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
    ], EH_SLI_TRANSIENT_TTL);

    return '';
}

function eh_sli_handle_apply() {
    $pending = get_transient(eh_sli_transient_key());
    if (!$pending) {
        return ['<div class="notice notice-error"><p>Nothing pending - the preview expired. Upload the file again.</p></div>', null];
    }

    $mode = (isset($_POST['eh_sli_mode']) && $_POST['eh_sli_mode'] === 'replace') ? 'replace' : 'add';

    if ($mode === 'replace') {
        $confirm = isset($_POST['eh_sli_confirm']) ? trim(sanitize_text_field(wp_unslash($_POST['eh_sli_confirm']))) : '';
        if ($confirm !== 'REPLACE') {
            return ['<div class="notice notice-error"><p>Replace mode needs the word <code>REPLACE</code> typed to confirm. Nothing was changed.</p></div>', null];
        }
    }

    $summary = eh_sli_apply($pending['rows'], $mode);
    delete_transient(eh_sli_transient_key());

    $class = empty($summary['rolled_back']) ? 'notice-success' : 'notice-error';
    $text  = empty($summary['rolled_back']) ? 'Import complete.' : 'Import failed and was rolled back.';

    return ['<div class="notice ' . $class . '"><p>' . $text . '</p></div>', $summary];
}
