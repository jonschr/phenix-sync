(() => {
    let pending;
    document.addEventListener('click', async (event) => {
        const link = event.target.closest('[data-phenixsync-diff]');
        if (!link) return;
        const modal = document.querySelector(link.getAttribute('href'));
        const content = modal.querySelector('[data-phenixsync-diff-content]');
        if (pending) pending.abort();
        const controller = new AbortController();
        pending = controller;
        content.textContent = 'Loading differences…';
        content.setAttribute('aria-busy', 'true');
        try {
            const response = await fetch(phenixsync_ajax.ajax_url, {
                method: 'POST',
                credentials: 'same-origin',
                signal: controller.signal,
                body: new URLSearchParams({
                    action: 'phenixsync_sync_debug_diff',
                    nonce: phenixsync_ajax.nonce,
                    post_id: link.dataset.postId,
                    sync_type: link.dataset.syncType,
                    entry_hash: link.dataset.entryHash,
                }),
            });
            const result = await response.json();
            if (controller.signal.aborted) return;
            if (!response.ok || !result.success) throw new Error(typeof result.data === 'string' ? result.data : 'Could not load differences. Refresh the page and try again.');
            // The authorized endpoint returns escaped WordPress diff markup.
            content.innerHTML = result.data;
        } catch (error) {
            if (error.name !== 'AbortError') content.textContent = error.message;
        } finally {
            if (!controller.signal.aborted) content.removeAttribute('aria-busy');
        }
    });
})();
