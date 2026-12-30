// A single page at a time keeps large drawings usable on small screens.
(async () => {
    const reader = document.querySelector('.pdf-reader, .document-thumbnail');
    if (!reader) return;
    const find = name => reader.querySelector('[data-' + name + ']');
    const pane = reader.querySelector('.pdf-window');
    const canvas = reader.querySelector('canvas');
    const notice = find('notice');
    const input = find('page');
    const fail = () => {
        canvas.hidden = true;
        if (!pane) {
            notice.parentElement.remove();
            return;
        }
        notice.textContent = reader.dataset.error;
        notice.hidden = false;
    };

    try {
        const response = await fetch(reader.dataset.pdf, {
            mode: 'same-origin', redirect: 'error', cache: 'no-store',
            headers: {'X-CDE-Preview': pane ? 'pdf' : 'thumbnail'},
        });
        const type = response.headers.get('Content-Type');
        if (response.ok && !pane && type?.startsWith('image/png')) {
            const image = await createImageBitmap(await response.blob());
            canvas.width = image.width;
            canvas.height = image.height;
            canvas.getContext('2d').drawImage(image, 0, 0);
            image.close();
            notice.hidden = true;
            canvas.hidden = false;
            return;
        }
        if (!response.ok || !type?.startsWith('application/octet-stream')) {
            throw new Error('Download unavailable');
        }
        // Full reader, or a card on a server without Poppler.
        const pdf = await import(reader.dataset.module);
        pdf.GlobalWorkerOptions.workerSrc = reader.dataset.worker;
        const file = await pdf.getDocument({
            data: new Uint8Array(await response.arrayBuffer()),
            isEvalSupported: false,
        }).promise;
        if (!pane) {
            try {
                const page = await file.getPage(1);
                const base = page.getViewport({scale: 1});
                const viewport = page.getViewport({scale: Math.min(480 / base.width, 320 / base.height)});
                canvas.width = Math.ceil(viewport.width);
                canvas.height = Math.ceil(viewport.height);
                await page.render({canvasContext: canvas.getContext('2d'), viewport}).promise;
                notice.hidden = true;
                canvas.hidden = false;
            } finally {
                await file.destroy();
            }
            return;
        }
        let number = 1;
        let zoom = 1;
        let sequence = 0;
        let task;
        let lastWidth = pane.clientWidth;
        const loading = notice.textContent;
        input.max = file.numPages;
        find('pages').textContent = file.numPages;
        input.disabled = find('fit').disabled = false;

        async function render() {
            const ticket = ++sequence;
            canvas.reviewNotes?.page(0);
            task?.cancel();
            input.value = number;
            find('prev').disabled = number === 1;
            find('next').disabled = number === file.numPages;
            find('in').disabled = zoom >= 8;
            find('out').disabled = zoom <= 0.5;
            find('scale').textContent = Math.round(100 * zoom) + '%';
            notice.textContent = loading;
            notice.hidden = false;
            canvas.hidden = true;
            try {
                const page = await file.getPage(number);
                if (ticket !== sequence) return;
                const base = page.getViewport({scale: 1});
                const scale = Math.max(1, pane.clientWidth - 24) / base.width * zoom;
                const view = page.getViewport({scale});
                const ratio = Math.min(window.devicePixelRatio || 1, 8192 / Math.max(view.width, view.height),
                    Math.sqrt(12000000 / (view.width * view.height)));
                canvas.width = Math.ceil(view.width * ratio);
                canvas.height = Math.ceil(view.height * ratio);
                canvas.style.width = view.width + 'px';
                canvas.style.height = view.height + 'px';
                task = page.render({
                    canvasContext: canvas.getContext('2d'),
                    viewport: view,
                    transform: [ratio, 0, 0, ratio, 0, 0],
                });
                await task.promise;
                if (ticket !== sequence) return;
                canvas.hidden = false;
                notice.hidden = true;
                pane.scrollTo(0, 0);
                canvas.reviewNotes?.page(number);
                page.cleanup();
            } catch {
                if (ticket === sequence) fail();
            }
        }

        function go(value) {
            number = Math.max(1, Math.min(file.numPages, Math.trunc(value) || number));
            render();
        }
        function resize(value) {
            zoom = Math.max(0.5, Math.min(8, value));
            render();
        }
        find('prev').onclick = () => go(number - 1);
        find('next').onclick = () => go(number + 1);
        input.onchange = () => go(input.valueAsNumber);
        input.onkeydown = event => {
            if (event.key === 'Enter') input.blur();
        };
        find('in').onclick = () => resize(zoom * 1.25);
        find('out').onclick = () => resize(zoom / 1.25);
        find('fit').onclick = () => resize(1);
        new ResizeObserver(() => {
            if (lastWidth !== pane.clientWidth) {
                lastWidth = pane.clientWidth;
                render();
            }
        }).observe(pane);
        canvas.reviewNotes?.ready({
            show: async anchor => {
                if (number !== anchor.page && anchor.page <= file.numPages) {
                    number = anchor.page;
                    await render();
                }
            },
        });
        await render();
    } catch {
        fail();
    }
})();
