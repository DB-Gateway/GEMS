<?php

return [
    // Development uses private local storage. This disk can later use a mounted QNAP share.
    'disk' => env('REGISTRATION_DOCUMENTS_DISK', 'registration_documents'),

    // Registration Processing Channels
    'processing_channels' => [
        'Gateway Liaison' => 'Gateway Liaison',
        'Rehistro PH' => 'Rehistro PH',
    ],

    // Gateway Liaison Officers
    'gateway_liaisons' => [
        'AUGUSTO CEASAR CRUZ',
        'YSMAEL GUERRERO',
        'RICHARD AYSON',
        'EDMUND JABINIGAY',
        'Others',
    ],

    // Document Branding & Logos
    'header_wordmark' => 'images/no-bg-gateway-logo-black.png',
    'logo' => 'images/gateway-logo.png',
    'watermark' => 'images/no-bg-gateway-logo-black.png',
    'footer_notice' => 'This document has been electronically generated and verified through the Gateway LTO System (GLPS).',
];
