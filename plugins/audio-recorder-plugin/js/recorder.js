document.addEventListener('DOMContentLoaded', function () {

    /* =========================
       ELEMENT REFERENCES
    ========================= */
    const chapterSelect = document.getElementById('arp-chapter-select');
    if (!chapterSelect) return;

    const recordButton = document.getElementById('arp-start-btn');
    const stopButton = document.getElementById('arp-stop-btn');
    const uploadButton = document.getElementById('arp-upload-btn');
    const cancelButton = document.getElementById('arp-cancel-btn');

    const audioPlayback = document.getElementById('arp-audio-preview');
    const randomImage = document.getElementById('arp-random-image');
    const selectedImageInput = document.getElementById('arp-selected-image');

    const statusIcon = document.getElementById('arp-status-icon');
    const statusMsg = document.getElementById('arp-status-msg');

    const timerDisplay = document.getElementById('arp-timer-display');
    const timerContainer = document.querySelector('.arp-timer-container');

    const audioPlayerContainer = document.querySelector('.arp-audio-player');
    const uploadControlsContainer = document.querySelector('.arp-upload-controls');

    /* =========================
       STATE
    ========================= */
    const RECORDING_DURATION = 7;

    let countdownTimer = null;
    let mediaRecorder = null;
    let micStream = null;
    let audioChunks = [];
    let recordedBlob = null;
    let selectedMimeType = null;

    let unrecordedImages = [];
    let recordedImages = [];
    let previouslyCompletedCount = 0;

    let isRecording = false;
    let wasAutoStopped = false;
    let currentImageString = '';

    /* =========================
       BROWSER COMPATIBILITY CHECK
    ========================= */
    function checkBrowserSupport() {
        if (!navigator.mediaDevices || !window.MediaRecorder) {
            setStatus('✕', 'Ses kaydı desteklenmiyor. iOS 14+ sürümüne güncelleyin veya modern bir tarayıcı kullanın.', true);
            recordButton.disabled = true;
            return false;
        }
        return true;
    }

    /* =========================
       STATUS
    ========================= */
    function setStatus(icon, message, isError = false) {
        if (statusIcon) statusIcon.textContent = icon || '';
        if (statusMsg) {
            statusMsg.textContent = message || '';
            statusMsg.style.color = isError ? 'red' : 'green';
        }
    }

    function updateCounters() {
        const totalCompleted = previouslyCompletedCount + recordedImages.length;
        setStatus('📸', `Tamamlanan: ${totalCompleted} | Kalan: ${unrecordedImages.length}`);
    }

    /* =========================
       UPLOAD BUTTON PULSE
    ========================= */
    function startUploadPulse() {
        console.log('Adding pulse class');
        uploadButton.classList.add('arp-pulse');
        console.log('Button classes:', uploadButton.className);
    }

    function stopUploadPulse() {
        uploadButton.classList.remove('arp-pulse');
    }

    /* =========================
       RESET UI
    ========================= */
    function resetUI() {
        clearInterval(countdownTimer);
        timerContainer?.classList.add('hidden');

        stopUploadPulse();

        recordButton.disabled = unrecordedImages.length === 0;
        stopButton.disabled = true;
        uploadButton.disabled = true;
        cancelButton.disabled = true;

        audioPlayerContainer?.classList.add('hidden');
        uploadControlsContainer?.classList.add('hidden');

        randomImage.removeAttribute('src');
        randomImage.removeAttribute('alt');
        randomImage.style.display = 'none';

        selectedImageInput.value = '';
        audioPlayback.src = '';
        recordedBlob = null;
        audioChunks = [];

        if (mediaRecorder && mediaRecorder.state !== 'inactive') {
            mediaRecorder.stop();
        }
        if (micStream) {
            micStream.getTracks().forEach(t => t.stop());
            micStream = null;
        }

        isRecording = false;
        wasAutoStopped = false;
        currentImageString = '';
        updateCounters();
    }

    /* =========================
       IMAGE SELECTION
    ========================= */
    function pickNextImage() {
        if (!unrecordedImages.length) {
            setStatus('✓', 'Tüm görseller kaydedildi.');
            return null;
        }
        const index = Math.floor(Math.random() * unrecordedImages.length);
        const image = unrecordedImages.splice(index, 1)[0];
        recordedImages.push(image);
        updateCounters();
        return image;
    }

    /* =========================
       FORMAT MEDIA STRING
    ========================= */
    function formatMediaString(str) {
        return str.replace(/_/g, ' ');
    }

    /* =========================
       CHAPTER CHANGE
    ========================= */
    /* =========================
   CHAPTER CHANGE
========================= */
    chapterSelect.addEventListener('change', function () {
        const chapter = chapterSelect.value;
        if (!chapter) {
            setStatus('', 'Lütfen bir bölüm seçin.', true);
            recordButton.disabled = true;
            return;
        }
    
        // This AJAX call must return only the images that HAVE NOT been recorded yet
        fetch(`${arp_vars.ajax_url}?action=arp_get_unrecorded_images&chapter=${encodeURIComponent(chapter)}`)
            .then(r => r.json())
            .then(data => {
                if (data.success && data.data) {
                    // 1. Load only the unrecorded images into our state
                    unrecordedImages = data.data.images || []; 
                    recordedImages = [];
                    
                    // 2. Store the count of what they did in previous sessions
                    previouslyCompletedCount = data.data.completed_count || 0;
                    
                    // 3. Disable the record button if there is nothing left to do
                    recordButton.disabled = unrecordedImages.length === 0;
                    
                    if (unrecordedImages.length === 0) {
                        setStatus('✓', 'Bu bölümdeki tüm kayıtları zaten tamamladınız!');
                    } else {
                        setStatus('✔', 'Görseller yüklendi. Kayda hazır.');
                    }
                } else {
                    // Handle errors or empty chapters
                    unrecordedImages = [];
                    recordedImages = [];
                    previouslyCompletedCount = 0;
                    recordButton.disabled = true;
                    setStatus('✕', data.data?.message || 'Görsel bulunamadı.', true);
                }
                resetUI();
            })
            .catch(() => {
                setStatus('✕', 'Görseller yüklenemedi. Bağlantınızı kontrol edin.', true);
            });
    });

    /* =========================
       RECORDING
    ========================= */
    function startRecording() {
        if (isRecording) {
            setStatus('⚠️', 'Kayıt zaten devam ediyor.');
            return;
        }

        if (!checkBrowserSupport()) return;

        isRecording = true;
        wasAutoStopped = false;
        recordButton.disabled = true;
        stopButton.disabled = false;

        navigator.mediaDevices.getUserMedia({ audio: true })
            .then(stream => {
                micStream = stream;

                const mimeTypes = ['audio/mp4', 'audio/webm;codecs=opus', 'audio/webm'];
                selectedMimeType = mimeTypes.find(type => MediaRecorder.isTypeSupported(type));

                if (!selectedMimeType) {
                    throw new Error('No supported audio format found');
                }

                mediaRecorder = new MediaRecorder(stream, {
                    mimeType: selectedMimeType,
                    audioBitsPerSecond: 128000
                });

                audioChunks = [];

                mediaRecorder.ondataavailable = e => {
                    if (e.data.size > 0) audioChunks.push(e.data);
                };

                mediaRecorder.onstop = () => {
                    // Stop mic tracks
                    if (micStream) {
                        micStream.getTracks().forEach(t => t.stop());
                        micStream = null;
                    }

                    if (wasAutoStopped) {
                        // Recycle image back to unrecorded pool
                        const recycledImage = recordedImages.pop();
                        if (recycledImage) {
                            unrecordedImages.push(recycledImage);
                        }

                        // Get the readable word for the student
                        const word = formatMediaString(currentImageString);

                        // Reset UI manually — avoids calling mediaRecorder.stop() again
                        clearInterval(countdownTimer);
                        timerContainer?.classList.add('hidden');
                        audioPlayerContainer?.classList.add('hidden');
                        uploadControlsContainer?.classList.add('hidden');
                        randomImage.removeAttribute('src');
                        randomImage.removeAttribute('alt');
                        randomImage.style.display = 'none';
                        selectedImageInput.value = '';
                        audioPlayback.src = '';
                        recordedBlob = null;
                        audioChunks = [];
                        isRecording = false;
                        wasAutoStopped = false;

                        recordButton.disabled = unrecordedImages.length === 0;
                        stopButton.disabled = true;
                        uploadButton.disabled = true;
                        cancelButton.disabled = true;

                        // Show the answer — message stays until next Start press
                        statusIcon.textContent = '⏱';
                        statusMsg.textContent = `Süre doldu! "${word}" ifadesini tekrar çalış.`;
                        statusMsg.style.color = 'red';

                    } else {
                        // User stopped manually — show preview and upload controls
                        recordedBlob = new Blob(audioChunks, { type: selectedMimeType });
                        audioPlayback.src = URL.createObjectURL(recordedBlob);

                        audioPlayerContainer?.classList.remove('hidden');
                        uploadControlsContainer?.classList.remove('hidden');
                        uploadButton.disabled = false;
                        cancelButton.disabled = false;

                        isRecording = false;
                        startUploadPulse();
                        setStatus('⏹', 'Kayıt durduruldu. Şimdi YÜKLE\'ye bas!');
                    }
                };

                mediaRecorder.start();
                setStatus('🔴', 'Kaydediliyor…');

                let remaining = RECORDING_DURATION;
                timerDisplay.textContent = remaining;
                timerContainer?.classList.remove('hidden');

                countdownTimer = setInterval(() => {
                    remaining--;
                    timerDisplay.textContent = remaining;
                    if (remaining <= 0) {
                        clearInterval(countdownTimer);
                        wasAutoStopped = true;
                        if (mediaRecorder && mediaRecorder.state !== 'inactive') {
                            mediaRecorder.stop();
                        }
                    }
                }, 1000);
            })
            .catch(err => {
                console.error('Recording error:', err);
                setStatus('✕', 'Mikrofon erişimi reddedildi veya kullanılamıyor.', true);
                isRecording = false;
                recordButton.disabled = false;
            });
    }

    /* =========================
       BUTTONS
    ========================= */
    recordButton.addEventListener('click', () => {
        const image = pickNextImage();
        if (!image) return;

        currentImageString = image.media_string || '';
        randomImage.src = image.media_url;
        randomImage.alt = currentImageString;
        randomImage.style.display = 'block';
        selectedImageInput.value = currentImageString;

        startRecording();
    });

    stopButton.addEventListener('click', () => {
        clearInterval(countdownTimer);
        wasAutoStopped = false;
        if (mediaRecorder && mediaRecorder.state !== 'inactive') {
            mediaRecorder.stop();
        }
        stopButton.disabled = true;
    });

    cancelButton.addEventListener('click', () => {
        stopUploadPulse();
        if (recordedImages.length) {
            unrecordedImages.push(recordedImages.pop());
        }
        resetUI();
        setStatus('✕', 'Kayıt iptal edildi.');
    });

    uploadButton.addEventListener('click', () => {
        if (!recordedBlob) {
            setStatus('✕', 'Yüklenecek ses yok.', true);
            return;
        }

        stopUploadPulse();

        const userId = arp_vars.user_id || 'guest';
        const chapter = chapterSelect.value || 'unknown';
        const imageName = selectedImageInput.value || 'recording';

        const blobType = recordedBlob.type.split('/')[1].split(';')[0];
        const fileExt = blobType || 'mp4';
        const filename = `${chapter}_${userId}_${imageName}_${Date.now()}.${fileExt}`;

        const formData = new FormData();
        formData.append('action', 'arp_upload_audio');
        formData.append('audio_data', recordedBlob, filename);
        formData.append('image_name', imageName);
        formData.append('chapter', chapter);

        setStatus('↻', 'Yükleniyor…');
        uploadButton.disabled = true;
        cancelButton.disabled = true;

        fetch(arp_vars.ajax_url, { method: 'POST', body: formData })
            .then(r => r.json())
            .then(data => {
                if (data.success) {
                    setStatus('✓', 'Yükleme başarılı!');
                    resetUI();
                } else {
                    setStatus('✕', data.data?.message || 'Yükleme başarısız.', true);
                    startUploadPulse();
                    uploadButton.disabled = false;
                    cancelButton.disabled = false;
                }
            })
            .catch(err => {
                console.error('Upload error:', err);
                setStatus('✕', 'Yükleme başarısız. Bağlantınızı kontrol edin.', true);
                startUploadPulse();
                uploadButton.disabled = false;
                cancelButton.disabled = false;
            });
    });

    if (!checkBrowserSupport()) return;
    resetUI();
});