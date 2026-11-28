<?php
/**
 * Product listing writer: server config.
 *
 * Copy this file OUTSIDE the web root, rename it and fill in your key:
 *   Hostinger:      domains/<your-domain>/private/listing-config.php (one level above public_html)
 *   Anywhere else:  any path, then point the LISTING_CONFIG environment variable at it
 *   Local php -S:   config.local.php in the repo root (gitignored, only read by the built-in server)
 *
 * Never commit the real file.
 */
return [
    // Which AI writes the listings: "gemini" (Google Gemini API, the default) or "claude" (Claude API).
    // Only the selected provider needs a key; keep the other one's settings to switch back later.
    'provider' => 'gemini',

    // --- Google Gemini (used when provider is "gemini") ---

    // Your Gemini API key, from Google AI Studio: https://aistudio.google.com/apikey
    // On the free tier Google may use what is sent to improve its products (photos included).
    'gemini_api_key' => '',

    // The browser asks for "best" or "fast"; it can't pick any other model.
    'gemini_models' => [
        'best' => 'gemini-3.8-flash',
        'fast' => 'gemini-3.1-flash-lite',
    ],

    // --- Claude (used when provider is "claude") ---

    // Your Claude API key, from https://platform.claude.com/settings/keys
    'anthropic_api_key' => '',

    // Optional. Sent as the anthropic-workspace-id header when set.
    'workspace_id' => '',

    // The browser asks for "best" or "fast"; it can't pick any other model.
    'models' => [
        'best' => 'claude-sonnet-5-5',
        'fast' => 'claude-haiku-5-5',
    ],

    // --- Shared settings ---

    // Output limit for each request, for both providers (Gemini: maxOutputTokens).
    // Thinking tokens count toward it.
    'max_tokens' => 4096,

    // false = every API call returns 503 "demo paused" and the page shows a friendly message.
    'enabled' => true,

    // One request = one language of one product. Set a limit to 0 to turn it off.
    'limits' => [
        'ip_per_hour'  => 30,   // per visitor IP
        'ip_per_day'   => 60,   // per visitor IP
        'site_per_day' => 600,  // whole site, resets at midnight UTC
    ],

    // Optional. Secret used to hash visitor IPs. Empty = derived from the selected provider's API key
    // (so switching providers starts the per-visitor counters afresh).
    'ip_salt' => '',

    // Optional. Folder for rate-limit counters and usage logs.
    // Empty = a listing-storage folder next to this config file (created with 0700).
    'storage_dir' => '',

    // Optional. Only change these for tests (tests/mock-anthropic.php and tests/mock-gemini.php).
    'anthropic_base_url' => 'https://api.anthropic.com',
    'gemini_base_url' => 'https://generativelanguage.googleapis.com',
];
