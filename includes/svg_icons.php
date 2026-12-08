<?php
/**
 * SVG Icons Library
 * Provides consistent, scalable SVG icons for the entire application
 */

function svgIcon($name, $size = 24, $className = '', $extraStyle = '') {
    $style = "width:{$size}px; height:{$size}px; vertical-align:middle; display:inline-block;";
    if ($extraStyle) {
        $style .= ' ' . $extraStyle;
    }

    $icons = [
        'wave' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="'.$className.'" style="'.$style.'"><path d="M12 17l-5-5m10 0l-5 5m0-10L7 12m10 0l5-5"/><path d="M12 2c5.523 0 10 4.477 10 10s-4.477 10-10 10S2 17.523 2 12 6.477 2 12 2z"/></svg>',
        
        'zap' => '<svg viewBox="0 0 24 24" fill="currentColor" class="'.$className.'" style="'.$style.'"><path d="M13 2L3 14h9l-1 8 10-12h-9l1-8z" fill="currentColor"/></svg>',
        
        'wrench' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="'.$className.'" style="'.$style.'"><path d="M14.7 6.3a1 1 0 0 0 0 1.4l1.6 1.6a1 1 0 0 0 1.4 0l3.77-3.77a6 6 0 0 1-7.94 7.94l-6.91 6.91a2.12 2.12 0 1 1-3-3l6.91-6.91a6 6 0 0 1 7.94-7.94l-3.76 3.76z"/></svg>',
        
        'checkmark' => '<svg viewBox="0 0 24 24" fill="currentColor" class="'.$className.'" style="'.$style.'"><path d="M9 16.17L4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41L9 16.17z"/></svg>',
        
        'x-mark' => '<svg viewBox="0 0 24 24" fill="currentColor" class="'.$className.'" style="'.$style.'"><path d="M18.3 5.71L12.71 11.3l5.59 5.59L16.89 19 11.3 13.41 5.71 19 4.3 17.59 9.89 12 4.3 6.41 5.71 5 11.3 10.59 16.89 5z"/></svg>',
        
        'clipboard' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="'.$className.'" style="'.$style.'"><path d="M16 4h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2m-2-1v2m12-2v2M9 11h6m-6 4h6m-6 4h6"/></svg>',
        
        'message' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="'.$className.'" style="'.$style.'"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg>',
        
        'mail' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="'.$className.'" style="'.$style.'"><path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"/><polyline points="22,6 12,13 2,6"/></svg>',
        
        'pin' => '<svg viewBox="0 0 24 24" fill="currentColor" class="'.$className.'" style="'.$style.'"><path d="M12 2C8.13 2 5 5.13 5 9c0 5.25 7 13 7 13s7-7.75 7-13c0-3.87-3.13-7-7-7zm0 9.5a2.5 2.5 0 0 1 0-5 2.5 2.5 0 0 1 0 5z"/></svg>',
        
        'money' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="'.$className.'" style="'.$style.'"><rect x="1" y="4" width="22" height="16" rx="2" ry="2"/><line x1="1" y1="10" x2="23" y2="10"/><circle cx="12" cy="14" r="2"/></svg>',
        
        'star' => '<svg viewBox="0 0 24 24" fill="currentColor" class="'.$className.'" style="'.$style.'"><path d="M12 2l3.09 6.26L22 9.27l-5 4.87 1.18 6.88L12 17.77l-6.18 3.25L7 14.14 2 9.27l6.91-1.01L12 2z"/></svg>',
        
        'star-empty' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="'.$className.'" style="'.$style.'"><polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2"/></svg>',

        'bell' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="'.$className.'" style="'.$style.'"><path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.73 21a2 2 0 0 1-3.46 0"/></svg>',
        
        'alert' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="'.$className.'" style="'.$style.'"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>',
        
        'siren' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="'.$className.'" style="'.$style.'"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>',

        'chart' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="'.$className.'" style="'.$style.'"><line x1="18" y1="20" x2="18" y2="10"/><line x1="12" y1="20" x2="12" y2="4"/><line x1="6" y1="20" x2="6" y2="14"/></svg>',
        
        'calendar' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="'.$className.'" style="'.$style.'"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>',
        
        'user' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="'.$className.'" style="'.$style.'"><circle cx="12" cy="8" r="4"/><path d="M6 21v-2a4 4 0 0 1 4-4h4a4 4 0 0 1 4 4v2"/></svg>',
        
        'users' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="'.$className.'" style="'.$style.'"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>',

        'settings' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="'.$className.'" style="'.$style.'"><circle cx="12" cy="12" r="3"/><path d="M12 1v6m0 6v6M4.22 4.22l4.24 4.24m5.08 5.08l4.24 4.24M1 12h6m6 0h6M4.22 19.78l4.24-4.24m5.08-5.08l4.24-4.24"/></svg>',
        
        'lock' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="'.$className.'" style="'.$style.'"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>',
        
        'phone' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="'.$className.'" style="'.$style.'"><path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72 12.84 12.84 0 0 0 .7 2.81 2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45 12.84 12.84 0 0 0 2.81.7A2 2 0 0 1 22 16.92z"/></svg>',
        
        'map' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="'.$className.'" style="'.$style.'"><polygon points="1 6 1 22 8 18 16 22 23 18 23 2 16 6 8 2 1 6"/><line x1="8" y1="2" x2="8" y2="18"/><line x1="16" y1="6" x2="16" y2="22"/></svg>',
        
        'search' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="'.$className.'" style="'.$style.'"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>',
        
        'arrow-right' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="'.$className.'" style="'.$style.'"><line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/></svg>',
        
        'home' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="'.$className.'" style="'.$style.'"><path d="M3 9l9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/><polyline points="9 22 9 12 15 12 15 22"/></svg>',
        
        'folder' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="'.$className.'" style="'.$style.'"><path d="M22 19a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h5l2 3h9a2 2 0 0 1 2 2z"/></svg>',
        
        'trash' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="'.$className.'" style="'.$style.'"><polyline points="3 6 5 6 21 6"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/><line x1="10" y1="11" x2="10" y2="17"/><line x1="14" y1="11" x2="14" y2="17"/></svg>',
        
        'edit' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="'.$className.'" style="'.$style.'"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"/><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"/></svg>',
        
        'time' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="'.$className.'" style="'.$style.'"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>',
        
        'hourglass' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="'.$className.'" style="'.$style.'"><path d="M6 2h12v6H6V2zm0 14h12v6H6v-6z"/><line x1="9" y1="8" x2="15" y2="16"/><line x1="15" y1="8" x2="9" y2="16"/></svg>',
        
        'eye' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="'.$className.'" style="'.$style.'"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>',

        'eye-off' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="'.$className.'" style="'.$style.'"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"/><line x1="1" y1="1" x2="23" y2="23"/></svg>',
        
        'plus' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="'.$className.'" style="'.$style.'"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>',
        
        'download' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="'.$className.'" style="'.$style.'"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>',
        
        'upload' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="'.$className.'" style="'.$style.'"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/></svg>',

        'shield' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="'.$className.'" style="'.$style.'"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>',

        'image' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="'.$className.'" style="'.$style.'"><rect x="3" y="3" width="18" height="18" rx="2" ry="2"/><circle cx="8.5" cy="8.5" r="1.5"/><polyline points="21 15 16 10 5 21"/></svg>',

        'camera' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="'.$className.'" style="'.$style.'"><path d="M23 19a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h4l2-3h6l2 3h4a2 2 0 0 1 2 2z"/><circle cx="12" cy="13" r="4"/></svg>',

        'brain' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="'.$className.'" style="'.$style.'"><path d="M9.5 2A2.5 2.5 0 0 1 12 4.5v15a2.5 2.5 0 0 1-4.96.44 2.5 2.5 0 0 1-2.96-3.08 3 3 0 0 1-.34-5.58 2.5 2.5 0 0 1 1.32-4.24A2.5 2.5 0 0 1 9.5 2z"/><path d="M14.5 2A2.5 2.5 0 0 0 12 4.5v15a2.5 2.5 0 0 0 4.96.44 2.5 2.5 0 0 0 2.96-3.08 3 3 0 0 0 .34-5.58 2.5 2.5 0 0 0-1.32-4.24A2.5 2.5 0 0 0 14.5 2z"/></svg>',

        'door' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="'.$className.'" style="'.$style.'"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/></svg>',

        'trophy' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="'.$className.'" style="'.$style.'"><path d="M6 9H4.5a2.5 2.5 0 0 1 0-5H6"/><path d="M18 9h1.5a2.5 2.5 0 0 0 0-5H18"/><path d="M4 22h16"/><path d="M10 14.66V17c0 .55-.45 1-1 1H8c-.55 0-1 .45-1 1v1c0 .55.45 1 1 1h8c.55 0 1-.45 1-1v-1c0-.55-.45-1-1-1h-1c-.55 0-1-.45-1-1v-2.34"/><path d="M18 2H6v7a6 6 0 0 0 12 0V2z"/></svg>',

        'document' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="'.$className.'" style="'.$style.'"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/><polyline points="10 9 9 9 8 9"/></svg>',

        'compass' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="'.$className.'" style="'.$style.'"><circle cx="12" cy="12" r="10"/><polygon points="16.24 7.76 14.12 14.12 7.76 16.24 9.88 9.88 16.24 7.76"/></svg>',

        'send' => '<svg viewBox="0 0 24 24" fill="currentColor" class="'.$className.'" style="'.$style.'"><path d="M2.01 21L23 12 2.01 3 2 10l15 2-15 2z"/></svg>',

        'target' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="'.$className.'" style="'.$style.'"><circle cx="12" cy="12" r="10"/><line x1="22" y1="12" x2="18" y2="12"/><line x1="6" y1="12" x2="2" y2="12"/><line x1="12" y1="6" x2="12" y2="2"/><line x1="12" y1="22" x2="12" y2="18"/></svg>',

        'radio' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="'.$className.'" style="'.$style.'"><path d="M4.93 19.07A10 10 0 0 1 4.93 4.93"/><path d="M19.07 4.93a10 10 0 0 1 0 14.14"/><path d="M7.76 16.24a6 6 0 0 1 0-8.48"/><path d="M16.24 7.76a6 6 0 0 1 0 8.48"/><circle cx="12" cy="12" r="2"/></svg>',

        'dot' => '<svg viewBox="0 0 24 24" fill="currentColor" class="'.$className.'" style="'.$style.'"><circle cx="12" cy="12" r="6"/></svg>',

        'sparkles' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="'.$className.'" style="'.$style.'"><path d="M12 3v1m0 16v1m9-9h-1M4 12H3m15.364 6.364l-.707-.707M6.343 6.343l-.707-.707m12.728 0l-.707.707M6.343 17.657l-.707.707M16 12a4 4 0 1 1-8 0 4 4 0 0 1 8 0z"/></svg>',

        // Service category icons
        'broom' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="'.$className.'" style="'.$style.'"><path d="M18 3l3 3L8 19l-5 2 2-5L18 3z"/></svg>',
        
        'saw' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="'.$className.'" style="'.$style.'"><path d="M21 16l-7-7-4 4 7 7 4-4z"/><path d="M14 9l-2-2-7 7 3 3 6-8z"/><circle cx="6" cy="15" r="1.5"/></svg>',
        
        'palette' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="'.$className.'" style="'.$style.'"><circle cx="13.5" cy="6.5" r=".5" fill="currentColor"/><circle cx="17.5" cy="10.5" r=".5" fill="currentColor"/><circle cx="8.5" cy="7.5" r=".5" fill="currentColor"/><circle cx="6.5" cy="12.5" r=".5" fill="currentColor"/><path d="M12 2C6.5 2 2 6.5 2 12s4.5 10 10 10c.926 0 1.648-.746 1.648-1.688 0-.437-.18-.835-.437-1.125-.29-.289-.438-.652-.438-1.125a1.64 1.64 0 0 1 1.668-1.668h1.996c3.051 0 5.555-2.503 5.555-5.554C21.965 6.012 17.461 2 12 2z"/></svg>',
        
        'snowflake' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="'.$className.'" style="'.$style.'"><line x1="12" y1="2" x2="12" y2="22"/><line x1="2" y1="12" x2="22" y2="12"/><line x1="4.93" y1="4.93" x2="19.07" y2="19.07"/><line x1="19.07" y1="4.93" x2="4.93" y2="19.07"/></svg>',
        
        'plant' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="'.$className.'" style="'.$style.'"><path d="M7 20h10"/><path d="M12 20v-8"/><path d="M12 12a5 5 0 0 1 5-5h2v2a5 5 0 0 1-5 5h-2z"/><path d="M12 12a5 5 0 0 0-5-5H5v2a5 5 0 0 0 5 5h2z"/></svg>',
        
        'package' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="'.$className.'" style="'.$style.'"><line x1="16.5" y1="9.4" x2="7.5" y2="4.21"/><path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"/><polyline points="3.27 6.96 12 12.01 20.73 6.96"/><line x1="12" y1="22.08" x2="12" y2="12"/></svg>',
    ];
    
    return isset($icons[$name]) ? $icons[$name] : '';
}

