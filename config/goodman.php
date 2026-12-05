<?php

return [
    'bot_token' => env('GOODMAN_BOT_TOKEN', ''),
    'admins' => env('GOODMAN_ADMIN_IDS', ''),
    'support' => env('GOODMAN_SUPPORT', ''),
    'terms_url' => env('GOODMAN_TERMS_URL', ''),
    'timezone' => env('GOODMAN_TIMEZONE', 'UTC'),
    'webhook_url' => env('GOODMAN_WEBHOOK_URL'),
    'webhook_secret' => env('GOODMAN_WEBHOOK_SECRET', ''),
    'checkout_url' => env('GOODMAN_CHECKOUT_URL'),
    'project_key' => env('GOODMAN_PROJECT_KEY', ''),
    'service_bot_token' => env('GOODMAN_SERVICE_BOT_TOKEN', ''),
    'service_chat_id' => env('GOODMAN_SERVICE_CHAT_ID', ''),
    'api_token' => env('GOODMAN_API_TOKEN', ''),
    'tochka_client_id' => env('GOODMAN_TOCHKA_CLIENT_ID', ''),
    'tochka_client_secret' => env('GOODMAN_TOCHKA_CLIENT_SECRET', ''),
];
