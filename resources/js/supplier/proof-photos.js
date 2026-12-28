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
            <figure class="m-0">
                <figcaption class="mb-2 fw-semibold small">${label}</figcaption>
                <a href="${escapeHtml(url)}" target="_blank" rel="noopener">
                    <img class="rounded border object-fit-contain bg-light" width="144" height="136"
                        src="${escapeHtml(url)}" alt="${label}">
                </a>
            </figure>`).join('')}
    </div>`;
}
