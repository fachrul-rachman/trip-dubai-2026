<?php

return [
    'identity_index_key' => env('TRIP_IDENTITY_INDEX_KEY'),
    'agency_suffix' => env('TRIP_AZHR_SUFFIX_PATTERN') ?: '[0-9]+',
    'participant_limit' => env('TRIP_MAX_PARTICIPANTS'),
    'privacy_url' => env('TRIP_PRIVACY_NOTICE_URL'),
    'turnstile_site_key' => env('TURNSTILE_SITE_KEY'),
    'turnstile_secret_key' => env('TURNSTILE_SECRET_KEY'),
    'document_disk' => env('TRIP_DOCUMENT_DISK', 'local'),
    'openai_key' => env('OPENAI_API_KEY'),
    'openai_model' => env('OPENAI_MODEL') ?: 'gpt-6-luna',
    'openai_identity_approved' => env('TRIP_OPENAI_IDENTITY_APPROVED', false),
    'live_recovery' => env('TRIP_LIVE_RECOVERY_APPROVED', false),
];
