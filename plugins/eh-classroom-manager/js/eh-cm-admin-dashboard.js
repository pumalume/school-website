/**
 * Admin tab, [eh_teacher_portal] (manage_options only): add-a-teacher form
 * and the Deactivate/Reactivate buttons in the Teachers table. Only ever
 * loaded for an admin (see EH_CM_Teacher_Portal::enqueue_assets()), but
 * every action it calls is re-checked server-side regardless - see
 * class-eh-cm-admin-dashboard.php.
 */
(function () {
    'use strict';

    document.addEventListener('DOMContentLoaded', function () {
        var container = document.getElementById('eh-admin-dashboard');
        if (!container || typeof ehAdminAjax === 'undefined') {
            return;
        }

        var addForm = document.getElementById('eh-admin-add-teacher-form');
        var addResult = document.getElementById('eh-admin-add-teacher-result');
        var addBtn = document.getElementById('eh-admin-add-teacher-btn');
        var teachersBody = document.getElementById('eh-admin-teachers-body');

        if (addForm) {
            addForm.addEventListener('submit', function (e) {
                e.preventDefault();
                if (addBtn.disabled) {
                    return;
                }
                addBtn.disabled = true;
                addResult.innerHTML = '';

                var formData = new FormData();
                formData.append('action', 'eh_admin_add_teacher');
                formData.append('nonce', ehAdminAjax.nonce);
                formData.append('first_name', document.getElementById('eh-admin-teacher-first').value);
                formData.append('last_name', document.getElementById('eh-admin-teacher-last').value);
                formData.append('email', document.getElementById('eh-admin-teacher-email').value);

                fetch(ehAdminAjax.ajax_url, { method: 'POST', body: formData, credentials: 'same-origin' })
                    .then(function (r) { return r.json(); })
                    .then(function (data) {
                        addBtn.disabled = false;
                        if (!data.success) {
                            addResult.innerHTML = '<div class="eh-alert eh-alert-error">' + escapeHtml(data.data || 'Could not create that account.') + '</div>';
                            return;
                        }
                        var d = data.data;
                        addResult.innerHTML =
                            '<div class="eh-alert eh-alert-success">' +
                            'Account created for <strong>' + escapeHtml(d.display_name) + '</strong>. ' +
                            'Username: <strong>' + escapeHtml(d.username) + '</strong> &middot; ' +
                            'Temporary password: <strong>' + escapeHtml(d.password) + '</strong>' +
                            '<br>Share these with the teacher now - this password is not shown again.' +
                            '</div>';

                        if (teachersBody && d.row_html) {
                            var emptyMsg = container.querySelector('.eh-no-groups');
                            if (emptyMsg) {
                                emptyMsg.remove();
                            }
                            var wrapper = document.createElement('tbody');
                            wrapper.innerHTML = d.row_html.trim();
                            var newRow = wrapper.firstElementChild;
                            if (newRow) {
                                teachersBody.appendChild(newRow);
                            }
                        }

                        addForm.reset();
                    })
                    .catch(function () {
                        addBtn.disabled = false;
                        addResult.innerHTML = '<div class="eh-alert eh-alert-error">Something went wrong. Please try again.</div>';
                    });
            });
        }

        if (teachersBody) {
            teachersBody.addEventListener('click', function (e) {
                var deactivateBtn = e.target.closest('.eh-admin-deactivate-btn');
                var reactivateBtn = e.target.closest('.eh-admin-reactivate-btn');
                if (!deactivateBtn && !reactivateBtn) {
                    return;
                }

                var btn = deactivateBtn || reactivateBtn;
                var row = btn.closest('tr');
                var userId = row ? row.getAttribute('data-user-id') : '';
                if (!userId) {
                    return;
                }

                if (deactivateBtn) {
                    var name = row.querySelector('.eh-group-current');
                    var confirmMsg = 'Deactivate ' + (name ? name.textContent : 'this teacher') +
                        '? They will be removed from all their groups and lose access to teacher tools. ' +
                        'Their account and past records are kept, and this can be undone.';
                    if (!window.confirm(confirmMsg)) {
                        return;
                    }
                }

                btn.disabled = true;

                var formData = new FormData();
                formData.append('action', deactivateBtn ? 'eh_admin_deactivate_teacher' : 'eh_admin_reactivate_teacher');
                formData.append('nonce', ehAdminAjax.nonce);
                formData.append('user_id', userId);

                fetch(ehAdminAjax.ajax_url, { method: 'POST', body: formData, credentials: 'same-origin' })
                    .then(function (r) { return r.json(); })
                    .then(function (data) {
                        if (!data.success) {
                            btn.disabled = false;
                            window.alert(data.data || 'Could not update that account.');
                            return;
                        }

                        var statusCell = row.querySelector('.eh-admin-teacher-status');
                        var actionCell = row.querySelector('.eh-admin-teacher-action');
                        if (deactivateBtn) {
                            statusCell.innerHTML = '<span class="eh-day-badge eh-day-missing">Deactivated</span>';
                            actionCell.innerHTML = '<button type="button" class="eh-btn eh-btn-small eh-admin-reactivate-btn">Reactivate</button>';
                            row.querySelector('td:nth-child(3)').textContent = '0';
                        } else {
                            statusCell.innerHTML = '<span class="eh-day-badge">Active</span>';
                            actionCell.innerHTML = '<button type="button" class="eh-btn eh-btn-small eh-btn-danger eh-admin-deactivate-btn">Deactivate</button>';
                        }
                    })
                    .catch(function () {
                        btn.disabled = false;
                        window.alert('Something went wrong. Please try again.');
                    });
            });
        }
    });

    function escapeHtml(str) {
        var div = document.createElement('div');
        div.textContent = String(str == null ? '' : str);
        return div.innerHTML;
    }
})();
