// Merchant dashboard enhancement. No polling, third-party scripts or
// client-side payment state changes: the server is the source of truth.
const accountRoot = document.querySelector('[data-account-sync-root]');
const ordersRoot = document.querySelector('[data-orders-page]');

function feedback(el, message, error = false) {
    if (!el) return;
    el.textContent = message;
    el.hidden = !message;
    el.className = message
        ? 'mb-4 rounded-lg px-4 py-3 text-sm ring-1 ' + (error
            ? 'bg-red-50 text-red-800 ring-red-200'
            : 'bg-emerald-50 text-emerald-800 ring-emerald-200')
        : '';
}

async function postForm(form, body) {
    const response = await fetch(form.action, {
        method: 'POST',
        credentials: 'same-origin',
        cache: 'no-store',
        headers: {Accept: 'application/json'},
        body,
    });
    const json = await response.json().catch(() => null);
    if (!response.ok || !json || typeof json.message !== 'string') {
        if (response.status === 401 || response.status === 419 || response.redirected) {
            throw new Error('Your session may have expired. Sign in again before retrying.');
        }
        throw new Error(Object.values(json?.errors ?? {}).flat().find(v => typeof v === 'string')
            || (response.status === 422 ? json?.message : null)
            || 'The request could not be completed. Check the latest page state before retrying.');
    }
    return json;
}

async function freshDocument(url, signal) {
    const response = await fetch(url, {
        credentials: 'same-origin',
        cache: 'no-store',
        headers: {Accept: 'text/html'},
        signal,
    });
    if (!response.ok) throw new Error('Could not load the latest data.');
    return new DOMParser().parseFromString(await response.text(), 'text/html');
}

if (accountRoot) {
    let busy = false;
    const globalNotice = accountRoot.querySelector('[data-account-sync-message]');
    accountRoot.addEventListener('submit', async event => {
        const form = event.target.closest('form[data-account-action]');
        if (!form) return;
        event.preventDefault();
        if (busy) return;

        const notice = form.closest('[data-account-sync-card]')?.querySelector('[data-account-action-message]') || globalNotice;
        const body = new FormData(form);
        busy = true;
        // Prevent conflicting account actions while saving and synchronizing.
        const buttons = [...accountRoot.querySelectorAll('[data-account-sync-actions] button')]
            .map(button => ({button, wasDisabled: button.disabled}));
        buttons.forEach(({button}) => button.disabled = true);
        accountRoot.setAttribute('aria-busy', 'true');
        feedback(notice, 'Saving account settings…');
        let committed = false;
        try {
            const result = await postForm(form, body);
            committed = true;
            const url = new URL(location.href);
            url.searchParams.set('_sync', String(Date.now()));
            const page = await freshDocument(url);
            const updated = page.querySelector('[data-account-sync-root]');
            if (!updated) throw new Error('Account list was not returned.');
            const currentCards = [...accountRoot.querySelectorAll('[data-account-sync-card]')];
            const newCards = new Map([...updated.querySelectorAll('[data-account-sync-card]')]
                .map(card => [card.dataset.accountSyncCard, card]));
            // Other tab may have added/deleted accounts. Refresh automatically
            // rather than leave a stale set of cards on screen.
            if (newCards.size !== currentCards.length || currentCards.some(card => !newCards.has(card.dataset.accountSyncCard))) {
                location.replace(url.href);
                return;
            }
            for (const card of currentCards) {
                const source = newCards.get(card.dataset.accountSyncCard);
                for (const selector of ['[data-account-sync-badges]', '[data-account-sync-actions]']) {
                    const old = card.querySelector(selector);
                    const next = source.querySelector(selector);
                    if (!old || !next) throw new Error('Account controls were not returned.');
                    old.replaceWith(document.importNode(next, true));
                }
                card.dataset.accountActive = source.dataset.accountActive;
                card.classList.toggle('opacity-70', source.dataset.accountActive !== '1');
            }
            const summary = updated.querySelector('[data-account-sync-summary]');
            if (summary) accountRoot.querySelector('[data-account-sync-summary]')?.replaceWith(document.importNode(summary, true));
            feedback(notice, result.message);
        } catch (error) {
            feedback(notice, committed
                ? 'Account settings saved, but the display could not be synchronized. Reload the page before changing settings again.'
                : error.message, true);
        } finally {
            buttons.forEach(({button, wasDisabled}) => {
                if (button.isConnected) button.disabled = wasDisabled;
            });
            accountRoot.removeAttribute('aria-busy');
            busy = false;
        }
    });
}

