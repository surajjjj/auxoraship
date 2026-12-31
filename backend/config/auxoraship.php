<?php

return [
    // Encrypts provider credentials. 32 random bytes in base64: php -r "echo base64_encode(random_bytes(32));"
    // Several keys may be listed as id:base64,id:base64. The first one encrypts; the others can still decrypt.
    'credential_keys' => env('CREDENTIAL_KEYS'),
    'hash_key' => env('HASH_KEY', env('APP_KEY')),
    'panel_url' => env('PANEL_URL', 'http://localhost:3000'),
    'public_url' => env('PUBLIC_API_URL', env('APP_URL')),
    'signup_enabled' => env('SIGNUP_ENABLED', true),

    // The test courier returns TEST numbers and moves no parcels. Accounts made with it are always marked as test.
    'test_courier_enabled' => env('TEST_COURIER_ENABLED', true),

    // The Ekart adapter follows an unofficial client. Switch it on only after checking it against Ekart's own document.
    'ekart_enabled' => env('EKART_ENABLED', false),

    // Only for local development and tests. Never true on a public server.
    'allow_private_urls' => env('ALLOW_PRIVATE_URLS', false),

    'shopify_version' => env('SHOPIFY_API_VERSION', '2026-10'),
    'sms_enabled' => false,
    'whatsapp_enabled' => false,
];
