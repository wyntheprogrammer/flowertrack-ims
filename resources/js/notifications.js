import { deferNotification } from './loading';
import '../css/notifications.css';

const icons = {
    success: 'check-circle-fill',
    error: 'x-circle-fill',
    warning: 'exclamation-triangle-fill',
    info: 'info-circle-fill',
};

export function notify(message, type = 'success') {
    if (!message || deferNotification(() => notify(message, type))) return;

    let stack = document.getElementById('ft-notifications');
    if (!stack) {
        stack = document.createElement('div');
        stack.id = 'ft-notifications';
        document.body.append(stack);
    }

    const toast = document.createElement('div');
    toast.className = 'ft-notification';
    toast.dataset.type = type;
    toast.innerHTML = `
        <i aria-hidden="true"></i>
        <span></span>
        <button type="button" aria-label="Close notification"><i class="bi bi-x-lg" aria-hidden="true"></i></button>
        <div class="ft-countdown"></div>`;
    toast.firstElementChild.className = 'bi bi-' + icons[type];
    const text = toast.querySelector('span');
    text.setAttribute('role', type === 'error' ? 'alert' : 'status');
    const timer = toast.querySelector('.ft-countdown');

    function dismiss() {
        if (toast.classList.contains('closing')) return;
        toast.classList.add('closing');
        setTimeout(() => toast.remove(), 220);
    }

    toast.querySelector('button').addEventListener('click', dismiss);
    timer.addEventListener('animationend', dismiss);
    stack.prepend(toast);
    text.textContent = message;
}

// Keep server messages visible inline when JavaScript is unavailable.
document.querySelectorAll('[data-notification]').forEach((element) => {
    notify(element.textContent.trim(), element.dataset.notification);
    (element.closest('[data-notification-container]') || element).hidden = true;
});