if (ordersRoot) {
    let selected = new Set();
    let controller;
    let generation = 0;
    let timer;
    let loading = false;
    let archiving = false;
    const notice = ordersRoot.querySelector('[data-order-feedback]');
    const searchForm = () => ordersRoot.querySelector('[data-order-search]');
    const input = () => searchForm().elements.namedItem('q');
    const results = () => ordersRoot.querySelector('[data-order-results]');
    const rows = () => [...results().querySelectorAll('[data-order-check]:not(:disabled)')];

    function selectionUI() {
        const eligible = rows();
        const pageSelect = results().querySelector('[data-order-page-select]');
        for (const row of eligible) row.checked = selected.has(row.value);
        if (pageSelect) {
            const onPage = eligible.filter(row => selected.has(row.value)).length;
            pageSelect.disabled = loading || archiving || !eligible.length;
            pageSelect.checked = eligible.length > 0 && onPage === eligible.length;
            pageSelect.indeterminate = onPage > 0 && onPage < eligible.length;
        }
        const count = results().querySelector('[data-order-selected-count]');
        if (count) count.textContent = selected.size + ' selected';
        const del = results().querySelector('[data-order-delete]');
        if (del) del.disabled = loading || archiving || !selected.size;
        const clear = results().querySelector('[data-order-deselect]');
        if (clear) clear.disabled = loading || archiving || !selected.size;
        const all = results().querySelector('[data-order-select-all]');
        if (all) all.disabled = loading || archiving;
        const clearSearch = searchForm().querySelector('[data-order-clear-search]');
        if (clearSearch) clearSearch.hidden = input().value === '';
    }

    function cancelSearch() {
        clearTimeout(timer);
        controller?.abort();
        generation++;
    }

    function searchUrl() {
        const url = new URL(location.href);
        const params = new URLSearchParams(new FormData(searchForm()));
        const term = input().value.trim();
        if (term) params.set('q', term);
        else params.delete('q');
        params.delete('page');
        url.search = params.toString();
        return url;
    }

    async function loadOrders(url, historyMode = 'replace', keepNotice = false) {
        cancelSearch();
        const token = generation;
        controller = new AbortController();
        loading = true;
        selected.clear();
        selectionUI();
        results().setAttribute('aria-busy', 'true');
        if (!keepNotice) feedback(notice, 'Loading orders…');
        try {
            // Never follow an external URL from a generated pagination link.
            url = new URL(url, location.href);
            if (url.origin !== location.origin) throw new Error('Invalid order list address.');
            const page = await freshDocument(url, controller.signal);
            if (token !== generation) return false;
            const newRoot = page.querySelector('[data-orders-page]');
            const newResults = newRoot?.querySelector('[data-order-results]');
            const newForm = newRoot?.querySelector('[data-order-search]');
            if (!newResults || !newForm) throw new Error('Order list was not returned. Sign in again if your session expired.');

            // Leave the live text input in place; update canonical filter
            // fields separately so typing/focus is never interrupted.
            const form = searchForm();
            form.querySelectorAll('input[type="hidden"]').forEach(el => el.remove());
            newForm.querySelectorAll('input[type="hidden"]').forEach(el => form.prepend(document.importNode(el, true)));
            const newValue = newForm.elements.namedItem('q').value;
            if (input() !== document.activeElement || historyMode !== 'replace') input().value = newValue;

            results().replaceWith(document.importNode(newResults, true));
            const heading = page.querySelector('.workspace-heading');
            if (heading) document.querySelector('.workspace-heading')?.replaceWith(document.importNode(heading, true));
            if (historyMode === 'push') history.pushState(null, '', url.href);
            else if (historyMode === 'replace') history.replaceState(null, '', url.href);
            if (!keepNotice) feedback(notice, '');
            return true;
        } catch (error) {
            if (token !== generation || error.name === 'AbortError') return false;
            if (!keepNotice) feedback(notice, error.message + ' Please try again.', true);
            return false;
        } finally {
            if (token === generation) {
                loading = false;
                results().removeAttribute('aria-busy');
                selectionUI();
            }
        }
    }

    ordersRoot.addEventListener('input', event => {
        if (event.target !== input() || archiving) return;
        cancelSearch();
        loading = true;
        selected.clear();
        selectionUI();
        feedback(notice, 'Searching…');
        timer = setTimeout(() => loadOrders(searchUrl()), 300);
    });

    ordersRoot.addEventListener('change', event => {
        const el = event.target;
        if (loading || archiving) { selectionUI(); return; }
        if (el.matches('[data-order-page-select]')) {
            for (const row of rows()) {
                if (el.checked) selected.add(row.value);
                else selected.delete(row.value);
            }
            selectionUI();
        } else if (el.matches('[data-order-check]') && !el.disabled) {
            if (el.checked) selected.add(el.value);
            else selected.delete(el.value);
            selectionUI();
        }
    });

    // Avoid the original clickable-row behavior when selecting an order;
    // disabled/protected checkbox cells should not navigate either.
    ordersRoot.addEventListener('click', event => {
        if (event.target.closest('td')?.querySelector('[data-order-check]')) event.stopPropagation();
        const clearSearch = event.target.closest('[data-order-clear-search]');
        if (clearSearch) {
            if (!archiving) {
                input().value = '';
                loadOrders(searchUrl());
                input().focus();
            }
            return;
        }
        const all = event.target.closest('[data-order-select-all]');
        if (all && !loading && !archiving) {
            selected = new Set(all.dataset.orderEligibleIds.split(',').filter(Boolean));
            selectionUI();
            return;
        }
        if (event.target.closest('[data-order-deselect]') && !archiving) {
            selected.clear();
            selectionUI();
            return;
        }
        const link = event.target.closest('a[data-order-nav], [data-order-pagination] a');
        if (!link || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey || event.button !== 0) return;
        event.preventDefault();
        if (archiving) return;
        const url = new URL(link.href, location.href);
        // Rebuild the URL from the visible list path, keeping query only.
        // This is also safe behind a reverse proxy returning absolute HTTP links.
        const local = new URL(location.href);
        local.search = url.search;
        const term = input().value.trim();
        if (term) local.searchParams.set('q', term);
        else local.searchParams.delete('q');
        if (term !== (url.searchParams.get('q') || '')) local.searchParams.delete('page');
        loadOrders(local, 'push');
    });

    ordersRoot.addEventListener('submit', async event => {
        const form = event.target;
        if (form.matches('[data-order-search]')) {
            event.preventDefault();
            if (!archiving) loadOrders(searchUrl());
            return;
        }
        if (!form.matches('[data-order-archive]')) return;
        event.preventDefault();
        if (loading || archiving || !selected.size) return;
        if (!window.confirm('Delete ' + selected.size + ' selected order(s) from the current list? Payment links and financial history will NOT be cancelled or erased.')) return;

        cancelSearch();
        archiving = true;
        const body = new FormData(form);
        body.delete('order_ids[]');
        for (const id of selected) body.append('order_ids[]', id);
        input().disabled = true;
        selectionUI();
        feedback(notice, 'Removing selected orders…');
        try {
            const result = await postForm(form, body);
            selected.clear();
            feedback(notice, result.message);
            const next = new URL(location.href);
            next.searchParams.delete('page');
            const loaded = await loadOrders(next, 'replace', true);
            if (!loaded) feedback(notice, result.message + ' The latest list could not be loaded. Reload before deleting again.', true);
        } catch (error) {
            feedback(notice, error.message, true);
        } finally {
            archiving = false;
            input().disabled = false;
            selectionUI();
        }
    });

    window.addEventListener('popstate', () => {
        if (archiving) { location.reload(); return; }
        loadOrders(new URL(location.href), 'none');
    });
    selectionUI();
}
