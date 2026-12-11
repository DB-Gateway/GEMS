@if ($icon === 'building')
    <svg viewBox="0 0 32 32" fill="none">
        <path d="M5 27h22M8 27V12l8-4v19m0 0V5l9 4v18M11 16h2m-2 4h2m6-9h2m-2 4h2m-2 4h2m-10 5h2" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/>
    </svg>
@elseif ($icon === 'car')
    <svg viewBox="0 0 32 32" fill="none">
        <path d="m7 20 2.2-7.1a3 3 0 0 1 2.9-2.1h7.8a3 3 0 0 1 2.9 2.1L25 20m-18 0h18v5H7v-5Zm2.5 5v2m13-2v2M10 20h.1M22 20h.1" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/>
    </svg>
@elseif ($icon === 'users')
    <svg viewBox="0 0 32 32" fill="none">
        <path d="M16 16a5 5 0 1 0 0-10 5 5 0 0 0 0 10Zm-9 10a9 9 0 0 1 18 0M7.5 10a3.5 3.5 0 0 0 0 7m-1.7 2.2A6 6 0 0 0 3 24.3M24.5 10a3.5 3.5 0 0 1 0 7m1.7 2.2a6 6 0 0 1 2.8 5.1" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/>
    </svg>
@elseif ($icon === 'mobile')
    <svg viewBox="0 0 32 32" fill="none">
        <rect x="9" y="3" width="14" height="26" rx="3" stroke="currentColor" stroke-width="2.2"/>
        <path d="M14 7h4m-3 18h2" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"/>
    </svg>
@else
    <svg viewBox="0 0 32 32" fill="none">
        <rect x="5" y="6" width="22" height="16" rx="2" stroke="currentColor" stroke-width="2.2"/>
        <path d="M12 27h8m-4-5v5" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"/>
    </svg>
@endif
