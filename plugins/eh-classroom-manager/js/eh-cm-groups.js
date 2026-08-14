document.addEventListener('DOMContentLoaded', function () {

    // Tab switching
    const tabs = document.querySelectorAll('.eh-tab');
    const tabPanes = document.querySelectorAll('.eh-tab-pane');

    tabs.forEach(function (tab) {
        tab.addEventListener('click', function () {
            const targetTab = this.getAttribute('data-tab');

            tabs.forEach(function (t) { t.classList.remove('active'); });
            tabPanes.forEach(function (pane) { pane.classList.remove('active'); });

            this.classList.add('active');
            const pane = document.getElementById(targetTab + '-tab');
            if (pane) pane.classList.add('active');

            const url = new URL(window.location);
            url.searchParams.set('tab', targetTab);
            window.history.pushState({}, '', url);
        });
    });

    // Delete confirmation
    const deleteButtons = document.querySelectorAll('.eh-btn-delete');
    const deleteForm = document.getElementById('delete-form');
    const deleteGroupIdInput = document.getElementById('delete-group-id');

    deleteButtons.forEach(function (button) {
        button.addEventListener('click', function (e) {
            e.preventDefault();
            const groupId = this.getAttribute('data-group-id');
            const groupName = this.getAttribute('data-group-name');

            if (confirm('Are you sure you want to delete "' + groupName + '"? This action cannot be undone.')) {
                deleteGroupIdInput.value = groupId;
                deleteForm.submit();
            }
        });
    });

    // Clear the add-group form after a successful submission
    const urlParams = new URLSearchParams(window.location.search);
    const hasSuccess = document.querySelector('.eh-alert-success');

    if (hasSuccess && !urlParams.has('tab')) {
        const addForm = document.querySelector('.eh-form');
        if (addForm) {
            const groupNameInput = addForm.querySelector('#eh_group_name');
            if (groupNameInput && groupNameInput.value) {
                setTimeout(function () {
                    groupNameInput.value = '';
                    groupNameInput.focus();
                }, 100);
            }
        }
    }
});
