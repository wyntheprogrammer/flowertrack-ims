<div id="ft-loading" role="status" aria-live="polite" aria-atomic="true">
    <div class="ft-loading-card">
        <svg viewBox="0 0 100 100" aria-hidden="true">
            @for ($i = 0; $i < 8; $i++)
                <path transform="rotate({{ 45 * $i }} 50 50)" style="animation-delay: {{ ($i - 8) * 170 }}ms"
                    d="M47 39 C44 31 39.5 16 39.5 11 A10.5 10.5 0 0 1 60.5 11 C60.5 16 56 31 53 39 Q50 38 47 39Z" />
            @endfor
            <circle cx="50" cy="50" r="8.2" fill="#FF8F82" />
        </svg>
        <span></span>
    </div>
</div>
