<?php

return [

    // Enable or disable monitoring
    'enabled' => env('LARAOWL_ENABLED', true),

    'monitor_queues' => array_values(array_filter(array_map('trim', explode(',', (string) env('LARAOWL_MONITOR_QUEUES', ''))), 'strlen')),

    // Application Token and Server URL
    'token' => env('LARAOWL_TOKEN'),
    'server_url' => env('LARAOWL_SERVER_URL', 'https://laraowl.test'),

    // Metadata about the environment
    'environment' => [
        'deploy_id' => env('LARAOWL_DEPLOY'),
        'server_name' => env('LARAOWL_SERVER_NAME', gethostname()),
    ],

    // Only accept traceparent behind an ingress that strips untrusted headers.
    'accept_traceparent' => env('LARAOWL_ACCEPT_TRACEPARENT', false),
    'trace_hosts' => array_filter(array_map('trim', explode(',', (string) env('LARAOWL_TRACE_HOSTS', '')))),

    // Privacy and Data Redaction
    'privacy' => [
        'capture_source_code' => env('LARAOWL_CAPTURE_SOURCE_CODE', true),
        'capture_payload' => env('LARAOWL_CAPTURE_PAYLOAD', false),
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
        'timeout' => (float) env('LARAOWL_INGEST_TIMEOUT', 2.0),
        'buffer_size' => (int) env('LARAOWL_INGEST_BUFFER', 500),
    ],

    // Queue Settings
    //
    // When a connection is set, the HTTP POST to the Laraowl server is
    // dispatched to a queued job instead of blocking the request/command while
    // it completes. Leave LARAOWL_QUEUE_CONNECTION empty to keep the current
    // synchronous behavior; LARAOWL_QUEUE only names which queue to use once
    // queueing is enabled.
    //
    // LARAOWL_QUEUE defaults to null, meaning the connection's own default
    // queue -- so setting LARAOWL_QUEUE_CONNECTION alone is enough and a
    // stock `php artisan queue:work <connection>` picks the batches up. Name
    // a queue here only if you also run a worker listening on it, otherwise
    // the batches pile up unprocessed and telemetry stops with no error.
    'queue' => [
        'connection' => env('LARAOWL_QUEUE_CONNECTION'),
        'queue' => env('LARAOWL_QUEUE'),
        'delay' => (int) env('LARAOWL_QUEUE_DELAY', 0),
    ],

    // Offline outbox: when the server cannot be reached, records are kept on
    // this machine and sent once it is online again (desktop and mobile apps).
    //
    // Off by default: telemetry can hold sensitive data (queries, payloads,
    // exceptions), so writing it to local disk is opt-in. When enabled, the
    // directory is created with owner-only permissions (0700) and every file,
    // temporary files included, with 0600 on Unix.
    //
    // The outbox keeps at most max_files batches and max_bytes bytes
    // (compressed size on disk); past either limit the oldest batches are
    // dropped first. A single batch larger than max_bytes on its own is not
    // kept at all (a warning is logged), because storing it would push out
    // every other batch and still break the limit.
    'offline' => [
        'enabled' => env('LARAOWL_OFFLINE', false),
        'path' => env('LARAOWL_OFFLINE_PATH'), // default: storage/laraowl/outbox
        'max_files' => (int) env('LARAOWL_OFFLINE_MAX_FILES', 1000), // oldest are dropped first
        'max_bytes' => (int) env('LARAOWL_OFFLINE_MAX_BYTES', 50 * 1024 * 1024), // 50 MB, oldest are dropped first
        'retry_after' => (int) env('LARAOWL_OFFLINE_RETRY_AFTER', 60), // seconds to skip the network after a failure
        'drain_per_request' => (int) env('LARAOWL_OFFLINE_DRAIN', 5), // kept batches sent with each successful send
        'claim_timeout' => (int) env('LARAOWL_OFFLINE_CLAIM_TIMEOUT', 300), // seconds before a batch claimed by a crashed process is sent again
        'directory_permissions' => env('LARAOWL_OFFLINE_DIRECTORY_PERMISSIONS', '0700'),
        'file_permissions' => env('LARAOWL_OFFLINE_FILE_PERMISSIONS', '0600'),
    ],
];
