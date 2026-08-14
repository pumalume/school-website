jQuery(document).ready(function ($) {

    $('#gar-group-select').on('change', function () {
        var groupId = $(this).val();

        if (!groupId) {
            $('#gar-attendance-results').html('');
            return;
        }

        $('#gar-attendance-results').html('<div class="eh-loading">Loading attendance...</div>');

        $.post(garAttendance.ajaxurl, {
            action: 'gar_get_group_attendance',
            group_id: groupId,
            nonce: garAttendance.nonce
        }, function (response) {
            if (response.success) {
                $('#gar-attendance-results').html(response.data.html);
            } else {
                $('#gar-attendance-results').html('<p class="eh-error-message">' + (response.data || 'Error loading data.') + '</p>');
            }
        }).fail(function () {
            $('#gar-attendance-results').html('<p class="eh-error-message">AJAX call failed. Check console.</p>');
        });
    });
});
