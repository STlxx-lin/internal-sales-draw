<?php
// views/site_shared.php - 前台共用图标与片段（墨色 + 香槟金设计系统）
if (!function_exists('siteIcon')) {
    function siteIcon($name, $class = 'ico') {
        $paths = [
            'spark'    => '<path d="M12 2.5l2.1 5.9 5.9 2.1-5.9 2.1L12 18.5l-2.1-5.9L4 10.5l5.9-2.1L12 2.5z"/>',
            'ticket'   => '<path d="M3 8.5V6.5a1.5 1.5 0 011.5-1.5h15A1.5 1.5 0 0121 6.5v2a2 2 0 000 4v2a1.5 1.5 0 01-1.5 1.5h-15A1.5 1.5 0 013 14.5v-2a2 2 0 000-4z"/><path d="M9 8v8M15 8v8" stroke-dasharray="2 2.2"/>',
            'gift'     => '<rect x="3.5" y="8" width="17" height="4" rx="1"/><path d="M5 12v7a1.5 1.5 0 001.5 1.5h11A1.5 1.5 0 0019 19v-7M12 8v12.5"/><path d="M12 8c-1.5-3.5-4-4.5-5.2-3.2C5.5 6.1 7 8 12 8zM12 8c1.5-3.5 4-4.5 5.2-3.2C18.5 6.1 17 8 12 8z"/>',
            'history'  => '<path d="M3.5 12a8.5 8.5 0 108.5-8.5A8.5 8.5 0 006.3 6.3L3.5 9"/><path d="M3.5 4v5h5M12 7.5V12l3 1.8"/>',
            'info'     => '<circle cx="12" cy="12" r="9"/><path d="M12 11v5.5M12 7.6v.2"/>',
            'chevron'  => '<path d="M9 5.5l6.5 6.5L9 18.5"/>',
            'check'    => '<path d="M4.5 12.5l5 5 10-11"/>',
            'close'    => '<path d="M6 6l12 12M18 6L6 18"/>',
            'trophy'   => '<path d="M7 4h10v5a5 5 0 01-10 0V4z"/><path d="M7 5.5H4v2A3 3 0 007 10.5M17 5.5h3v2a3 3 0 01-3 3M12 14v4M8.5 20h7"/>',
            'badge'    => '<circle cx="12" cy="9" r="5"/><path d="M8.5 13.5L7 21l5-2.5 5 2.5-1.5-7.5"/>',
            'card'     => '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="M3 9.5h18M7 15h4"/>',
            'redeem'   => '<path d="M4 9h16v11a1 1 0 01-1 1H5a1 1 0 01-1-1V9z"/><path d="M3 5.5h18V9H3zM12 5.5V21"/>',
            'calendar' => '<rect x="3.5" y="5" width="17" height="15.5" rx="2"/><path d="M3.5 10h17M8 3v4M16 3v4"/>',
            'user'     => '<circle cx="12" cy="8" r="3.6"/><path d="M4.5 20a7.5 7.5 0 0115 0"/>',
            'shield'   => '<path d="M12 3l7 2.8v5.7c0 4.3-2.9 7.8-7 9.5-4.1-1.7-7-5.2-7-9.5V5.8L12 3z"/><path d="M8.7 12l2.3 2.3 4.4-4.6"/>',
            'arrow'    => '<path d="M4 12h15M13 6l6 6-6 6"/>',
            'inbox'    => '<path d="M4 13l2.5-7.5h11L20 13v5a1.5 1.5 0 01-1.5 1.5h-13A1.5 1.5 0 014 18v-5z"/><path d="M4 13h4.5l1.5 2.5h4l1.5-2.5H20"/>',
            'meh'      => '<circle cx="12" cy="12" r="9"/><path d="M8.5 14.5a4.5 4.5 0 017 0M9 9.5v.2M15 9.5v.2"/>',
            'clock'    => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3.5 2"/>',
            'logout'   => '<path d="M14 4h4.5A1.5 1.5 0 0120 5.5v13a1.5 1.5 0 01-1.5 1.5H14M10 8l-4 4 4 4M6 12h10"/>',
            'receipt'  => '<path d="M6 3h12v18l-3-2-3 2-3-2-3 2V3z"/><path d="M9 8h6M9 12h6M9 16h3"/>',
            'filter'   => '<path d="M3.5 5h17l-6.5 7.5v5.5l-4 2v-7.5L3.5 5z"/>',
            'refresh'  => '<path d="M20 11a8 8 0 10-2.3 5.7M20 4v7h-7"/>',
            'search'   => '<circle cx="11" cy="11" r="6.5"/><path d="M16 16l4.5 4.5"/>',
            'plus'     => '<path d="M12 5v14M5 12h14"/>',
            'edit'     => '<path d="M4 20h4L19 9l-4-4L4 16v4z"/><path d="M13.5 6.5l4 4"/>',
            'trash'    => '<path d="M4 7h16M9 7V4.5h6V7M6.5 7l1 12.5h9l1-12.5"/>',
            'check-circle' => '<circle cx="12" cy="12" r="9"/><path d="M8 12.5l2.8 2.8L16.5 9"/>',
            'x-circle' => '<circle cx="12" cy="12" r="9"/><path d="M9 9l6 6M15 9l-6 6"/>',
            'alert'    => '<path d="M12 4l9 15.5H3L12 4z"/><path d="M12 10v4M12 17v.2"/>',
            'ban'      => '<circle cx="12" cy="12" r="9"/><path d="M5.7 5.7l12.6 12.6"/>',
        ];
        $p = $paths[$name] ?? '';
        return '<svg class="' . $class . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' . $p . '</svg>';
    }
}
