jQuery(document).ready(function ($) {


    $('#gar-group-select').on('change', function () {
        let group_id = $(this).val();
       

        if (!group_id) {
            $('#gar-attendance-results').html('');
            return;
        }

        $.post(garAttendance.ajaxurl, {
            action: 'gar_get_group_attendance',
            group_id: group_id
        }, function (response) {
           

            if (response.success) {
                $('#gar-attendance-results').html(response.data.html);
            } else {
                $('#gar-attendance-results').html('<p>Error loading data.</p>');
            }
        }).fail(function(jqXHR, textStatus, errorThrown) {
           
            $('#gar-attendance-results').html('<p>AJAX call failed. Check console.</p>');
        });
    });
});
