document.addEventListener('DOMContentLoaded', function() {
    const form = document.getElementById('eh-group-form');
    if (!form) return;

    const assignButton = document.getElementById('eh-assign-button');
    const groupSelects = form.querySelectorAll('.eh-group-select');
    
    // Store initial values to track changes
    const initialValues = {};
    groupSelects.forEach(select => {
        initialValues[select.name] = select.value;
    });

    function checkChanges() {
        let formChanged = false;
        groupSelects.forEach(select => {
            if (select.value !== initialValues[select.name]) {
                formChanged = true;
            }
        });

        assignButton.disabled = !formChanged;
    }

    // Attach event listeners to all dropdowns
    groupSelects.forEach(select => {
        select.addEventListener('change', checkChanges);
    });
});
