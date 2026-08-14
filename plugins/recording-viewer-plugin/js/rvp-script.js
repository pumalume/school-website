jQuery(document).ready(function($) {
    const $mainContainer = $('#rvp-main-content');
    const $breadcrumb = $('#rvp-breadcrumb');
    
    let currentPath = [];
    let currentGroupId = null; // Track group for save operations

    function renderView() {
        $mainContainer.empty();
        updateBreadcrumb();

        const currentLevel = currentPath.length;

        switch (currentLevel) {
            case 0: renderGroupList(); break;
            case 1: 
                currentGroupId = currentPath[0].id;
                renderChapterGrid(currentPath[0].id); 
                break;
            case 2: 
                fetchStudents(currentPath[0].id, currentPath[1].id); 
                break;
            case 3: 
                fetchRecordings(currentPath[2].id, currentPath[1].id); 
                break;
        }
    }

    /* ==================== Breadcrumb Capsules ==================== */
    function updateBreadcrumb() {
        let html = `<div class="rvp-crumb-capsule eh-breadcrumb" data-level="0" title="Groups">Groups</div>`;
        currentPath.forEach((item, index) => {
            html += ` <span class="rvp-breadcrumb-icon">»</span> `;
            html += `<div class="rvp-crumb-capsule eh-breadcrumb" data-level="${index + 1}" title="${item.name}">${item.name}</div>`;
        });
        $breadcrumb.html(html);
    }

    /* ==================== Group List ==================== */
    function renderGroupList() {
        let html = '<div class="rvp-student-list">';
        rvpInitialData.groups.forEach(g => {
            html += `<div class="rvp-student-card js-select-item" data-type="group" data-id="${g.groupId}" data-name="${g.groupName}" title="${g.groupName}">
                        ${g.groupName} <span>➔</span>
                    </div>`;
        });
        html += '</div>';
        $mainContainer.append(html);
    }

    /* ==================== Chapter Grid ==================== */
    function renderChapterGrid(groupId) {
        const chapters = rvpInitialData.chaptersByGroup[groupId] || [];
        let html = '<div class="rvp-chapter-grid">';
        chapters.forEach(chId => {
            html += `<div class="rvp-chapter-tile js-select-item" data-type="chapter" data-id="${chId}" data-name="Chapter ${chId}" title="Chapter ${chId}">
                        Chapter ${chId}
                    </div>`;
        });
        html += '</div>';
        $mainContainer.append(html);
    }

    /* ==================== Students ==================== */
    function fetchStudents(groupId, chapterId) {
        $mainContainer.html('<div class="shcp-loading-spinner">Loading...</div>');
        $.post(rvp_ajax_obj.ajax_url, {
            action: 'rvp_get_students_by_group_chapter',
            nonce: rvp_ajax_obj.nonce,
            group_id: groupId,
            chapter_id: chapterId
        }, (res) => { 
            if (res.success) renderStudentList(res.data.students, groupId, chapterId); 
        });
    }

    function renderStudentList(students, groupId, chapterId) {
        $mainContainer.empty();
        let html = '<div class="rvp-student-list">';
        students.forEach(s => {
            const statusClass = `status-${s.completion_status || 'incomplete'}`;
            html += `<div class="rvp-student-card ${statusClass} js-select-item" data-type="student" data-id="${s.studentId}" data-name="${s.firstName}" title="${s.firstName} ${s.lastName}">
                        ${s.firstName} ${s.lastName} <span>➔</span>
                    </div>`;
        });
        html += '</div>';
        $mainContainer.append(html);

        $mainContainer.append(`
            <div class="rvp-footer-actions">
                <button class="btn-danger-outline js-bulk-delete" data-group="${groupId}" data-chapter="${chapterId}">
                    🗑 Delete All Chapter ${chapterId} Recordings
                </button>
            </div>
        `);
    }

    /* ==================== Review List ==================== */
    function fetchRecordings(studentId, chapterId) {
        $mainContainer.html('<div class="shcp-loading-spinner">Loading...</div>');
        $.post(rvp_ajax_obj.ajax_url, {
            action: 'rvp_get_chapter_sentences',
            nonce: rvp_ajax_obj.nonce,
            student_id: studentId,
            chapter_id: chapterId,
            group_id: currentGroupId
        }, (res) => { 
            if (res.success) renderReviewList(res.data.sentences, res.data.completion_data, studentId, chapterId); 
        });
    }

    function renderReviewList(sentences, completion, studentId, chapterId) {
        $mainContainer.empty();
        
        sentences.forEach(s => {
            $mainContainer.append(`
                <div class="rvp-sentence-card" data-media="${s.media_string}">
                    <img src="${s.png_url}" class="rvp-thumbnail" onerror="this.src='https://placehold.co/36x36?text=None'">
                    <div class="rvp-audio-wrap">
                        <p class="rvp-media-label">${s.media_string}</p>
                        <audio controls src="${s.audio_url}"></audio>
                    </div>
                    <button class="rvp-delete-recording-btn" data-student="${studentId}" data-chapter="${chapterId}" data-media="${s.media_string}" title="Delete this recording">
                        🗑️
                    </button>
                </div>
            `);
        });

        const currentStatus = completion.completion_status || 'incomplete';
        
        $mainContainer.append(`
            <div class="rvp-feedback-section">
                <div class="rvp-status-selector">
                    <label class="rvp-radio-label">
                        <input type="radio" name="completion_status" value="incomplete" ${currentStatus === 'incomplete' ? 'checked' : ''}>
                        <span>Incomplete</span>
                    </label>
                    <label class="rvp-radio-label">
                        <input type="radio" name="completion_status" value="needs_revision" ${currentStatus === 'needs_revision' ? 'checked' : ''}>
                        <span>Needs Revision</span>
                    </label>
                    <label class="rvp-radio-label">
                        <input type="radio" name="completion_status" value="completed" ${currentStatus === 'completed' ? 'checked' : ''}>
                        <span>Complete</span>
                    </label>
                </div>
                <textarea id="rvp-notes-input" placeholder="Add notes for this student's chapter...">${completion.teacher_notes || ''}</textarea>
                <button class="rvp-admin-btn btn-save js-save-status" data-student="${studentId}" data-chapter="${chapterId}">Save Review</button>
            </div>
            <div class="rvp-footer-actions">
                <button class="btn-danger-outline js-delete-student-chapter" data-student="${studentId}" data-chapter="${chapterId}">
                    🗑 Delete Student Chapter
                </button>
            </div>
        `);
    }

    /* ==================== Save Status Handler ==================== */
    $mainContainer.on('click', '.js-save-status', function() {
        const $btn = $(this);
        const studentId = $btn.data('student');
        const chapterId = $btn.data('chapter');
        const completionStatus = $('input[name="completion_status"]:checked').val();
        const teacherNotes = $('#rvp-notes-input').val();

        if (!currentGroupId) {
            alert('Error: Group ID not found');
            return;
        }

        $btn.prop('disabled', true).text('Saving...');

        $.post(rvp_ajax_obj.ajax_url, {
            action: 'rvp_save_completion_status',
            nonce: rvp_ajax_obj.nonce,
            student_id: studentId,
            chapter_id: chapterId,
            group_id: currentGroupId,
            completion_status: completionStatus,
            teacher_notes: teacherNotes
        }, function(res) {
            if (res.success) {
                alert('Review saved successfully!');
                $btn.text('Save Review');
            } else {
                alert('Error: ' + (res.data.message || 'Unknown error'));
                $btn.text('Save Review');
            }
            $btn.prop('disabled', false);
        }).fail(function() {
            alert('Network error occurred');
            $btn.prop('disabled', false).text('Save Review');
        });
    });

    /* ==================== Bulk Delete Handler ==================== */
    $mainContainer.on('click', '.js-bulk-delete', function() {
        const groupId = $(this).data('group');
        const chapterId = $(this).data('chapter');
        
        if (!confirm(`Are you sure you want to delete ALL recordings for Chapter ${chapterId} in this group? This cannot be undone.`)) {
            return;
        }

        $.post(rvp_ajax_obj.ajax_url, {
            action: 'rvp_bulk_delete_chapter',
            nonce: rvp_ajax_obj.nonce,
            group_id: groupId,
            chapter_id: chapterId
        }, function(res) {
            if (res.success) {
                alert('All chapter recordings deleted successfully');
                currentPath.pop();
                renderView();
            } else {
                alert('Error: ' + (res.data.message || 'Unknown error'));
            }
        });
    });

    /* ==================== Delete Individual Recording Handler ==================== */
    $mainContainer.on('click', '.rvp-delete-recording-btn', function() {
        const $btn = $(this);
        const studentId = $btn.data('student');
        const chapterId = $btn.data('chapter');
        const mediaString = $btn.data('media');
        const $card = $btn.closest('.rvp-sentence-card');

        $.post(rvp_ajax_obj.ajax_url, {
            action: 'rvp_delete_audio_file',
            nonce: rvp_ajax_obj.nonce,
            student_id: studentId,
            chapter_id: chapterId,
            media_string: mediaString
        }, function(res) {
            if (res.success) {
                $card.fadeOut(300, function() {
                    $(this).remove();
                    
                    // Check if any recordings remain
                    const remainingCards = $('.rvp-sentence-card').length;
                    if (remainingCards === 0) {
                        alert('All recordings have been deleted.');
                        currentPath.pop();
                        renderView();
                    }
                });
            } else {
                alert('Error: ' + (res.data.message || 'Failed to delete recording'));
            }
        }).fail(function() {
            alert('Network error occurred');
        });
    });

    /* ==================== Delete Student Chapter Handler ==================== */
    $mainContainer.on('click', '.js-delete-student-chapter', function() {
        const studentId = $(this).data('student');
        const chapterId = $(this).data('chapter');
        
        if (!confirm('Are you sure you want to delete this student\'s chapter? This cannot be undone.')) {
            return;
        }

        $.post(rvp_ajax_obj.ajax_url, {
            action: 'rvp_delete_student_chapter',
            nonce: rvp_ajax_obj.nonce,
            student_id: studentId,
            chapter_id: chapterId
        }, function(res) {
            if (res.success) {
                alert('Student chapter deleted successfully');
                currentPath.pop();
                renderView();
            } else {
                alert('Error: ' + (res.data.message || 'Unknown error'));
            }
        });
    });

    /* ==================== Click Handlers ==================== */
    $mainContainer.on('click', '.js-select-item', function() {
        currentPath.push({ 
            type: $(this).data('type'), 
            id: $(this).data('id'), 
            name: $(this).data('name') 
        });
        renderView();
    });

    $breadcrumb.on('click', '.eh-breadcrumb', function() {
        currentPath = currentPath.slice(0, $(this).data('level'));
        renderView();
    });

    renderView();
});