@once('v-dam-lazy-thumbnail')
@push('scripts')
<script type="module">
    const pendingThumbnails = new Map();
    const readyThumbnails = new Set();
    let thumbnailObserver = null;
    let previewTimer = null;

    // Only hold new loads while the preview's details request gets a head start.
    window.MothershipThumbnails = {
        prioritizePreview() {
            clearTimeout(previewTimer);
            previewTimer = setTimeout(() => {
                previewTimer = null;
                for (const el of readyThumbnails) startThumbnail(el);
            }, 75);
        },
    };

    function startThumbnail(el) {
        el.src = pendingThumbnails.get(el);
        stopThumbnail(el);
    }

    function stopThumbnail(el) {
        readyThumbnails.delete(el);
        thumbnailObserver?.unobserve(el);
        pendingThumbnails.delete(el);

        if (!pendingThumbnails.size) {
            thumbnailObserver?.disconnect();
            thumbnailObserver = null;
        }
    }

    // Until the bytes arrive the card shows a neutral skeleton instead of a blank white tile.
    function settleThumbnail(event) {
        delete event.currentTarget.dataset.thumbState;
    }

    function queueThumbnail(el, src) {
        stopThumbnail(el);
        el.removeAttribute('src');

        if (!el.damThumbnailBound) {
            el.addEventListener('load', settleThumbnail);
            el.addEventListener('error', settleThumbnail);
            el.damThumbnailBound = true;
        }

        if (!src) {
            delete el.dataset.thumbState;
            return;
        }

        el.dataset.thumbState = 'loading';
        pendingThumbnails.set(el, src);

        if (!('IntersectionObserver' in window)) {
            if (previewTimer === null) startThumbnail(el);
            else readyThumbnails.add(el);
            return;
        }

        if (!thumbnailObserver) {
            thumbnailObserver = new IntersectionObserver(entries => {
                for (const entry of entries) {
                    const el = entry.target;
                    if (!pendingThumbnails.has(el)) continue;
                    if (!entry.isIntersecting) readyThumbnails.delete(el);
                    else if (previewTimer === null) startThumbnail(el);
                    else readyThumbnails.add(el);
                }
            }, { rootMargin: '160px' });
        }

        thumbnailObserver.observe(el);
    }

    app.directive('dam-thumbnail', {
        mounted(el, binding) {
            queueThumbnail(el, binding.value);
        },
        updated(el, binding) {
            if (binding.value !== binding.oldValue) queueThumbnail(el, binding.value);
        },
        unmounted: stopThumbnail,
    });
</script>
@endpush
@endonce