/**
 * Get inline SVG with specific color
 */
function svgIconColored($name, $color = 'currentColor', $size = 24, $className = '', $extraStyle = '') {
    $svg = svgIcon($name, $size, $className, $extraStyle);
    return str_replace('currentColor', $color, $svg);
}

/**
 * Helper function to render star ratings as sharp SVGs
 */
function renderStarRating($rating, $max = 5, $size = 14) {
    $rating = (float)$rating;
    $rounded = (int)round($rating);
    $html = '<span class="star-rating-svg" style="display:inline-flex;align-items:center;gap:2px;color:var(--color-warning, #F59E0B);vertical-align:middle;">';
    for ($i = 1; $i <= $max; $i++) {
        if ($i <= $rounded) {
            $html .= svgIcon('star', $size);
        } else {
            $html .= svgIcon('star-empty', $size, '', 'opacity:0.4;');
        }
    }
    $html .= '</span>';
    return $html;
}

/**
 * Helper function for category icons (supports emoji fallback or category names)
 */
function getCategoryIconSvg($iconOrName, $size = 24, $className = '', $fallbackName = '') {
    $map = [
        '🔧' => 'wrench',
        '⚡' => 'zap',
        '🧹' => 'broom',
        '🪚' => 'saw',
        '🎨' => 'palette',
        '❄️' => 'snowflake',
        '❄'  => 'snowflake',
        '🌿' => 'plant',
        '📦' => 'package',
        'plumbing' => 'wrench',
        'electrical' => 'zap',
        'house cleaning' => 'broom',
        'cleaning' => 'broom',
        'carpentry' => 'saw',
        'painting' => 'palette',
        'hvac' => 'snowflake',
        'gardening' => 'plant',
        'moving' => 'package',
    ];

    $raw = trim((string)$iconOrName);

    // If icon is corrupted (question marks) or empty, fall back to category name if provided
    if (preg_match('/^\?+$/', $raw) || $raw === '') {
        $raw = trim((string)$fallbackName);
    }

    // Direct check if $raw is already a recognized SVG icon key
    $svg = svgIcon($raw, $size, $className);
    if ($svg) {
        return $svg;
    }

    // Check mapping (exact or lowercase)
    $lower = strtolower($raw);
    $mappedKey = $map[$raw] ?? ($map[$lower] ?? null);
    if ($mappedKey) {
        $svg = svgIcon($mappedKey, $size, $className);
        if ($svg) {
            return $svg;
        }
    }

    // Try fallback name if provided and not yet resolved
    if ($fallbackName !== '' && $fallbackName !== $raw) {
        $fallbackLower = strtolower(trim((string)$fallbackName));
        $mappedFallback = $map[$fallbackName] ?? ($map[$fallbackLower] ?? $fallbackLower);
        $svg = svgIcon($mappedFallback, $size, $className);
        if ($svg) {
            return $svg;
        }
    }

    // If string still contains only question marks or is empty, use default wrench icon
    if (preg_match('/^\?+$/', $raw) || $raw === '') {
        return svgIcon('wrench', $size, $className);
    }

    // Unknown database icon values must remain an icon, not raw markup or a
    // service name that can overflow compact cards and table cells.
    return svgIcon('wrench', $size, $className);
}

/**
 * Helper function for notification icons
 */
function getNotificationIcon($type) {
    $icons = [
        'booking' => svgIcon('clipboard', 20),
        'arrival' => svgIcon('pin', 20),
        'review'  => svgIcon('star', 20),
        'default' => svgIcon('bell', 20),
    ];
    return $icons[$type] ?? $icons['default'];
}

/**
 * Helper function for KPI icons
 */
function getKpiIcon($type) {
    $icons = [
        'success' => svgIcon('checkmark', 28),
        'warning' => svgIcon('alert', 28),
        'info'    => svgIcon('clipboard', 28),
        'money'   => svgIcon('money', 28),
        'users'   => svgIcon('users', 28),
        'star'    => svgIcon('star', 28),
    ];
    return $icons[$type] ?? '';
}
?>
