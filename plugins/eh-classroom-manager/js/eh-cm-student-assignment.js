document.addEventListener('DOMContentLoaded', function () {
    const form = document.getElementById('eh-group-form');
    if (!form) return;

    const assignButton = document.getElementById('eh-assign-button');
    const groupSelects = form.querySelectorAll('.eh-group-select');

    const initialValues = {};
    groupSelects.forEach(function (select) {
        initialValues[select.name] = select.value;
    });

    function checkChanges() {
        let formChanged = false;
        groupSelects.forEach(function (select) {
            if (select.value !== initialValues[select.name]) {
                formChanged = true;
            }
        });
        assignButton.disabled = !formChanged;
    }

    groupSelects.forEach(function (select) {
        select.addEventListener('change', checkChanges);
    });
});
