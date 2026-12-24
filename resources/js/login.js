import './notifications';
const password = document.getElementById('password');
const toggle = document.querySelector('.login-toggle');
const icon = toggle.querySelector('i');

toggle.hidden = false;
toggle.addEventListener('click', () => {
    const showPassword = password.type === 'password';
    password.type = showPassword ? 'text' : 'password';
    toggle.setAttribute('aria-label', showPassword ? 'Hide password' : 'Show password');
    icon.className = showPassword ? 'bi bi-eye-slash' : 'bi bi-eye';
});
