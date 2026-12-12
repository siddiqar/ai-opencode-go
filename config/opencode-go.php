<?php

declare(strict_types=1);

use Siddiqar\AiOpencodeGo\OpencodeGoModels;

return [
    /*
    |--------------------------------------------------------------------------
    | OpenCode Go defaults
    |--------------------------------------------------------------------------
    |
    | The application builds one laravel/ai provider per platform key in
    | config/ai.php. These defaults are used when a provider entry does not
    | override the base URL, model, User-Agent, or session prefix.
    |
    */
    'base_url' => env('OPENCODE_GO_BASE_URL', OpencodeGoModels::DEFAULT_BASE_URL),
    'default_model' => env('OPENCODE_GO_MODEL', OpencodeGoModels::DEFAULT_MODEL),
    'session_prefix' => env('OPENCODE_GO_SESSION_PREFIX', OpencodeGoModels::DEFAULT_SESSION_PREFIX),
    'user_agent' => env('OPENCODE_GO_USER_AGENT', OpencodeGoModels::DEFAULT_USER_AGENT),

    /*
    |--------------------------------------------------------------------------
    | Live model catalog
    |--------------------------------------------------------------------------
    |
    | Labels, availability, capabilities, and pricing are read from
    | GET {base_url}/models. The short TTL controls normal reads; the long TTL
    | keeps the last known catalog during an OpenCode Go outage.
    |
    */
    'models_cache_store' => env('OPENCODE_GO_MODELS_CACHE_STORE'),
    'models_cache_ttl' => (int) env('OPENCODE_GO_MODELS_CACHE_TTL', 3600),
    'models_last_known_ttl' => (int) env('OPENCODE_GO_MODELS_LAST_KNOWN_TTL', 604800),
    'models_timeout' => (int) env('OPENCODE_GO_MODELS_TIMEOUT', 15),

    /*
    |--------------------------------------------------------------------------
    | Live health status
    |--------------------------------------------------------------------------
    |
    | OpenCode publishes per-service and per-model health plus ttft/tps at the
    | public status endpoint. It is cached briefly because it changes often.
    |
    */
    'status_url' => env('OPENCODE_GO_STATUS_URL', OpencodeGoModels::STATUS_URL),
    'status_cache_ttl' => (int) env('OPENCODE_GO_STATUS_CACHE_TTL', 60),
    'status_last_known_ttl' => (int) env('OPENCODE_GO_STATUS_LAST_KNOWN_TTL', 3600),
];
