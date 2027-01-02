<?php

use Illuminate\Foundation\Application;
use Laraowl\Client\Release;

$release = app() instanceof Application
    ? Release::detect(base_path())
    : [];

return [

    // Enable or disable monitoring
    'enabled' => env('LARAOWL_ENABLED', true),

    'monitor_queues' => array_values(array_filter(array_map('trim', explode(',', (string) env('LARAOWL_MONITOR_QUEUES', ''))), 'strlen')),

    'inventory' => [
        'enabled' => env('LARAOWL_DEPENDENCY_MONITORING', true),
        'runtime' => env('LARAOWL_CAPTURE_RUNTIME_VERSIONS', true),
        'packages' => env('LARAOWL_CAPTURE_DEPENDENCIES', true),
        'discover' => env('LARAOWL_DISCOVER_PACKAGES', true),
        'exclude' => array_map('trim', explode(',', (string) env('LARAOWL_EXCLUDE_PACKAGES', ''))),
        'public' => array_map('trim', explode(',', (string) env('LARAOWL_PUBLIC_PACKAGES', ''))),
        'instance' => env('LARAOWL_INSTANCE_ID'),
    ],

    // Application Token and Server URL
    'flow_spool' => env('LARAOWL_FLOW_SPOOL'),
    'token' => env('LARAOWL_TOKEN'),
    'server_url' => env('LARAOWL_SERVER_URL', 'https://app.laraowl.com'),

    // Metadata about the environment
    'release' => $release,
    'environment' => [
        'service_name' => env('LARAOWL_SERVICE_NAME', 'laravel'),
        'name' => env('LARAOWL_ENVIRONMENT', env('APP_ENV', 'production')),
        'deploy_id' => $release['deploy'] ?? null,
        'server_name' => env('LARAOWL_SERVER_NAME', gethostname()),
    ],

    // Only accept traceparent behind an ingress that strips untrusted headers.
    'accept_traceparent' => env('LARAOWL_ACCEPT_TRACEPARENT', false),
    'trace_hosts' => array_filter(array_map('trim', explode(',', (string) env('LARAOWL_TRACE_HOSTS', '')))),

    // Privacy and Data Redaction
    'privacy' => [
        'detect_token_exposure' => env('LARAOWL_DETECT_TOKEN_EXPOSURE', false),
        'capture_security_events' => env('LARAOWL_CAPTURE_SECURITY_EVENTS', true),
        'capture_cache_keys' => env('LARAOWL_CAPTURE_CACHE_KEYS', true),
        'capture_sql' => env('LARAOWL_CAPTURE_SQL', true),
        'capture_server' => env('LARAOWL_CAPTURE_SERVER', true),
        'capture_execution_ids' => env('LARAOWL_CAPTURE_EXECUTION_IDS', true),
        'capture_stack' => env('LARAOWL_CAPTURE_STACK', true),
        'capture_source_code' => env('LARAOWL_CAPTURE_SOURCE_CODE', false),
        'capture_exception_messages' => env('LARAOWL_CAPTURE_EXCEPTION_MESSAGES', true),
        'capture_log_messages' => env('LARAOWL_CAPTURE_LOG_MESSAGES', true),
        'capture_user' => env('LARAOWL_CAPTURE_USER', true),
        'capture_user_id' => env('LARAOWL_CAPTURE_USER_ID', true),
        'capture_user_name' => env('LARAOWL_CAPTURE_USER_NAME', true),
        'capture_user_email' => env('LARAOWL_CAPTURE_USER_EMAIL', true),
        'hash_user_id' => env('LARAOWL_HASH_USER_ID', false),
        'user_hash_key' => env('LARAOWL_USER_HASH_KEY'),
        'capture_ip' => env('LARAOWL_CAPTURE_IP', true),
        'capture_context' => env('LARAOWL_CAPTURE_CONTEXT', true),
        'capture_query_string' => env('LARAOWL_CAPTURE_QUERY_STRING', true),
        'capture_headers' => env('LARAOWL_CAPTURE_HEADERS', true),
        'payload_fields' => array_map('trim', explode(',', env('LARAOWL_PAYLOAD_FIELDS', ''))),
        'capture_payload' => env('LARAOWL_CAPTURE_PAYLOAD', true),
        'redact_fields' => explode(',', env('LARAOWL_REDACT_FIELDS', '_token,password,password_confirmation')),
        'redact_headers' => explode(',', env('LARAOWL_REDACT_HEADERS', 'Authorization,Cookie,Proxy-Authorization,X-XSRF-TOKEN')),
    ],

    // Sampling Rates (1.0 = capture everything)
    'sampling' => [
        'requests' => (float) env('LARAOWL_SAMPLE_REQUESTS', 1.0),
        'keep_errors' => env('LARAOWL_KEEP_HTTP_ERRORS', false),
        'slow_ms' => (int) env('LARAOWL_KEEP_SLOW_MS', 0),
        'commands' => (float) env('LARAOWL_SAMPLE_COMMANDS', 1.0),
        'exceptions' => (float) env('LARAOWL_SAMPLE_EXCEPTIONS', 1.0),
        'tasks' => (float) env('LARAOWL_SAMPLE_TASKS', 1.0),
    ],

    // What to ignore
    'ignore' => [
        'cache' => env('LARAOWL_IGNORE_CACHE', false),
        'mail' => env('LARAOWL_IGNORE_MAIL', false),
        'notifications' => env('LARAOWL_IGNORE_NOTIFICATIONS', false),
        'queries' => env('LARAOWL_IGNORE_QUERIES', false),
        'outgoing_requests' => env('LARAOWL_IGNORE_OUTGOING', false),
    ],

    // Transmission Settings
    'ingest' => [
        'timeout' => (float) env('LARAOWL_INGEST_TIMEOUT', 5.0),
        'buffer_size' => (int) env('LARAOWL_INGEST_BUFFER', 5000),
        'max_bytes' => (int) env('LARAOWL_INGEST_MAX_BYTES', 16777216),
        'async' => env('LARAOWL_INGEST_ASYNC', true),
        'spool' => env('LARAOWL_INGEST_SPOOL'),
    ],

    // Optional Laravel queue override. Otherwise use the self-starting sender.
    // Only select a named queue if your application already listens to it.
    'queue' => [
        'connection' => env('LARAOWL_QUEUE_CONNECTION'),
        // Requires server-side batch deduplication. Queued sends honor Retry-After
        // and retain the original batch ID for up to 20 attempts.
        'retry' => env('LARAOWL_QUEUE_RETRY', false),
        'queue' => env('LARAOWL_QUEUE'),
        'delay' => (int) env('LARAOWL_QUEUE_DELAY', 0),
    ],
];
