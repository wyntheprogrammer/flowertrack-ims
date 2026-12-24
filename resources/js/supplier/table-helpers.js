// API fields are plain text, even when a table cell also contains HTML.
const htmlEntities = {
    '&': '&amp;',
    '<': '&lt;',
    '>': '&gt;',
    '"': '&quot;',
    "'": '&#039;',
};

export function escapeHtml(value) {
    const text = String(value ?? '');
    return text.replace(/[&<>"']/g, (character) => htmlEntities[character]);
}

// Create once per form so retries use the same request key.
export function newRequestKey() {
    if (globalThis.crypto.randomUUID) {
        return globalThis.crypto.randomUUID();
    }

    // Browsers without randomUUID still support random bytes. Set the UUID version and variant.
    const bytes = globalThis.crypto.getRandomValues(new Uint8Array(16));
    bytes[6] = (bytes[6] & 15) | 64;
    bytes[8] = (bytes[8] & 63) | 128;

    let hex = '';
    for (const byte of bytes) {
        hex += byte.toString(16).padStart(2, '0');
    }
    return [hex.slice(0, 8), hex.slice(8, 12), hex.slice(12, 16), hex.slice(16, 20), hex.slice(20)].join('-');
}

function initials(name) {
    return name
        .trim()
        .split(/\s+/)
        .slice(0, 2)
        .map((part) => Array.from(part)[0])
        .join('')
        .toUpperCase();
}

export function accountAvatar(account, className) {
    if (account.avatar) {
        return `<span class="${className}"><img class="account-portrait rounded-circle" width="38" height="38" src="${escapeHtml(account.avatar)}" alt="${escapeHtml(account.name)}"></span>`;
    }
    return `<span class="${className}" aria-hidden="true">${escapeHtml(initials(account.name))}</span>`;
}
