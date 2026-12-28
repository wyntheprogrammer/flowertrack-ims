import { escapeHtml } from './table-helpers';

// Use the same protected photos in delivery details, sales details and payment review.
export function proofPhotos(deliveryUrl, paymentUrl) {
    const photos = [
        ['Proof of Delivery', deliveryUrl],
        ['Proof of Payment', paymentUrl],
    ].filter(([, url]) => url);

    if (!photos.length) return '';
    return `<div class="d-flex flex-wrap gap-3 my-3">
        ${photos.map(([label, url]) => `
            <a class="d-flex flex-column gap-2 text-success fw-semibold small"
                href="${escapeHtml(url)}" target="_blank" rel="noopener">
                ${label}
                <img class="rounded border object-fit-contain bg-light" width="144" height="136"
                    src="${escapeHtml(url)}" alt="Open full-size ${label}">
            </a>`).join('')}
    </div>`;
}
