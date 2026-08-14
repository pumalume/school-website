document.addEventListener('DOMContentLoaded', function() {
    
    // Tab Switching
    const tabs = document.querySelectorAll('.eh-tab');
    const tabPanes = document.querySelectorAll('.eh-tab-pane');
    
    tabs.forEach(tab => {
        tab.addEventListener('click', function() {
            const targetTab = this.getAttribute('data-tab');
            
            // Remove active class from all tabs and panes
            tabs.forEach(t => t.classList.remove('active'));
            tabPanes.forEach(pane => pane.classList.remove('active'));
            
            // Add active class to clicked tab and corresponding pane
            this.classList.add('active');
            document.getElementById(targetTab + '-tab').classList.add('active');
            
            // Update URL without page reload (optional)
            const url = new URL(window.location);
            url.searchParams.set('tab', targetTab);
            window.history.pushState({}, '', url);
        });
    });
    
    // Delete Confirmation
    const deleteButtons = document.querySelectorAll('.eh-btn-delete');
    const deleteForm = document.getElementById('delete-form');
    const deleteGroupIdInput = document.getElementById('delete-group-id');
    
    deleteButtons.forEach(button => {
        button.addEventListener('click', function(e) {
            e.preventDefault();
            
            const groupId = this.getAttribute('data-group-id');
            const groupName = this.getAttribute('data-group-name');
            
            if (confirm(`Are you sure you want to delete "${groupName}"? This action cannot be undone.`)) {
                deleteGroupIdInput.value = groupId;
                deleteForm.submit();
            }
        });
    });
    
    // Clear form after successful add (stays on same tab)
    const urlParams = new URLSearchParams(window.location.search);
    const hasSuccess = document.querySelector('.eh-alert-success');
    
    if (hasSuccess && !urlParams.has('tab')) {
        // If we just added a group successfully, clear the form
        const addForm = document.querySelector('.eh-form');
        if (addForm) {
            const groupNameInput = addForm.querySelector('#eh_group_name');
            if (groupNameInput && groupNameInput.value) {
                // Keep user on add tab after successful submission
                setTimeout(() => {
                    groupNameInput.value = '';
                    groupNameInput.focus();
                }, 100);
            }
        }
    }
});