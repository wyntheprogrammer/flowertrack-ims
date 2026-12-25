const form = document.querySelector('[data-checkout-order]');

if (form) {
    const button = form.querySelector('button[type="submit"]');
    const status = form.querySelector('[data-order-status]');
    let submitting = false;

    form.addEventListener('submit', (event) => {
        if (submitting) {
            event.preventDefault();
            return;
        }

        submitting = true;
        button.disabled = true;
    });

    function resetCheckout() {
        submitting = false;
        button.disabled = false;
        status.textContent = '';
    }

    window.addEventListener('pageshow', resetCheckout);
    form.addEventListener('ft-navigation-end', resetCheckout);
}
