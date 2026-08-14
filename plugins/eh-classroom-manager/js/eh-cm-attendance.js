jQuery(document).ready(function ($) {

    $('#eh-group-select').on('change', function () {
        var groupId = $(this).val();
        var container = $('#eh-attendance-content');

        if (!groupId) {
            container.empty();
            return;
        }

        container.html('<div class="eh-loading">Loading students...</div>');

        $.ajax({
            url: ehAttendanceAjax.ajax_url,
            type: 'POST',
            data: {
                action: 'eh_get_students',
                group_id: groupId,
                nonce: ehAttendanceAjax.nonce
            },
            success: function (response) {
                if (response.success && response.data.html) {
                    container.html(response.data.html);
                } else {
                    container.html('<p class="eh-error-message">' + (response.data || 'Failed to load students.') + '</p>');
                }
            },
            error: function () {
                container.html('<p class="eh-error-message">Error loading students. Please try again.</p>');
            }
        });
    });

    $(document).on('change', '.eh-attendance-checkbox', function () {
        var row = $(this).closest('.eh-student-row');
        if ($(this).is(':checked')) {
            row.addClass('checked');
        } else {
            row.removeClass('checked');
        }

        var button = $('#eh-select-all-btn');
        var checkboxes = $('.eh-attendance-checkbox');
        var checkedCount = checkboxes.filter(':checked').length;
        button.text(checkedCount === checkboxes.length ? 'Unmark All' : 'Mark All Present');
    });

    $(document).on('click', '#eh-select-all-btn', function () {
        var button = $(this);
        var checkboxes = $('.eh-attendance-checkbox');
        var allChecked = checkboxes.length === checkboxes.filter(':checked').length;

        if (allChecked) {
            checkboxes.prop('checked', false).trigger('change');
            button.text('Mark All Present');
        } else {
            checkboxes.prop('checked', true).trigger('change');
            button.text('Unmark All');
        }
    });

    $(document).on('click', '#eh-submit-attendance', function () {
        var button = $(this);
        var groupId = button.data('group-id');
        var checkedBoxes = $('.eh-attendance-checkbox:checked');

        if (checkedBoxes.length === 0) {
            alert('Please select at least one student.');
            return;
        }

        var attendance = [];
        checkedBoxes.each(function () {
            attendance.push($(this).val());
        });

        button.prop('disabled', true).addClass('loading');

        $.ajax({
            url: ehAttendanceAjax.ajax_url,
            type: 'POST',
            data: {
                action: 'eh_save_attendance',
                attendance: attendance,
                group_id: groupId,
                nonce: ehAttendanceAjax.nonce
            },
            success: function (response) {
                if (response.success) {
                    var successMsg = '<div class="eh-success-message">' + response.data.message + '</div>';
                    $('#eh-attendance-content').prepend(successMsg);
                    $('html, body').animate({
                        scrollTop: $('#eh-attendance-content').offset().top - 20
                    }, 300);
                } else {
                    alert('Error: ' + (response.data || 'Unknown error occurred'));
                    button.prop('disabled', false).removeClass('loading');
                }
            },
            error: function () {
                alert('Failed to submit attendance. Please try again.');
                button.prop('disabled', false).removeClass('loading');
            }
        });
    });
});
