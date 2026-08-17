/**
 * Assign Students tab (eh_teacher_portal). Vanilla JS, no jQuery dependency
 * - talks to the eh_portal_add_student / eh_portal_remove_student AJAX
 * actions registered in class-eh-cm-teacher-portal.php. Every request is
 * re-validated server-side (group ownership, branch match, actual roster
 * membership) - this file only makes the UI feel instant; it grants
 * nothing on its own.
 */
(function () {
    'use strict';

    document.addEventListener('DOMContentLoaded', function () {
        var panels = document.getElementById('eh-assign-panels');
        if (!panels || typeof ehPortalAssignAjax === 'undefined') {
            return; // Assign Students tab isn't on this page, or has no groups yet.
        }

        var groupId = panels.getAttribute('data-group-id');
        var rosterList = document.getElementById('eh-roster-list');
        var availableList = document.getElementById('eh-available-list');
        var rosterCount = document.getElementById('eh-roster-count');
        var rosterEmpty = document.getElementById('eh-roster-empty');
        var availableEmpty = document.getElementById('eh-available-empty');
        var searchInput = document.getElementById('eh-assign-search');
        var toast = document.getElementById('eh-assign-toast');
        var toastTimer = null;

        function showToast(message, isError) {
            if (!toast) return;
            toast.textContent = message;
            toast.classList.toggle('is-error', !!isError);
            toast.classList.add('show');
            clearTimeout(toastTimer);
            toastTimer = setTimeout(function () {
                toast.classList.remove('show');
            }, 2600);
        }

        function updateRosterCount() {
            var n = rosterList.children.length;
            rosterCount.textContent = n + (n === 1 ? ' student' : ' students');
            rosterEmpty.style.display = n === 0 ? '' : 'none';
        }

        function applySearchFilter() {
            var query = (searchInput.value || '').trim().toLowerCase();
            var visibleCount = 0;
            Array.prototype.forEach.call(availableList.children, function (row) {
                var name = (row.getAttribute('data-student-name') || '').toLowerCase();
                var matches = name.indexOf(query) !== -1;
                row.style.display = matches ? '' : 'none';
                if (matches) visibleCount++;
            });
            availableEmpty.style.display = visibleCount === 0 ? '' : 'none';
        }

        function post(action, studentId) {
            var body = new URLSearchParams();
            body.set('action', action);
            body.set('nonce', ehPortalAssignAjax.nonce);
            body.set('group_id', groupId);
            body.set('student_id', studentId);

            return fetch(ehPortalAssignAjax.ajax_url, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: body.toString(),
            }).then(function (res) { return res.json(); });
        }

        function buildRosterRow(studentId, studentName) {
            var row = document.createElement('div');
            row.className = 'eh-assign-row';
            row.setAttribute('data-student-id', studentId);
            row.setAttribute('data-student-name', studentName);
            row.innerHTML =
                '<div class="eh-assign-row-info">' +
                    '<span class="eh-assign-row-name"></span>' +
                '</div>' +
                '<button type="button" class="eh-btn eh-btn-small eh-assign-remove-btn">Remove</button>';
            row.querySelector('.eh-assign-row-name').textContent = studentName;
            return row;
        }

        function buildAvailableRow(studentId, studentName) {
            // A student who was just removed has no group at all now, so
            // this always renders as "Unassigned" - never "other group".
            var row = document.createElement('div');
            row.className = 'eh-assign-row';
            row.setAttribute('data-student-id', studentId);
            row.setAttribute('data-student-name', studentName);
            row.setAttribute('data-other-group', '0');
            row.innerHTML =
                '<div class="eh-assign-row-info">' +
                    '<span class="eh-assign-row-name"></span>' +
                    '<span class="eh-assign-row-tag">Unassigned</span>' +
                '</div>' +
                '<button type="button" class="eh-btn eh-btn-small eh-btn-primary eh-assign-add-btn">Add</button>';
            row.querySelector('.eh-assign-row-name').textContent = studentName;
            return row;
        }

        function setRowBusy(row, busy) {
            row.classList.toggle('is-busy', busy);
            var btn = row.querySelector('button');
            if (btn) btn.disabled = busy;
        }

        function doAdd(row) {
            var studentId = row.getAttribute('data-student-id');
            var studentName = row.getAttribute('data-student-name');

            setRowBusy(row, true);
            post('eh_portal_add_student', studentId).then(function (res) {
                if (!res.success) {
                    setRowBusy(row, false);
                    showToast(res.data || 'Could not add student.', true);
                    return;
                }
                row.remove();
                applySearchFilter();
                rosterList.appendChild(buildRosterRow(studentId, studentName));
                bindRosterRow(rosterList.lastElementChild);
                updateRosterCount();
                showToast(studentName + ' added to this group');
            }).catch(function () {
                setRowBusy(row, false);
                showToast('Network error - please try again.', true);
            });
        }

        function doRemove(row) {
            var studentId = row.getAttribute('data-student-id');
            var studentName = row.getAttribute('data-student-name');

            setRowBusy(row, true);
            post('eh_portal_remove_student', studentId).then(function (res) {
                if (!res.success) {
                    setRowBusy(row, false);
                    showToast(res.data || 'Could not remove student.', true);
                    return;
                }
                row.remove();
                updateRosterCount();
                var newRow = buildAvailableRow(studentId, studentName);
                availableList.appendChild(newRow);
                bindAvailableRow(newRow);
                applySearchFilter();
                showToast(studentName + ' removed from this group');
            }).catch(function () {
                setRowBusy(row, false);
                showToast('Network error - please try again.', true);
            });
        }

        function bindRosterRow(row) {
            var btn = row.querySelector('.eh-assign-remove-btn');
            if (btn) btn.addEventListener('click', function () { doRemove(row); });
        }

        function bindAvailableRow(row) {
            var btn = row.querySelector('.eh-assign-add-btn');
            if (!btn) return;
            btn.addEventListener('click', function () {
                var isOtherGroup = row.getAttribute('data-other-group') === '1';
                if (!isOtherGroup) {
                    doAdd(row);
                    return;
                }

                // Moving a student out of another group is a meaningful
                // side effect (this deletes their only ehStudentsGroup row
                // and inserts a new one) - confirm inline before doing it,
                // rather than a jarring browser confirm() dialog.
                var existing = row.querySelector('.eh-assign-confirm');
                if (existing) { existing.remove(); return; }

                var otherGroupName = row.getAttribute('data-other-group-name') || 'another group';
                var confirmBox = document.createElement('div');
                confirmBox.className = 'eh-assign-confirm';
                confirmBox.innerHTML =
                    '<p></p>' +
                    '<div class="eh-assign-confirm-actions">' +
                        '<button type="button" class="eh-btn eh-btn-small eh-btn-primary">Yes, move them</button>' +
                        '<button type="button" class="eh-btn eh-btn-small eh-btn-cancel">Cancel</button>' +
                    '</div>';
                confirmBox.querySelector('p').textContent =
                    row.getAttribute('data-student-name') + ' is currently in ' + otherGroupName + '. Adding them here will move them out of that group.';
                row.appendChild(confirmBox);

                confirmBox.querySelectorAll('button')[0].addEventListener('click', function () {
                    confirmBox.remove();
                    doAdd(row);
                });
                confirmBox.querySelectorAll('button')[1].addEventListener('click', function () {
                    confirmBox.remove();
                });
            });
        }

        Array.prototype.forEach.call(rosterList.children, bindRosterRow);
        Array.prototype.forEach.call(availableList.children, bindAvailableRow);
        if (searchInput) searchInput.addEventListener('input', applySearchFilter);
    });
})();
