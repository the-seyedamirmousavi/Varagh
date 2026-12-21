<?php

namespace App\Support;

/** The small line icons used by the admin panel (inline SVG, inherits the text colour). */
final class Icons
{
    private const PATHS = [
        'home' => '<path d="M3 11l9-8 9 8M5 10v10h5v-6h4v6h5V10" stroke-linejoin="round"/>',
        'book' => '<path d="M4 5a2 2 0 012-2h13v16H6a2 2 0 00-2 2V5zM4 19a2 2 0 012-2h13" stroke-linejoin="round"/>',
        'import' => '<path d="M12 3v12m0 0l-4-4m4 4l4-4M4 17v3h16v-3" stroke-linejoin="round" stroke-linecap="round"/>',
        'tag' => '<path d="M3 12V4h8l10 10-8 8L3 12zM7.5 8.5h.01" stroke-linejoin="round" stroke-linecap="round"/>',
        'cart' => '<path d="M3 4h2l2.4 11h11l2-8H6M9 20h.01M17 20h.01" stroke-linejoin="round" stroke-linecap="round"/>',
        'users' => '<path d="M16 19v-1a4 4 0 00-4-4H8a4 4 0 00-4 4v1M10 11a3.5 3.5 0 100-7 3.5 3.5 0 000 7zM20 19v-1a3.5 3.5 0 00-2.5-3.3M15 4.2a3.5 3.5 0 010 6.6" stroke-linecap="round"/>',
        'chart' => '<path d="M4 20V10M10 20V4M16 20v-7M22 20H2" stroke-linecap="round"/>',
        'phone' => '<rect x="7" y="2" width="10" height="20" rx="2.5"/><path d="M11 18h2" stroke-linecap="round"/>',
        'plus' => '<path d="M12 5v14M5 12h14" stroke-linecap="round"/>',
        'money' => '<rect x="3" y="6" width="18" height="12" rx="2"/><circle cx="12" cy="12" r="2.5"/>',
        'eye' => '<path d="M2 12s4-7 10-7 10 7 10 7-4 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/>',
        'percent' => '<path d="M19 5L5 19" stroke-linecap="round"/><circle cx="7" cy="7" r="2.5"/><circle cx="17" cy="17" r="2.5"/>',
        'code' => '<path d="M8 8l-4 4 4 4M16 8l4 4-4 4M13.5 5l-3 14" stroke-linecap="round" stroke-linejoin="round"/>',
        'shield' => '<path d="M12 3l8 3v6c0 4.5-3.4 8.3-8 9-4.6-.7-8-4.5-8-9V6z" stroke-linejoin="round"/><path d="M8.5 12l2.5 2.5 4.5-5" stroke-linecap="round" stroke-linejoin="round"/>',
        'star' => '<path d="M12 3l2.7 5.6 6.1.9-4.4 4.3 1 6.1L12 17l-5.4 2.9 1-6.1-4.4-4.3 6.1-.9z" stroke-linejoin="round"/>',
        'bell' => '<path d="M6 16V11a6 6 0 1112 0v5l1.5 2h-15L6 16zM10 21h4" stroke-linejoin="round" stroke-linecap="round"/>',
        'crown' => '<path d="M4 18h16M4.5 15L3 7l5 4 4-6 4 6 5-4-1.5 8z" stroke-linejoin="round"/>',
    ];

    public static function svg(string $name): string
    {
        return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8">'.(self::PATHS[$name] ?? '').'</svg>';
    }
}
