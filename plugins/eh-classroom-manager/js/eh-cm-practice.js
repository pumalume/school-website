/**
 * Practice (record) + My Recordings tabs, [eh_student_dashboard]. Vanilla
 * JS, no jQuery. Talks to the eh_practice_* AJAX actions registered in
 * class-eh-cm-practice.php - every request is nonce-checked and re-scoped
 * server-side to the logged-in student, so this file only makes the UI
 * feel instant, it doesn't grant anything on its own. All DOM content
 * built from server data uses textContent/src, never innerHTML string
 * interpolation, so a picture label or filename can never be interpreted
 * as markup.
 */
(function () {
    'use strict';

    document.addEventListener('DOMContentLoaded', function () {
        if (typeof ehPracticeAjax === 'undefined') return;
        initPracticeTab();
        initMyRecordingsTab();
    });

    /* =====================================================================
       PRACTICE TAB (record)
    ===================================================================== */
    function initPracticeTab() {
        var chapterSelect = document.getElementById('eh-practice-chapter');
        if (!chapterSelect) return; // Practice tab isn't on this page, or has no chapters yet.

        var recordButton   = document.getElementById('eh-practice-start-btn');
        var stopButton     = document.getElementById('eh-practice-stop-btn');
        var uploadButton   = document.getElementById('eh-practice-upload-btn');
        var cancelButton   = document.getElementById('eh-practice-cancel-btn');

        var audioPlayback     = document.getElementById('eh-practice-preview');
        var practiceImage     = document.getElementById('eh-practice-image');
        var selectedMediaInput = document.getElementById('eh-practice-selected-media');

        var statusIcon = document.getElementById('eh-practice-status-icon');
        var statusMsg  = document.getElementById('eh-practice-status-msg');

        var timerDisplay   = document.getElementById('eh-practice-timer');
        var timerLabel     = document.getElementById('eh-practice-timer-label');
        var timerContainer = document.querySelector('.eh-practice-timer-container');

        var audioPlayerContainer   = document.querySelector('.eh-practice-audio-player');
        var uploadControlsContainer = document.querySelector('.eh-practice-upload-controls');

        // A single word takes a second or two; a full sentence needs more
        // room to breathe. Tune this one constant if it's not a good fit.
        var RECORDING_DURATION = 12;

        // How long a fogged/blurred picture is shown before the student
        // must press Start Recording or lose this turn. Short on purpose -
        // the fog is meant to give just enough of a hint to jog their
        // memory, not enough time (or clarity) to flip through a book and
        // look the answer up.
        var PREPARE_DURATION = 10;

        // Small pauses so a status message (a warning, or a success
        // confirmation) is actually readable before the next picture
        // silently replaces it.
        var ADVANCE_DELAY_MS = 1200;
        var TIMEOUT_ADVANCE_DELAY_MS = 1600;

        var countdownTimer = null;
        var advanceTimeout = null;
        var timerPhase = null; // 'prepare' | 'recording' | null
        var mediaRecorder = null;
        var micStream = null;
        var audioChunks = [];
        var recordedBlob = null;
        var selectedMimeType = null;

        var unrecordedImages = [];
        var recordedImages = [];
        var previouslyCompletedCount = 0;

        var isRecording = false;
        var wasAutoStopped = false;
        var currentMediaString = '';

        function checkBrowserSupport() {
            if (!navigator.mediaDevices || !window.MediaRecorder) {
                setStatus('✕', 'Voice recording is not supported in this browser. Try updating it, or use a different one.', true);
                recordButton.disabled = true;
                return false;
            }
            return true;
        }

        function setStatus(icon, message, isError) {
            if (statusIcon) statusIcon.textContent = icon || '';
            if (statusMsg) {
                statusMsg.textContent = message || '';
                statusMsg.style.color = isError ? '#c0392b' : '#2e7d32';
            }
        }

        function updateCounters() {
            var totalCompleted = previouslyCompletedCount + recordedImages.length;
            setStatus('📸', 'Done: ' + totalCompleted + ' | Left: ' + unrecordedImages.length);
        }

        function startUploadPulse() { uploadButton.classList.add('eh-practice-pulse'); }
        function stopUploadPulse() { uploadButton.classList.remove('eh-practice-pulse'); }

        // Always leaves Start disabled, even if unrecordedImages isn't
        // empty - callers that actually have a picture ready to show
        // re-enable it themselves via showNextFoggedPicture(). Without
        // this, the brief pause between a take ending and the next fogged
        // picture appearing (scheduleNextPicture()) left Start clickable
        // with no picture loaded and an empty media_string, which could
        // trigger a "blind" recording with nothing to upload it against.
        function resetUI() {
            clearInterval(countdownTimer);
            clearTimeout(advanceTimeout);
            timerPhase = null;
            if (timerContainer) timerContainer.classList.add('hidden');
            stopUploadPulse();

            recordButton.disabled = true;
            stopButton.disabled = true;
            uploadButton.disabled = true;
            cancelButton.disabled = true;

            if (audioPlayerContainer) audioPlayerContainer.classList.add('hidden');
            if (uploadControlsContainer) uploadControlsContainer.classList.add('hidden');

            practiceImage.classList.remove('eh-practice-image-fogged');
            practiceImage.removeAttribute('src');
            practiceImage.removeAttribute('alt');
            practiceImage.style.display = 'none';

            selectedMediaInput.value = '';
            audioPlayback.src = '';
            recordedBlob = null;
            audioChunks = [];

            if (mediaRecorder && mediaRecorder.state !== 'inactive') {
                mediaRecorder.stop();
            }
            if (micStream) {
                micStream.getTracks().forEach(function (t) { t.stop(); });
                micStream = null;
            }

            isRecording = false;
            wasAutoStopped = false;
            currentMediaString = '';
            updateCounters();
        }

        function pickNextImage() {
            if (!unrecordedImages.length) {
                setStatus('✓', 'All pictures in this chapter are done!');
                return null;
            }
            var index = Math.floor(Math.random() * unrecordedImages.length);
            var image = unrecordedImages.splice(index, 1)[0];
            recordedImages.push(image);
            updateCounters();
            return image;
        }

        function formatMediaString(str) {
            return (str || '').replace(/_/g, ' ');
        }

        /** Puts the picture currently "in progress" back into the pool - a turn was lost without a usable recording. */
        function recycleCurrentImage() {
            var recycled = recordedImages.pop();
            if (recycled) unrecordedImages.push(recycled);
            updateCounters();
        }

        /** After a short pause (so any status message is actually readable), shows the next fogged picture. */
        function scheduleNextPicture(delayMs) {
            clearTimeout(advanceTimeout);
            advanceTimeout = setTimeout(showNextFoggedPicture, delayMs);
        }

        /**
         * The heart of the new flow: a picture is shown right away (so
         * there's never empty space), but heavily blurred - just enough of
         * an "inkling" to jog memory, not a clear view - and only for
         * PREPARE_DURATION seconds before this turn is lost. Pressing Start
         * Recording removes the blur and begins the actual recording.
         */
        function showNextFoggedPicture() {
            clearInterval(countdownTimer);
            clearTimeout(advanceTimeout);
            if (timerContainer) timerContainer.classList.add('hidden');
            timerPhase = null;

            var image = pickNextImage();
            if (!image) {
                practiceImage.classList.remove('eh-practice-image-fogged');
                practiceImage.removeAttribute('src');
                practiceImage.removeAttribute('alt');
                practiceImage.style.display = 'none';
                recordButton.disabled = true;
                stopButton.disabled = true;
                return;
            }

            currentMediaString = image.media_string || '';
            practiceImage.src = image.media_url;
            practiceImage.alt = currentMediaString;
            practiceImage.style.display = 'block';
            practiceImage.classList.add('eh-practice-image-fogged');
            selectedMediaInput.value = currentMediaString;

            recordButton.disabled = false;
            stopButton.disabled = true;

            startPrepareCountdown();
            setStatus('👀', 'Get ready… press START RECORDING when you can guess it!');
        }

        function startPrepareCountdown() {
            timerPhase = 'prepare';
            if (timerLabel) timerLabel.textContent = 'Get ready:';
            var remaining = PREPARE_DURATION;
            timerDisplay.textContent = remaining;
            if (timerContainer) timerContainer.classList.remove('hidden');

            countdownTimer = setInterval(function () {
                remaining--;
                timerDisplay.textContent = remaining;
                if (remaining <= 0) {
                    clearInterval(countdownTimer);
                    handlePrepareTimeout();
                }
            }, 1000);
        }

        /** The student didn't press Start Recording in time - this turn is lost, not the picture: it goes back in the pool for a later turn. */
        function handlePrepareTimeout() {
            timerPhase = null;
            if (timerContainer) timerContainer.classList.add('hidden');
            recycleCurrentImage();
            practiceImage.classList.remove('eh-practice-image-fogged');
            practiceImage.removeAttribute('src');
            practiceImage.removeAttribute('alt');
            practiceImage.style.display = 'none';
            recordButton.disabled = true;
            setStatus('⏱', 'Too slow! Here comes another one…', true);
            scheduleNextPicture(TIMEOUT_ADVANCE_DELAY_MS);
        }

        chapterSelect.addEventListener('change', function () {
            var chapter = chapterSelect.value;
            if (!chapter) {
                setStatus('', 'Please choose a chapter.', true);
                recordButton.disabled = true;
                return;
            }

            var url = ehPracticeAjax.ajax_url
                + '?action=eh_practice_get_unrecorded'
                + '&nonce=' + encodeURIComponent(ehPracticeAjax.nonce)
                + '&chapter=' + encodeURIComponent(chapter);

            fetch(url)
                .then(function (r) { return r.json(); })
                .then(function (data) {
                    if (data.success && data.data) {
                        unrecordedImages = data.data.images || [];
                        recordedImages = [];
                        previouslyCompletedCount = data.data.completed_count || 0;
                    } else {
                        unrecordedImages = [];
                        recordedImages = [];
                        previouslyCompletedCount = 0;
                    }

                    resetUI(); // stop any in-progress timers/recording from a prior chapter, clear the old picture

                    if (!data.success || !data.data) {
                        recordButton.disabled = true;
                        setStatus('✕', (data.data && data.data.message) || 'No pictures found.', true);
                        return;
                    }

                    if (unrecordedImages.length === 0) {
                        recordButton.disabled = true;
                        setStatus('✓', 'You\'ve already recorded everything in this chapter!');
                    } else {
                        showNextFoggedPicture();
                    }
                })
                .catch(function () {
                    setStatus('✕', 'Could not load pictures. Check your connection.', true);
                });
        });

        function startRecording() {
            if (isRecording) return;
            if (!checkBrowserSupport()) return;

            isRecording = true;
            wasAutoStopped = false;
            recordButton.disabled = true;
            stopButton.disabled = false;

            navigator.mediaDevices.getUserMedia({ audio: true })
                .then(function (stream) {
                    micStream = stream;

                    var mimeTypes = ['audio/mp4', 'audio/webm;codecs=opus', 'audio/webm'];
                    selectedMimeType = mimeTypes.find(function (type) { return MediaRecorder.isTypeSupported(type); });
                    if (!selectedMimeType) throw new Error('No supported audio format found');

                    mediaRecorder = new MediaRecorder(stream, { mimeType: selectedMimeType, audioBitsPerSecond: 128000 });
                    audioChunks = [];

                    mediaRecorder.ondataavailable = function (e) {
                        if (e.data.size > 0) audioChunks.push(e.data);
                    };

                    mediaRecorder.onstop = function () {
                        if (micStream) {
                            micStream.getTracks().forEach(function (t) { t.stop(); });
                            micStream = null;
                        }

                        if (wasAutoStopped) {
                            recycleCurrentImage();

                            var word = formatMediaString(currentMediaString);

                            clearInterval(countdownTimer);
                            if (timerContainer) timerContainer.classList.add('hidden');
                            timerPhase = null;
                            if (audioPlayerContainer) audioPlayerContainer.classList.add('hidden');
                            if (uploadControlsContainer) uploadControlsContainer.classList.add('hidden');
                            practiceImage.classList.remove('eh-practice-image-fogged');
                            practiceImage.removeAttribute('src');
                            practiceImage.removeAttribute('alt');
                            practiceImage.style.display = 'none';
                            selectedMediaInput.value = '';
                            audioPlayback.src = '';
                            recordedBlob = null;
                            audioChunks = [];
                            isRecording = false;
                            wasAutoStopped = false;

                            recordButton.disabled = true;
                            stopButton.disabled = true;
                            uploadButton.disabled = true;
                            cancelButton.disabled = true;

                            setStatus('⏱', 'Time\'s up! Try "' + word + '" again.', true);
                            scheduleNextPicture(TIMEOUT_ADVANCE_DELAY_MS);
                        } else {
                            recordedBlob = new Blob(audioChunks, { type: selectedMimeType });
                            audioPlayback.src = URL.createObjectURL(recordedBlob);

                            if (audioPlayerContainer) audioPlayerContainer.classList.remove('hidden');
                            if (uploadControlsContainer) uploadControlsContainer.classList.remove('hidden');
                            uploadButton.disabled = false;
                            cancelButton.disabled = false;

                            isRecording = false;
                            startUploadPulse();
                            setStatus('⏹', 'Recording stopped. Press UPLOAD when you\'re happy with it!');
                        }
                    };

                    mediaRecorder.start();
                    timerPhase = 'recording';
                    if (timerLabel) timerLabel.textContent = 'Time left:';
                    setStatus('🔴', 'Recording…');

                    var remaining = RECORDING_DURATION;
                    timerDisplay.textContent = remaining;
                    if (timerContainer) timerContainer.classList.remove('hidden');

                    countdownTimer = setInterval(function () {
                        remaining--;
                        timerDisplay.textContent = remaining;
                        if (remaining <= 0) {
                            clearInterval(countdownTimer);
                            wasAutoStopped = true;
                            if (mediaRecorder && mediaRecorder.state !== 'inactive') mediaRecorder.stop();
                        }
                    }, 1000);
                })
                .catch(function (err) {
                    console.error('Recording error:', err);
                    setStatus('✕', 'Microphone access was denied or is unavailable.', true);
                    isRecording = false;
                    recordButton.disabled = false;
                });
        }

        // The picture is already showing (fogged) by the time this is
        // clickable - pickNextImage() ran back in showNextFoggedPicture().
        // This button only ends the "look" phase and arms the mic. No
        // timerPhase guard here on purpose: if getUserMedia() fails (mic
        // denied), startRecording()'s catch re-enables this button with no
        // prepare countdown running, and it needs to still work as a retry.
        recordButton.addEventListener('click', function () {
            clearInterval(countdownTimer);
            if (timerContainer) timerContainer.classList.add('hidden');
            timerPhase = null;
            recordButton.disabled = true;
            practiceImage.classList.remove('eh-practice-image-fogged');
            startRecording();
        });

        stopButton.addEventListener('click', function () {
            clearInterval(countdownTimer);
            wasAutoStopped = false;
            if (mediaRecorder && mediaRecorder.state !== 'inactive') mediaRecorder.stop();
            stopButton.disabled = true;
        });

        cancelButton.addEventListener('click', function () {
            stopUploadPulse();
            if (recordedImages.length) unrecordedImages.push(recordedImages.pop());
            resetUI();
            setStatus('✕', 'Recording cancelled.');
            scheduleNextPicture(ADVANCE_DELAY_MS);
        });

        uploadButton.addEventListener('click', function () {
            if (!recordedBlob) {
                setStatus('✕', 'Nothing to upload yet.', true);
                return;
            }

            stopUploadPulse();

            var chapter = chapterSelect.value || '';
            var mediaString = selectedMediaInput.value || '';
            var blobType = recordedBlob.type.split('/')[1].split(';')[0];
            var fileExt = blobType || 'mp4';
            var filename = mediaString + '.' + fileExt;

            var formData = new FormData();
            formData.append('action', 'eh_practice_upload_recording');
            formData.append('nonce', ehPracticeAjax.nonce);
            formData.append('audio_data', recordedBlob, filename);
            formData.append('media_string', mediaString);
            formData.append('chapter', chapter);

            setStatus('↻', 'Uploading…');
            uploadButton.disabled = true;
            cancelButton.disabled = true;

            fetch(ehPracticeAjax.ajax_url, { method: 'POST', body: formData })
                .then(function (r) { return r.json(); })
                .then(function (data) {
                    if (data.success) {
                        resetUI();
                        setStatus('✓', 'Uploaded!');
                        scheduleNextPicture(ADVANCE_DELAY_MS);
                    } else {
                        setStatus('✕', (data.data && data.data.message) || 'Upload failed.', true);
                        startUploadPulse();
                        uploadButton.disabled = false;
                        cancelButton.disabled = false;
                    }
                })
                .catch(function (err) {
                    console.error('Upload error:', err);
                    setStatus('✕', 'Upload failed. Check your connection and try again.', true);
                    startUploadPulse();
                    uploadButton.disabled = false;
                    cancelButton.disabled = false;
                });
        });

        if (!checkBrowserSupport()) return;
        resetUI();
    }

    /* =====================================================================
       MY RECORDINGS TAB (review your own)
    ===================================================================== */
    function initMyRecordingsTab() {
        var main = document.getElementById('eh-my-recordings-main');
        if (!main) return;

        var breadcrumb = document.getElementById('eh-my-recordings-breadcrumb');
        var currentChapter = null;

        function post(chapter) {
            var body = new URLSearchParams();
            body.set('action', 'eh_practice_get_my_recordings');
            body.set('nonce', ehPracticeAjax.nonce);
            if (chapter) body.set('chapter', chapter);
            return fetch(ehPracticeAjax.ajax_url, {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: body.toString(),
            }).then(function (r) { return r.json(); });
        }

        function clear(el) {
            while (el.firstChild) el.removeChild(el.firstChild);
        }

        function renderBreadcrumb() {
            clear(breadcrumb);

            var root = document.createElement('span');
            root.className = 'eh-recordings-crumb';
            root.textContent = 'My Recordings';
            root.addEventListener('click', function () {
                currentChapter = null;
                loadChapterList();
            });
            breadcrumb.appendChild(root);

            if (currentChapter) {
                var sep = document.createElement('span');
                sep.className = 'eh-recordings-crumb-sep';
                sep.textContent = '»';
                breadcrumb.appendChild(sep);

                var leaf = document.createElement('span');
                leaf.className = 'eh-recordings-crumb';
                leaf.textContent = 'Chapter ' + currentChapter;
                breadcrumb.appendChild(leaf);
            }
        }

        function loadChapterList() {
            renderBreadcrumb();
            clear(main);
            main.appendChild(loadingNode());

            post(null).then(function (res) {
                clear(main);
                if (!res.success || !res.data || !res.data.chapters || !res.data.chapters.length) {
                    main.appendChild(emptyNode('You haven’t made any recordings yet. Try the Practice tab!'));
                    return;
                }

                var grid = document.createElement('div');
                grid.className = 'eh-recordings-chapter-grid';
                res.data.chapters.forEach(function (chapterNumber) {
                    var tile = document.createElement('div');
                    tile.className = 'eh-recordings-chapter-tile';
                    tile.textContent = 'Chapter ' + chapterNumber;
                    tile.addEventListener('click', function () {
                        currentChapter = chapterNumber;
                        loadRecordings(chapterNumber);
                    });
                    grid.appendChild(tile);
                });
                main.appendChild(grid);
            }).catch(function () {
                clear(main);
                main.appendChild(errorNode());
            });
        }

        function loadRecordings(chapterNumber) {
            renderBreadcrumb();
            clear(main);
            main.appendChild(loadingNode());

            post(chapterNumber).then(function (res) {
                clear(main);
                if (!res.success || !res.data) {
                    main.appendChild(errorNode());
                    return;
                }

                // Shown above the recordings themselves, only when a
                // teacher has actually left a review for this chapter -
                // see EH_CM_Data::get_student_chapter_review()'s docblock
                // for why "no review yet" renders nothing rather than an
                // "incomplete" badge.
                if (res.data.review) {
                    main.appendChild(reviewBannerNode(res.data.review));
                }

                if (!res.data.recordings || !res.data.recordings.length) {
                    main.appendChild(emptyNode('No recordings found for this chapter.'));
                    return;
                }

                res.data.recordings.forEach(function (rec) {
                    var card = document.createElement('div');
                    card.className = 'eh-recordings-card';

                    if (rec.picture_url) {
                        var img = document.createElement('img');
                        img.className = 'eh-recordings-thumb';
                        img.src = rec.picture_url;
                        img.alt = rec.media_string || '';
                        img.onerror = function () { this.style.display = 'none'; };
                        card.appendChild(img);
                    }

                    var wrap = document.createElement('div');
                    wrap.className = 'eh-recordings-audio-wrap';

                    var label = document.createElement('p');
                    label.className = 'eh-recordings-label';
                    label.textContent = (rec.media_string || '').replace(/_/g, ' ');
                    wrap.appendChild(label);

                    var audio = document.createElement('audio');
                    audio.controls = true;
                    audio.setAttribute('controlsList', 'nodownload');
                    audio.preload = 'none';
                    audio.src = rec.audio_url;
                    wrap.appendChild(audio);

                    card.appendChild(wrap);
                    main.appendChild(card);
                });
            }).catch(function () {
                clear(main);
                main.appendChild(errorNode());
            });
        }

        function loadingNode() {
            var el = document.createElement('div');
            el.className = 'eh-recordings-empty';
            el.textContent = 'Loading…';
            return el;
        }

        function emptyNode(message) {
            var el = document.createElement('div');
            el.className = 'eh-recordings-empty';
            el.textContent = message;
            return el;
        }

        function errorNode() {
            var el = document.createElement('div');
            el.className = 'eh-recordings-error';
            el.textContent = 'Could not load your recordings. Please try again.';
            return el;
        }

        var REVIEW_STATUS_LABELS = {
            completed: '✓ Marked complete by your teacher',
            needs_revision: '✎ Your teacher asked for another try',
            incomplete: 'Reviewed - marked incomplete',
        };

        /** The teacher's review for the chapter being viewed - status line, their notes (if any), who left it. Colored via the same .eh-review-status-* classes the teacher's own Review Recordings screen uses, so the color language matches on both sides. */
        function reviewBannerNode(review) {
            var status = review.completion_status || 'incomplete';
            var banner = document.createElement('div');
            banner.className = 'eh-recordings-review-banner eh-review-status-' + status;

            var statusLine = document.createElement('p');
            statusLine.className = 'eh-recordings-review-status-line';
            statusLine.textContent = REVIEW_STATUS_LABELS[status] || REVIEW_STATUS_LABELS.incomplete;
            banner.appendChild(statusLine);

            if (review.teacher_notes) {
                var notes = document.createElement('p');
                notes.className = 'eh-recordings-review-notes';
                notes.textContent = '“' + review.teacher_notes + '”';
                banner.appendChild(notes);
            }

            if (review.reviewed_by_name) {
                var meta = document.createElement('p');
                meta.className = 'eh-recordings-review-meta';
                meta.textContent = '— ' + review.reviewed_by_name;
                banner.appendChild(meta);
            }

            return banner;
        }

        loadChapterList();
    }
})();
