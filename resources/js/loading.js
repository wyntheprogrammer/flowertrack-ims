import '../css/loading.css';

const popup = document.getElementById('ft-loading');
const pending = new Map();
const notifications = [];
let appearance;
let fading;
let navigation;

// Background jobs must never lock the screen or hold up toasts.
function isBlocking() {
    return [...pending.values()].some(job => !job.background);
}

// Show one message, giving foreground operations priority over background work.
function render() {
    if (!popup) return;
    const jobs = [...pending.values()];
    const job = jobs.filter(item => !item.background).pop() ?? jobs.pop();
    if (!job) {
        clearTimeout(appearance);
        appearance = null;
        if (popup.classList.contains('visible-loader')) {
            popup.classList.remove('visible-loader');
            if (!matchMedia('(prefers-reduced-motion: reduce)').matches) {
                fading = setTimeout(flushNotifications, 150);
                return;
            }
        }
        flushNotifications();
        return;
    }

    clearTimeout(fading);
    fading = null;
    popup.classList.toggle('background-loader', job.background);
    popup.querySelector('span').textContent = job.message;
    if (!appearance && !popup.classList.contains('visible-loader')) {
        appearance = setTimeout(() => {
            appearance = null;
            popup.classList.add('visible-loader');
        }, 200);
    }
    if (job.background) flushNotifications();
}

// Keep a separate handle for each request so they can finish in any order.
export function showLoading(message = 'Processing...', background = false) {
    const id = Symbol();
    pending.set(id, { message, background });
    render();
    return id;
}

// Change the current operation's message without restarting the flower animation.
export function updateLoading(id, message) {
    const job = pending.get(id);
    if (!job) return;
    job.message = message;
    render();
}

export function hideLoading(id = [...pending.keys()].pop()) {
    if (pending.delete(id)) render();
}

Object.assign(window, { showLoading, hideLoading });

// Start each toast's countdown only once the popup is out of the way.
function flushNotifications() {
    fading = null;
    notifications.splice(0).forEach(callback => callback());
}

export function deferNotification(callback) {
    if (!fading && !isBlocking()) return false;
    notifications.push(callback);
    return true;
}

// Match the application's routes and submitted values, including method overrides.
function messageFor(url, method, data) {
    const path = url.pathname;
    if (method === 'GET') {
        if (url.searchParams.has('export')) return 'Exporting...';
        if (path.endsWith('/reports/data')) return 'Generating report...';
        if (/\/(history|\d+)$/.test(path) || url.searchParams.has('flower_id')) return 'Loading details...';
        return 'Loading records...';
    }
    if (/\/(login|sign-in)$/.test(path)) return 'Signing in...';
    if (/\/(logout|switch-account)$/.test(path)) return 'Signing out...';
    if (method === 'DELETE' || data._method === 'DELETE') return 'Deleting...';
    if (path.endsWith('/stock-in')) return 'Receiving stock...';
    if (path.endsWith('/stock-out')) return /spoil/i.test(data.reason) ? 'Recording spoilage...' : 'Processing stock out...';
    if (path.endsWith('/deactivate')) return 'Archiving...';
    if (path.endsWith('/status')) return /^active$/i.test(data.status) ? 'Restoring...' : 'Archiving...';
    if (path.includes('/payments')) return 'Processing payment...';
    if (path.includes('/orders') || path.endsWith('/checkout')) {
        if (data.status === 'Confirmed') return 'Confirming order...';
        if (data.status === 'Cancelled') return 'Cancelling order...';
        if (data.status === 'Completed') return 'Recording sale...';
        return 'Processing order...';
    }
    if (Object.values(data).some(value => value instanceof File && value.size)) return 'Uploading...';
    if (/\/(update|receipt|units|change-password|fee-settings|reset-password)$|\/prices\//.test(path)) return 'Updating...';
    if (/\/(flowers|users|clients|cart)(\/|$)/.test(path)) return 'Saving...';
    return 'Processing...';
}

// Shared AJAX path for module requests, including server-side DataTables.
export async function fetchWithLoading(input, options = {}) {
    const url = new URL(input, location.href);
    const body = options.body;
    const data = typeof body === 'string' ? JSON.parse(body) : Object.fromEntries(body ?? []);
    const message = messageFor(url, options.method ?? 'GET', data);
    const editing = url.pathname.includes('/cart/') || (message === 'Loading records...' &&
        (url.searchParams.get('search') || document.activeElement?.matches('input[type="search"]')));
    const id = showLoading(message, Boolean(editing));
    try {
        const timeout = AbortSignal.timeout(120000);
        const signal = options.signal ? AbortSignal.any([options.signal, timeout]) : timeout;
        const response = await fetch(input, { ...options, signal });
        // Fetch resolves at headers. Wait for the body without consuming the caller's response.
        await response.clone().arrayBuffer();
        return response;
    } finally {
        hideLoading(id);
    }
}

// Native submissions and links finish on page departure, cancellation or browser back.
function resetNavigation() {
    if (!navigation) return;
    clearTimeout(navigation.timer);
    hideLoading(navigation.id);
    navigation.form?.dispatchEvent(new Event('ft-navigation-end'));
    navigation = null;
}

export function startNavigation(form, event) {
    resetNavigation();
    let message = 'Loading...';
    if (form) {
        const data = Object.fromEntries(new FormData(form));
        message = messageFor(new URL(form.action), form.method.toUpperCase(), data);
    }
    navigation = { form, id: showLoading(message), timer: setTimeout(resetNavigation, 120000) };
    // A later listener may still cancel the link or form.
    const current = navigation;
    if (event) setTimeout(() => {
        if (event.defaultPrevented && navigation === current) resetNavigation();
    }, 0);
}

window.addEventListener('submit', event => {
    if (event.defaultPrevented || event.target.target === '_blank') return;
    if (event.target.method === 'dialog') return;
    if (navigation) return event.preventDefault();
    startNavigation(event.target, event);
});

window.addEventListener('click', event => {
    const link = event.target.closest?.('a[href]');
    if (!link || event.defaultPrevented || event.button || event.metaKey || event.ctrlKey ||
        event.shiftKey || event.altKey || link.hasAttribute('download') || link.target && link.target !== '_self') return;
    if (!link.getAttribute('href') || link.origin !== location.origin || link.getAttribute('href').startsWith('#')) return;
    if (link.hash && link.pathname === location.pathname && link.search === location.search) return;
    startNavigation(null, event);
});

// Guard repeated clicks even during the appearance delay. Leave scripted events alone.
for (const type of ['click', 'keydown', 'submit']) {
    window.addEventListener(type, event => {
        if (type === 'keydown' && event.key === 'Escape' && navigation) return;
        if (!event.isTrusted || !isBlocking()) return;
        if (type === 'keydown' && !navigation && !popup?.classList.contains('visible-loader') && event.key !== 'Enter') return;
        event.preventDefault();
        event.stopImmediatePropagation();
    }, true);
}

window.navigation?.addEventListener('navigate', event => {
    const current = navigation;
    event.signal.addEventListener('abort', () => {
        if (current === navigation) resetNavigation();
    }, { once: true });
});
window.navigation?.addEventListener('navigateerror', resetNavigation);
window.addEventListener('keydown', event => {
    if (event.key === 'Escape') resetNavigation();
});
window.addEventListener('pagehide', resetNavigation);
window.addEventListener('pageshow', event => {
    if (!event.persisted) return;
    resetNavigation();
    pending.clear();
    render();
});
