<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Meta API protection
    |--------------------------------------------------------------------------
    |
    | Feature flags let the platform fall back to the original Graph client
    | without rolling back messaging, webhooks, or WhatsApp connections.
    | Thresholds below are internal Crediping safeguards. They are not Meta's
    | published rate limits.
    |
    */

    'protection_enabled' => (bool) env('META_API_PROTECTION_ENABLED', true),
    'monitoring_enabled' => (bool) env('META_API_MONITORING_ENABLED', true),

    'thresholds' => [
        'moderate' => (int) env('META_API_THRESHOLD_MODERATE', 50),
        'warning' => (int) env('META_API_THRESHOLD_WARNING', 70),
        'critical' => (int) env('META_API_THRESHOLD_CRITICAL', 85),
        'emergency' => (int) env('META_API_THRESHOLD_EMERGENCY', 95),
    ],

    'pace' => [
        'enabled' => (bool) env('META_API_PACE_ENABLED', true),
        'global_per_second' => (int) env('META_API_GLOBAL_PER_SECOND', 20),
        'waba_per_second' => (int) env('META_API_WABA_PER_SECOND', 8),
        'max_wait_ms' => (int) env('META_API_MAX_WAIT_MS', 1500),
    ],

    'retry' => [
        'max_attempts' => (int) env('META_API_RETRY_MAX', 3),
        'base_delay_ms' => (int) env('META_API_RETRY_BASE_MS', 250),
        'max_delay_ms' => (int) env('META_API_RETRY_MAX_MS', 4000),
    ],

    'cache' => [
        'phone_ttl' => (int) env('META_API_CACHE_PHONE_TTL', 300),
        'waba_phones_ttl' => (int) env('META_API_CACHE_WABA_PHONES_TTL', 120),
        'templates_ttl' => (int) env('META_API_CACHE_TEMPLATES_TTL', 600),
    ],

    'retention_days' => (int) env('META_API_RETENTION_DAYS', 30),
    'dashboard_refresh_seconds' => (int) env('META_API_DASHBOARD_REFRESH', 30),
];
