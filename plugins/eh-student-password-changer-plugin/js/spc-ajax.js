jQuery(document).ready(function($) {
    
    // Handle group selection change
    $('#spc-group-select').on('change', function() {
        var selectedGroupId = $(this).val();
        
        if (selectedGroupId) {
            // Show loading state
            $('#spc-students-list').html('<p style="text-align:center;padding:40px;color:#666;">Loading students...</p>');
            
            var data = {
                'action': 'spc_get_students_by_group',
                'group_id': selectedGroupId,
                'security': spc_ajax_object.nonce
            };
            
            $.post(spc_ajax_object.ajax_url, data, function(response) {
                $('#spc-students-list').html(response);
            });
        } else {
            $('#spc-students-list').empty();
        }
    });
    
    // Handle password reset button click
    $(document).on('click', '.spc-reset-btn', function() {
        var button = $(this);
        var userId = button.data('user-id');
        var card = button.closest('.spc-student-card');
        var passwordValue = card.find('.spc-password-value');
        var passwordPlaceholder = passwordValue.find('.spc-password-placeholder');
        var passwordText = passwordValue.find('.spc-password-text');
        var copyBtn = card.find('.spc-copy-btn');
        
        // Disable button and show loading state
        button.prop('disabled', true).text('Resetting...');
        
        $.post(spc_ajax_object.ajax_url, {
            action: 'spc_reset_password',
            user_id: userId,
            security: spc_ajax_object.nonce
        }, function(response) {
            if (response.success && response.data.password) {
                var newPassword = response.data.password;
                
                // Update UI
                passwordPlaceholder.hide();
                passwordText.text(newPassword).show();
                copyBtn.show();
                
                // Store password in data attribute for copy function
                passwordValue.attr('data-password', newPassword);
                
                // Add success styling to card
                card.addClass('password-reset');
                
                // Remove success styling after 2 seconds
                setTimeout(function() {
                    card.removeClass('password-reset');
                }, 2000);
                
            } else if (response.data && response.data.message) {
                alert('Error: ' + response.data.message);
            }
        }).fail(function() {
            alert('An error occurred. Please try again.');
        }).always(function() {
            // Re-enable button
            button.prop('disabled', false).text('Reset Password');
        });
    });
    
    // Handle copy to clipboard
    $(document).on('click', '.spc-copy-btn', function() {
        var button = $(this);
        var card = button.closest('.spc-student-card');
        var password = card.find('.spc-password-value').attr('data-password');
        
        if (!password) {
            return;
        }
        
        // Copy to clipboard
        if (navigator.clipboard && navigator.clipboard.writeText) {
            // Modern clipboard API
            navigator.clipboard.writeText(password).then(function() {
                showCopySuccess(button);
            }).catch(function(err) {
                console.error('Failed to copy:', err);
                fallbackCopy(password, button);
            });
        } else {
            // Fallback for older browsers
            fallbackCopy(password, button);
        }
    });
    
    // Show copy success feedback
    function showCopySuccess(button) {
        var originalText = button.text();
        button.addClass('copied').text('✓');
        
        setTimeout(function() {
            button.removeClass('copied').text(originalText);
        }, 1500);
    }
    
    // Fallback copy method for older browsers
    function fallbackCopy(text, button) {
        var textarea = $('<textarea>');
        textarea.val(text);
        textarea.css({
            position: 'fixed',
            top: 0,
            left: 0,
            width: '1px',
            height: '1px',
            padding: 0,
            border: 'none',
            outline: 'none',
            boxShadow: 'none',
            background: 'transparent'
        });
        
        $('body').append(textarea);
        textarea[0].select();
        
        try {
            var successful = document.execCommand('copy');
            if (successful) {
                showCopySuccess(button);
            } else {
                alert('Copy failed. Please copy manually: ' + text);
            }
        } catch (err) {
            alert('Copy failed. Please copy manually: ' + text);
        }
        
        textarea.remove();
    }
});