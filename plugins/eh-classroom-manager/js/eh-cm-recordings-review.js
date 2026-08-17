/**
 * Review Recordings + Season Reset tabs, [eh_teacher_portal]. Vanilla JS,
 * no jQuery. Talks to the eh_review_* AJAX actions in
 * class-eh-cm-recordings-review.php - every request is nonce-checked and
 * re-validated server-side against the teacher's own groups (or, for
 * season reset, an admin capability check), so this file only makes the
 * UI feel instant.
 *
 * IMPORTANT: every value that comes from the server (group/student names,
 * picture labels, filenames) is written into the DOM with textContent,
 * never built into an HTML string and injected with innerHTML. The plugin
 * this replaces did the latter, which meant an unusual name could execute
 * script in an admin's browser - not repeating that here.
 */
(function () {
    'use strict';

    document.addEventListener('DOMContentLoaded', function () {
        if (typeof ehReviewAjax === 'undefined') return;
        initReviewTab();
        initSeasonReset();
    });

    function clear(el) {
        while (el && el.firstChild) el.removeChild(el.firstChild);
    }

    function post(action, params) {
        var body = new URLSearchParams();
        body.set('action', action);
        body.set('nonce', ehReviewAjax.nonce);
        Object.keys(params || {}).forEach(function (k) { body.set(k, params[k]); });
        return fetch(ehReviewAjax.ajax_url, {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: body.toString(),
        }).then(function (r) { return r.json(); });
    }

    /* =====================================================================
       REVIEW RECORDINGS TAB
    ===================================================================== */
    function initReviewTab() {
        var container = document.getElementById('eh-review-container');
        if (!container) return;
        var main = document.getElementById('eh-review-main');
        var breadcrumb = document.getElementById('eh-review-breadcrumb');
        if (!main || !breadcrumb) return;

        var groups = [];
        var chaptersByGroup = {};
        var path = []; // [{type, id, name}]

        function renderBreadcrumb() {
            clear(breadcrumb);
            var root = crumb('Groups', 0);
            breadcrumb.appendChild(root);
            path.forEach(function (item, index) {
                var sep = document.createElement('span');
                sep.className = 'eh-recordings-crumb-sep';
                sep.textContent = '»';
                breadcrumb.appendChild(sep);
                breadcrumb.appendChild(crumb(item.name, index + 1));
            });
        }

        function crumb(label, level) {
            var el = document.createElement('span');
            el.className = 'eh-recordings-crumb';
            el.textContent = label;
            el.addEventListener('click', function () {
                path = path.slice(0, level);
                renderView();
            });
            return el;
        }

        function renderView() {
            clear(main);
            renderBreadcrumb();

            if (path.length === 0) {
                renderGroupList();
            } else if (path.length === 1) {
                renderChapterGrid(path[0].id);
            } else if (path.length === 2) {
                fetchStudents(path[0].id, path[1].id);
            } else {
                fetchRecordings(path[0].id, path[1].id, path[2].id);
            }
        }

        function renderGroupList() {
            var list = document.createElement('div');
            list.className = 'eh-recordings-chapter-grid';
            groups.forEach(function (g) {
                var tile = document.createElement('div');
                tile.className = 'eh-recordings-chapter-tile';
                tile.textContent = g.groupName;
                tile.addEventListener('click', function () {
                    path = [{ type: 'group', id: parseInt(g.groupId, 10), name: g.groupName }];
                    renderView();
                });
                list.appendChild(tile);
            });
            main.appendChild(list);
        }

        function renderChapterGrid(groupId) {
            var chapters = chaptersByGroup[groupId] || [];
            var grid = document.createElement('div');
            grid.className = 'eh-recordings-chapter-grid';
            chapters.forEach(function (chapterNumber) {
                var tile = document.createElement('div');
                tile.className = 'eh-recordings-chapter-tile';
                tile.textContent = 'Chapter ' + chapterNumber;
                tile.addEventListener('click', function () {
                    path.push({ type: 'chapter', id: chapterNumber, name: 'Chapter ' + chapterNumber });
                    renderView();
                });
                grid.appendChild(tile);
            });
            main.appendChild(grid);
        }

        function fetchStudents(groupId, chapterNumber) {
            main.appendChild(loadingNode());
            post('eh_review_get_students', { group_id: groupId, chapter: chapterNumber }).then(function (res) {
                clear(main);
                if (!res.success) { main.appendChild(errorNode(res.data)); return; }
                renderStudentList(res.data.students, groupId, chapterNumber);
            });
        }

        function renderStudentList(students, groupId, chapterNumber) {
            var list = document.createElement('div');
            list.className = 'eh-recordings-chapter-grid';
            (students || []).forEach(function (s) {
                var tile = document.createElement('div');
                tile.className = 'eh-recordings-chapter-tile eh-review-status-' + (s.completion_status || 'incomplete');
                tile.textContent = s.firstName + ' ' + s.lastName;
                tile.addEventListener('click', function () {
                    path.push({ type: 'student', id: parseInt(s.studentId, 10), name: s.firstName + ' ' + s.lastName });
                    renderView();
                });
                list.appendChild(tile);
            });
            main.appendChild(list);

            var deleteBtn = document.createElement('button');
            deleteBtn.type = 'button';
            deleteBtn.className = 'eh-btn eh-btn-danger';
            deleteBtn.style.marginTop = '16px';
            deleteBtn.textContent = 'Delete ALL of Chapter ' + chapterNumber + ' for this group…';
            deleteBtn.addEventListener('click', function () {
                if (!window.confirm('Delete every recording for Chapter ' + chapterNumber + ' from every student in this group? This cannot be undone.')) return;
                post('eh_review_delete_group_chapter', { group_id: groupId, chapter: chapterNumber }).then(function (res) {
                    if (res.success) {
                        path.pop();
                        renderView();
                    } else {
                        window.alert('Error: ' + (res.data || 'Could not delete.'));
                    }
                });
            });
            main.appendChild(deleteBtn);
        }

        function fetchRecordings(groupId, chapterNumber, studentId) {
            main.appendChild(loadingNode());
            post('eh_review_get_recordings', { group_id: groupId, chapter: chapterNumber, student_id: studentId }).then(function (res) {
                clear(main);
                if (!res.success) { main.appendChild(errorNode(res.data)); return; }
                renderAttendanceSummary(res.data.attendance);
                renderRecordings(res.data.recordings, res.data.review, groupId, chapterNumber, studentId);
            });
        }

        /** Quick-context line: how this student's attendance looks in this group, right above their recordings. */
        function renderAttendanceSummary(attendance) {
            if (!attendance) return;
            var box = document.createElement('div');
            box.className = 'eh-recordings-attendance-summary';

            var label = document.createElement('span');
            label.className = 'eh-recordings-attendance-label';
            label.textContent = 'Attendance:';
            box.appendChild(label);

            var value = document.createElement('span');
            if (attendance.total === 0) {
                value.textContent = 'no attendance recorded yet for this group';
            } else {
                value.textContent = attendance.percentage + '% (' + attendance.attended + ' of ' + attendance.total + ' classes)';
            }
            box.appendChild(value);

            main.appendChild(box);
        }

        function renderRecordings(recordings, review, groupId, chapterNumber, studentId) {
            (recordings || []).forEach(function (rec) {
                var card = document.createElement('div');
                card.className = 'eh-recordings-card';

                if (rec.picture_url) {
                    var img = document.createElement('img');
                    img.className = 'eh-recordings-thumb';
                    img.src = rec.picture_url;
                    img.alt = rec.media_string || '';
                    img.onerror = function () { this.style.display = 'none'; };
                    card.appendChild(img);
                }

                var wrap = document.createElement('div');
                wrap.className = 'eh-recordings-audio-wrap';

                var label = document.createElement('p');
                label.className = 'eh-recordings-label';
                label.textContent = (rec.media_string || '').replace(/_/g, ' ');
                wrap.appendChild(label);

                var audio = document.createElement('audio');
                audio.controls = true;
                audio.src = rec.audio_url;
                wrap.appendChild(audio);

                card.appendChild(wrap);

                var delBtn = document.createElement('button');
                delBtn.type = 'button';
                delBtn.className = 'eh-recordings-delete-btn';
                delBtn.textContent = '🗑';
                delBtn.title = 'Delete this recording';
                delBtn.addEventListener('click', function () {
                    post('eh_review_delete_recording', {
                        group_id: groupId, chapter: chapterNumber, student_id: studentId, media_string: rec.media_string,
                    }).then(function (res) {
                        if (res.success) {
                            card.remove();
                        } else {
                            window.alert('Error: ' + (res.data || 'Could not delete.'));
                        }
                    });
                });
                card.appendChild(delBtn);

                main.appendChild(card);
            });

            renderReviewForm(review, groupId, chapterNumber, studentId);

            var deleteChapterBtn = document.createElement('button');
            deleteChapterBtn.type = 'button';
            deleteChapterBtn.className = 'eh-btn eh-btn-danger';
            deleteChapterBtn.style.marginTop = '16px';
            deleteChapterBtn.textContent = 'Delete this student’s whole chapter';
            deleteChapterBtn.addEventListener('click', function () {
                if (!window.confirm('Delete every recording this student has for this chapter? This cannot be undone.')) return;
                post('eh_review_delete_student_chapter', { group_id: groupId, chapter: chapterNumber, student_id: studentId }).then(function (res) {
                    if (res.success) {
                        path.pop();
                        renderView();
                    } else {
                        window.alert('Error: ' + (res.data || 'Could not delete.'));
                    }
                });
            });
            main.appendChild(deleteChapterBtn);
        }

        function renderReviewForm(review, groupId, chapterNumber, studentId) {
            var section = document.createElement('div');
            section.className = 'eh-recordings-review-form';

            var statuses = [
                { value: 'incomplete', label: 'Incomplete' },
                { value: 'needs_revision', label: 'Needs Revision' },
                { value: 'completed', label: 'Complete' },
            ];
            var radios = document.createElement('div');
            radios.className = 'eh-recordings-status-selector';
            var radioInputs = [];
            statuses.forEach(function (s) {
                var label = document.createElement('label');
                var input = document.createElement('input');
                input.type = 'radio';
                input.name = 'eh_review_status';
                input.value = s.value;
                input.checked = (review.completion_status || 'incomplete') === s.value;
                radioInputs.push(input);
                label.appendChild(input);
                var span = document.createElement('span');
                span.textContent = ' ' + s.label;
                label.appendChild(span);
                radios.appendChild(label);
            });
            section.appendChild(radios);

            var notes = document.createElement('textarea');
            notes.className = 'eh-input';
            notes.placeholder = 'Notes for this student’s chapter…';
            notes.value = review.teacher_notes || '';
            section.appendChild(notes);

            var saveBtn = document.createElement('button');
            saveBtn.type = 'button';
            saveBtn.className = 'eh-btn eh-btn-primary';
            saveBtn.textContent = 'Save Review';
            saveBtn.addEventListener('click', function () {
                var status = 'incomplete';
                radioInputs.forEach(function (r) { if (r.checked) status = r.value; });
                saveBtn.disabled = true;
                post('eh_review_save_completion', {
                    group_id: groupId, chapter: chapterNumber, student_id: studentId,
                    completion_status: status, teacher_notes: notes.value,
                }).then(function (res) {
                    saveBtn.disabled = false;
                    window.alert(res.success ? 'Saved.' : 'Error: ' + (res.data || 'Could not save.'));
                });
            });
            section.appendChild(saveBtn);

            main.appendChild(section);
        }

        function loadingNode() {
            var el = document.createElement('div');
            el.className = 'eh-recordings-empty';
            el.textContent = 'Loading…';
            return el;
        }

        function errorNode(message) {
            var el = document.createElement('div');
            el.className = 'eh-recordings-error';
            el.textContent = typeof message === 'string' ? message : 'Something went wrong.';
            return el;
        }

        post('eh_review_get_groups_data', {}).then(function (res) {
            if (!res.success) return;
            groups = res.data.groups || [];
            chaptersByGroup = res.data.chaptersByGroup || {};
            renderView();
        });
    }

    /* =====================================================================
       SEASON RESET TAB (admin only)
    ===================================================================== */
    function initSeasonReset() {
        var container = document.getElementById('eh-season-reset');
        if (!container) return;

        var branchSelect = document.getElementById('eh-reset-branch');
        var statsBox = document.getElementById('eh-reset-stats');
        var confirmGroup = document.getElementById('eh-reset-confirm-group');
        var confirmInput = document.getElementById('eh-reset-confirm');
        var applyBtn = document.getElementById('eh-reset-apply-btn');
        var resultBox = document.getElementById('eh-reset-result');

        function refreshStats() {
            statsBox.textContent = 'Loading…';
            confirmGroup.style.display = 'none';
            applyBtn.disabled = true;
            confirmInput.value = '';

            post('eh_review_reset_stats', { branch_id: branchSelect.value }).then(function (res) {
                if (!res.success) {
                    statsBox.textContent = 'Could not load stats.';
                    return;
                }
                var s = res.data;
                if (s.recordings === 0) {
                    statsBox.textContent = 'No recordings found for this branch.';
                    return;
                }
                statsBox.textContent = s.recordings + ' recording(s) across ' + s.students + ' student(s) and ' + s.chapters + ' chapter(s) would be permanently deleted.';
                confirmGroup.style.display = '';
            });
        }

        confirmInput.addEventListener('input', function () {
            applyBtn.disabled = confirmInput.value !== 'RESET';
        });

        branchSelect.addEventListener('change', refreshStats);

        applyBtn.addEventListener('click', function () {
            if (confirmInput.value !== 'RESET') return;
            applyBtn.disabled = true;
            resultBox.textContent = 'Clearing…';
            post('eh_review_reset_apply', { branch_id: branchSelect.value, confirm: confirmInput.value }).then(function (res) {
                resultBox.textContent = res.success ? res.data.message : ('Error: ' + res.data);
                if (res.success) refreshStats();
            });
        });

        refreshStats();
    }
})();
