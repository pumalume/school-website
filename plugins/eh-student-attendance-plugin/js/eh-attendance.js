jQuery(document).ready(function($) {
    
    // Handle group selection
    $('#eh-group-select').on('change', function() {
        var groupId = $(this).val();
        var container = $('#eh-attendance-content');
        
        if (!groupId) {
            container.empty();
            return;
        }
        
        // Show loading state
        container.html('<div class="eh-loading">Loading students...</div>');
        
        // Fetch students
        $.ajax({
            url: ehAttendanceAjax.ajax_url,
            type: 'POST',
            data: {
                action: 'eh_get_students',
                group_id: groupId,
                nonce: ehAttendanceAjax.nonce
            },
            success: function(response) {
                if (response.success && response.data.html) {
                    container.html(response.data.html);
                } else {
                    container.html('<p class="eh-error-message">Failed to load students.</p>');
                }
            },
            error: function() {
                container.html('<p class="eh-error-message">Error loading students. Please try again.</p>');
            }
        });
    });
    
    // Handle checkbox change (visual feedback)
    $(document).on('change', '.eh-attendance-checkbox', function() {
        var row = $(this).closest('.eh-student-row');
        
        if ($(this).is(':checked')) {
            row.addClass('checked');
        } else {
            row.removeClass('checked');
        }
    });
    
    // Handle "Mark All Present" button
    $(document).on('click', '#eh-select-all-btn', function() {
        var button = $(this);
        var checkboxes = $('.eh-attendance-checkbox');
        var allChecked = checkboxes.length === checkboxes.filter(':checked').length;
        
        if (allChecked) {
            // Uncheck all
            checkboxes.prop('checked', false).trigger('change');
            button.text('Mark All Present');
        } else {
            // Check all
            checkboxes.prop('checked', true).trigger('change');
            button.text('Unmark All');
        }
    });
    
    // Handle submit attendance
    $(document).on('click', '#eh-submit-attendance', function() {
        var button = $(this);
        var checkedBoxes = $('.eh-attendance-checkbox:checked');
        
        if (checkedBoxes.length === 0) {
            alert('Please select at least one student.');
            return;
        }
        
        // Get student IDs
        var attendance = [];
        checkedBoxes.each(function() {
            attendance.push($(this).val());
        });
        
        // Disable button and show loading
        button.prop('disabled', true).addClass('loading');
        
        // Submit attendance
        $.ajax({
            url: ehAttendanceAjax.ajax_url,
            type: 'POST',
            data: {
                action: 'eh_save_attendance',
                attendance: attendance,
                nonce: ehAttendanceAjax.nonce
            },
            success: function(response) {
                if (response.success) {
                    // Show success message briefly
                    var successMsg = '<div class="eh-success-message">' + 
                                    response.data.message + 
                                    '</div>';
                    $('#eh-attendance-content').prepend(successMsg);
                    
                    // Scroll to top to see message
                    $('html, body').animate({
                        scrollTop: $('#eh-attendance-content').offset().top - 20
                    }, 300);
                    
                    // Redirect to teacher page after 2 seconds
                    setTimeout(function() {
                        window.location.href = '/teacher/';
                    }, 2000);
                    
                } else {
                    alert('Error: ' + (response.data || 'Unknown error occurred'));
                    // Re-enable button on error
                    button.prop('disabled', false).removeClass('loading');
                }
            },
            error: function() {
                alert('Failed to submit attendance. Please try again.');
                // Re-enable button on error
                button.prop('disabled', false).removeClass('loading');
            }
        });
    });
    
    // Update "Select All" button text based on current state
    $(document).on('change', '.eh-attendance-checkbox', function() {
        var button = $('#eh-select-all-btn');
        var checkboxes = $('.eh-attendance-checkbox');
        var checkedCount = checkboxes.filter(':checked').length;
        
        if (checkedCount === checkboxes.length) {
            button.text('Unmark All');
        } else {
            button.text('Mark All Present');
        }
    });
});