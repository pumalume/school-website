document.addEventListener('DOMContentLoaded', function () {

    // ONE persistent audio element for the entire page
    const audioPlayer = new Audio();
    audioPlayer.preload = 'auto';

    function loadChapterData(chapterId) {
        fetch(cppAjax.ajax_url, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/x-www-form-urlencoded',
            },
            body: new URLSearchParams({
                action: 'cpp_fetch_chapter_data',
                chapter_id: chapterId
            })
        })
        .then(response => response.json())
        .then(data => {
            if (data.success) {
                const grid = document.getElementById('cpp-chapter-grid');
                grid.innerHTML = data.data;

                // IMPORTANT: rebind after DOM update
                initializeImageClickHandlers();
            }
        })
        .catch(error => console.error('Ajax error:', error));
    }

    function initializeImageClickHandlers() {
        const images = document.querySelectorAll('.cpp-image');

        images.forEach(image => {
            image.onclick = function () {
                const soundUrl = this.dataset.sound;
                if (!soundUrl) return;

                // Hard stop any current playback
                audioPlayer.pause();
                audioPlayer.currentTime = 0;

                // Switch source and play
                audioPlayer.src = soundUrl;
                audioPlayer.playbackRate = 1.0;

                audioPlayer.play().catch(err => {
                    console.warn('Audio play blocked:', err);
                });
            };
        });
    }

    const chapterSelect = document.getElementById('cpp-chapter-select');
    if (chapterSelect) {
        chapterSelect.addEventListener('change', function () {
            loadChapterData(this.value);
        });

        // Initial load
        loadChapterData(chapterSelect.value);
    }
});
