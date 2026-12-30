// Render a single document card or raster preview. Never start the interactive IFC viewer here.
(() => {
    const root = document.querySelector('[data-media]');
    if (!root) return;
    const card = root.classList.contains('document-thumbnail');
    const canvas = root.querySelector('canvas');
    const notice = root.querySelector('[data-notice]');
    const {media} = root.dataset;
    const headers = {'X-CDE-Preview': card ? 'thumbnail' : 'image'};

    async function draw(blob) {
        const bitmap = await createImageBitmap(blob);
        try {
            const scale = Math.min(1, (card ? 480 : 4096) / Math.max(bitmap.width, bitmap.height));
            canvas.width = Math.max(1, Math.round(bitmap.width * scale));
            canvas.height = Math.max(1, Math.round(bitmap.height * scale));
            canvas.getContext('2d').drawImage(bitmap, 0, 0, canvas.width, canvas.height);
        } finally {
            bitmap.close();
        }
    }
    async function load() {
        canvas.hidden = true;
        canvas.reviewNotes?.page(0);
        try {
            const response = await fetch(media, {mode: 'same-origin', redirect: 'error', cache: 'no-store', headers});
            if (response.status === 204 && card) {
                notice.parentElement.hidden = true;
                return;
            }
            if (!response.ok || !/^(application\/octet-stream|image\/png)\b/.test(response.headers.get('Content-Type'))) {
                throw Error('Preview unavailable');
            }
            await draw(await response.blob());
            notice.hidden = true;
            notice.parentElement.hidden = false;
            canvas.hidden = false;
            canvas.reviewNotes?.ready({});
            canvas.reviewNotes?.page(1);
        } catch {
            if (card) notice.parentElement.hidden = true;
            else {
                notice.textContent = root.dataset.error;
                notice.hidden = false;
            }
        }
    }
    // A card restored from browser history can now have an IFC still from the preview just closed.
    window.addEventListener('pageshow', event => { if (event.persisted) load(); });
    load();
})();
