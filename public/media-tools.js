(() => {
    'use strict';
    const node = (tag, cls, text) => {
        const el = document.createElement(tag);
        el.className = cls;
        if (text != null) el.textContent = text;
        return el;
    };
    const button = (label, text) => {
        const el = node('button', 'ft-control', text);
        el.type = 'button';
        el.setAttribute('aria-label', label);
        return el;
    };

    // Keep the dialog inside any active Bootstrap focus trap.
    const viewer = node('dialog', 'ft-viewer');
    viewer.setAttribute('aria-label', 'Image preview');
    const full = node('img', 'ft-full');
    const close = button('Close image preview', '×');
    const caption = node('div', 'ft-caption');
    const link = node('a', 'ft-link');
    viewer.append(close, full, caption, link);
    close.onclick = () => viewer.close();
    viewer.onclick = (event) => {
        if (event.target === viewer) viewer.close();
    };
    let opener;
    viewer.onclose = () => {
        full.removeAttribute('src');
        viewer.remove();
        opener?.focus({ preventScroll: true });
    };
    function preview(event) {
        const img = event.target;
        if (!(img instanceof HTMLImageElement) || img === full || !img.src || !img.naturalWidth) return;
        event.preventDefault();
        event.stopPropagation();
        opener = img;
        const label = img.alt || img.parentElement.querySelector('strong')?.textContent || '';
        const anchor = img.closest('a[href]');
        link.hidden = !anchor;
        if (anchor) {
            link.href = anchor.href;
            link.textContent = anchor.getAttribute('aria-label') || 'Open link';
        }
        full.src = img.currentSrc || img.src;
        full.alt = label;
        caption.textContent = label;
        caption.hidden = !label;
        (img.closest('.modal.show, dialog[open]') || document.body).append(viewer);
        viewer.showModal();
        close.focus();
    }
    document.addEventListener('click', preview, true);
    document.addEventListener(
        'keydown',
        (event) => {
            if (event.key === 'Enter' || event.key === ' ') preview(event);
            if (viewer.open && event.key === 'Escape') {
                event.preventDefault();
                event.stopPropagation();
                viewer.close();
            }
        },
        true,
    );
    function accessible(img) {
        if (img === full) return;
        img.tabIndex = 0;
        img.setAttribute('role', 'button');
        img.setAttribute(
            'aria-label',
            'Enlarge ' + (img.alt || img.parentElement?.querySelector('strong')?.textContent || 'image'),
        );
    }
    document.querySelectorAll('img').forEach(accessible);
    document.addEventListener(
        'load',
        (e) => {
            if (e.target instanceof HTMLImageElement) accessible(e.target);
        },
        true,
    );

    const source = document.getElementById('catalogPhotos');
    const { photos, orders } = JSON.parse(source?.textContent || '{"photos":{},"orders":{}}');
    const names = new Map();
    for (const [code, photo] of Object.entries(photos)) {
        names.set(photo.name, names.has(photo.name) ? null : code);
    }
    function thumbnail(host, code, placeholder = null) {
        const photo = photos[code];
        if (!host || !photo?.url || host.querySelector('.ft-photo')) return;
        const img = node('img', 'ft-photo');
        img.alt = photo.name;
        img.loading = 'lazy';
        img.onerror = () => {
            img.hidden = true;
            if (placeholder) placeholder.hidden = false;
        };
        if (placeholder) placeholder.hidden = true;
        img.src = photo.url;
        host.prepend(img);
        host.classList.add('ft-with-photo');
    }
    function firstCode(label) {
        return label?.textContent.split('·')[0].trim();
    }
    function decorate(row) {
        const cell = row.cells?.[0];
        if (!cell) return;
        switch (row.closest('table')?.id) {
            case 'inventoryTable':
            case 'batchTable':
            case 'predictionTable': {
                const host = row.querySelector('.inv-flower,.batch-flower-details,.prediction-flower');
                if (host) thumbnail(host, firstCode(host.querySelector('small')), host.querySelector('span'));
                break;
            }
            case 'inventoryHistoryTable': {
                const host = row.cells[1];
                thumbnail(host, names.get(host?.querySelector('strong')?.textContent));
                break;
            }
            case 'pricesTable':
                thumbnail(cell, firstCode(cell.querySelector('small')));
                break;
            case 'paymentsTable':
            case 'recordsTable': {
                const order = cell.querySelector('small')?.textContent.trim();
                thumbnail(cell, orders[order]?.[0]?.code);
                break;
            }
        }
    }
    if (source) {
        // DataTables replaces visible rows on search, sort, paging and reload.
        document.querySelectorAll('table[id] tbody').forEach((body) => {
            Array.from(body.rows).forEach(decorate);
            new MutationObserver((changes) => {
                for (const change of changes) change.addedNodes.forEach(decorate);
            }).observe(body, { childList: true });
        });
        const forecast = document.getElementById('forecastFlower');
        if (forecast) {
            const host = document.getElementById('forecastPeriodContent');
            if (host)
                new MutationObserver(() => {
                    const code = forecast.selectedOptions[0]?.textContent.split('·').pop().trim();
                    thumbnail(host.querySelector('.forecast-period-heading > div'), code);
                }).observe(host, { childList: true });
        }
    }
    function modalPhotos(modal) {
        const title = modal.querySelector('.modal-title');
        if (!title) return;
        title.querySelector('.ft-photo')?.remove();
        switch (modal.id) {
            case 'inventoryDetailModal':
                thumbnail(title, firstCode(modal.querySelector('#inventoryDetailContent .inv-muted')));
                break;
            case 'batchViewModal': {
                const item = modal.querySelector('#batchViewContent .batch-detail-item:nth-child(2) p');
                thumbnail(title, item?.textContent.match(/\(([^()]+)\)$/)?.[1]);
                break;
            }
            case 'predictionViewModal':
                thumbnail(
                    title,
                    modal.querySelector('.prediction-detail-heading p')?.textContent.split('·').pop().trim(),
                );
                break;
            case 'salesViewModal': {
                const items = orders[title.textContent.split('—').pop().trim()] || [];
                modal
                    .querySelectorAll('.sales-detail-scroll[aria-label="Order items"] tbody tr')
                    .forEach((row) => {
                        if (row.cells.length !== 4) return;
                        const cell = row.cells[0];
                        thumbnail(cell, items.find((item) => item.name === cell.textContent.trim())?.code);
                    });
                break;
            }
        }
    }

    // Each table owns its own page. Batch history reuses its tbody on the next open.
    const pagers = new WeakMap();
    function paginate(table) {
        pagers.get(table)?.remove();
        const rows = Array.from(table.tBodies[0]?.rows || []);
        const size = 5;
        if (rows.length <= size) {
            rows.forEach((row) => (row.hidden = false));
            return;
        }
        const nav = node('nav', 'ft-pages');
        const prev = button('Previous page', '‹');
        const next = button('Next page', '›');
        const current = node('span', 'ft-current');
        const count = node('span', 'ft-count');
        count.setAttribute('aria-live', 'polite');
        nav.setAttribute('aria-label', table.parentElement.getAttribute('aria-label') || 'Table pages');
        nav.append(count, prev, current, next);
        table.parentElement.after(nav);
        pagers.set(table, nav);
        const pages = Math.ceil(rows.length / size);
        let page = 0;
        function display(index) {
            const start = index * size;
            const end = Math.min(rows.length, start + size);
            rows.forEach((row, i) => (row.hidden = i < start || i >= end));
            page = index;
            count.textContent = start + 1 + '–' + end + ' of ' + rows.length;
            current.textContent = page + 1 + ' / ' + pages;
            prev.disabled = page === 0;
            next.disabled = page === pages - 1;
            table.parentElement.scrollTop = 0;
        }
        prev.onclick = () => display(page - 1);
        next.onclick = () => display(page + 1);
        display(0);
    }

    function audit(body) {
        const details = body.querySelector('dl.row');
        if (!details) return;
        const fields = Object.fromEntries(
            Array.from(details.querySelectorAll('dt'), (dt) => [
                dt.textContent.trim(),
                dt.nextElementSibling.textContent.trim(),
            ]),
        );
        const [before, after] = Array.from(body.querySelectorAll('pre'), (el) => JSON.parse(el.textContent));
        const summary = node('section', 'ft-summary');
        const result = node(
            'span',
            fields.Result === 'Failed' ? 'ft-result bad' : 'ft-result',
            fields.Result,
        );
        summary.append(
            result,
            node('small', '', fields.Module + ' · ' + fields['Audit ID']),
            node('h3', '', fields.Action),
            node('p', '', fields.Description),
        );
        const info = node('dl', 'ft-meta');
        for (const key of ['User', 'Role', 'Date / Time', 'User ID', 'IP Address', 'Record']) {
            const pair = node('div', '');
            pair.append(node('dt', '', key), node('dd', '', fields[key] || '—'));
            info.append(pair);
        }
        const changes = node('section', 'ft-changes');
        changes.append(node('h4', '', 'Record changes'));
        const keys = new Set([...Object.keys(before), ...Object.keys(after)]);
        const value = (v) =>
            v == null ? '—' : typeof v === 'object' ? JSON.stringify(v, null, 2) : String(v);
        if (!keys.size) changes.append(node('p', 'ft-empty', 'No before or after values were recorded.'));
        else {
            const line = (...values) => {
                const row = node('div', 'ft-compare');
                values.forEach((v) => row.append(node('span', '', v)));
                return row;
            };
            changes.append(line('Field', 'Previous', 'New'));
            for (const key of keys) {
                const row = line(key.replaceAll('_', ' '), value(before[key]), value(after[key]));
                if (JSON.stringify(before[key]) !== JSON.stringify(after[key])) row.classList.add('changed');
                changes.append(row);
            }
        }
        body.replaceChildren(summary, info, changes);
    }
    document.addEventListener('show.bs.modal', (event) => {
        const modal = event.target;
        if (modal.id === 'auditViewModal') audit(document.getElementById('auditViewContent'));
        if (source) modalPhotos(modal);
        if (modal.id !== 'salesViewModal' && /(?:View|Detail)Modal$/.test(modal.id)) {
            modal.querySelectorAll('table').forEach(paginate);
        }
    });
})();
