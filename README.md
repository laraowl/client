# LaraOwl for Laravel

`laraowl/client` connects a Laravel application to LaraOwl. Follow a request from its route to the queries, cache operations, outgoing HTTP calls and exceptions it triggered. The client also tracks jobs, commands, scheduled tasks, mail and notifications.

**Requirements** · PHP 8.2 or later with zlib and Laravel 10–13. Install with Composer.

## Quick start

Create a project ingestion key under **Project Settings → API Keys**. Install the package in the application and let Laravel discover the service provider.

```sh
composer require laraowl/client
```

For LaraOwl Cloud, set the token in the application's environment.

```dotenv
LARAOWL_TOKEN=your-project-ingestion-key
```

The default server is `https://app.laraowl.com`. For Community, staging or private deployments, set `LARAOWL_SERVER_URL` to your server **before** adding the token. The service defaults to `laravel` and the environment to `APP_ENV` or `production`. Override them with `LARAOWL_SERVICE_NAME` and `LARAOWL_ENVIRONMENT`.

Keep credentials out of source control. If you cache configuration, refresh it and restart long-running application processes. Existing published configuration takes precedence. The optional `php artisan laraowl:install` command overwrites published configuration.

**Verify the connection** by opening a route in your application, then finding it under **Requests** in the same LaraOwl project. Open the request to inspect its duration, response size, peak memory and related events.

## Privacy

Configure capture in the monitored application. **Source code excerpts are off by default.** Stack traces still include file names and line numbers. All other capture switches default to `true`. Review them before deploying, especially when logs or URLs can contain personal data.

| Data | Environment variables |
| --- | --- |
| Stack frames and source excerpts | `LARAOWL_CAPTURE_STACK`, `LARAOWL_CAPTURE_SOURCE_CODE` |
| Exception and log messages | `LARAOWL_CAPTURE_EXCEPTION_MESSAGES`, `LARAOWL_CAPTURE_LOG_MESSAGES` |
| User ID, IP address and context | `LARAOWL_CAPTURE_USER`, `LARAOWL_CAPTURE_IP`, `LARAOWL_CAPTURE_CONTEXT` |
| Query strings, headers and request data | `LARAOWL_CAPTURE_QUERY_STRING`, `LARAOWL_CAPTURE_HEADERS`, `LARAOWL_CAPTURE_PAYLOAD` |

Set any switch to `false` to turn it off. To include source excerpts, enable both stack and source capture. Excerpts can appear in Markdown reports shared by project members.

- **Payloads** start with an empty field list. Set `LARAOWL_PAYLOAD_FIELDS=quantity,is_trial` to allow those fields when they contain small integers or booleans.
- **Headers** are limited to selected content, encoding and accept headers. Authorization and cookies are excluded.
- **Redaction** applies before delivery. Use `LARAOWL_REDACT_FIELDS` and `LARAOWL_REDACT_HEADERS` to specify additional exclusions.

## User profiles

By default, project members can see the authenticated user's ID, name and email when available. Set these options in the monitored application before sending traffic.

```dotenv
LARAOWL_CAPTURE_USER=true
LARAOWL_CAPTURE_USER_ID=true
LARAOWL_CAPTURE_USER_NAME=true
LARAOWL_CAPTURE_USER_EMAIL=true
LARAOWL_HASH_USER_ID=false
```

Set either of the first two options to `false` to omit the profile and its request references. Name and email can be disabled separately. For pseudonymous tracking, enable `LARAOWL_HASH_USER_ID` and supply a private random `LARAOWL_USER_HASH_KEY`. The SDK uses HMAC-SHA256 and omits name and email. Without a key it omits the identity entirely. Use a different key per project and the same key across services that share an identity namespace.

Changes apply to future telemetry. Previously collected records remain until deleted or expired. Check custom logs and request fields separately.

Laravel PHP reads the authenticated user's identifier, name and email. A custom `LaraowlClient::user()` resolver may provide `id`, `name` and `username` (the email address). Rebuild cached configuration after updating the SDK.

## Releases and distributed traces

Give each service a stable name. LaraOwl detects releases from deployment variables, Git metadata or the root package version when Laravel loads or caches configuration. Set `LARAOWL_RELEASE` explicitly if your build omits that metadata.

For a trace spanning multiple services, use a separate ingestion key for each service in the same project. Add trusted downstream hosts to `LARAOWL_TRACE_HOSTS`. Only enable `LARAOWL_ACCEPT_TRACEPARENT` behind an ingress that strips untrusted trace headers.

## Automatic delivery

No separate queue worker is required. Requests and commands hand off filtered records to a private SQLite outbox in Laravel storage. A PHP CLI process starts on demand, shares batches across local requests, then exits when idle. This requires a writable local filesystem, a Unix shell, PHP CLI, PDO SQLite, cURL and `proc_open`. On restricted hosts the SDK sends directly. Explicit records and fatal errors use direct delivery.

The sender targets 500 events or one second from the oldest event, with up to two requests in flight and a 4 MiB payload budget. JSON bodies of at least 16 KiB use gzip and fall back to plain JSON on HTTP 415. A timeout, 408, 429 or 5xx can trigger up to three total attempts with the same batch ID.

| Setting | Default | Effect |
| --- | --- | --- |
| `LARAOWL_INGEST_BUFFER` | 5000 | Local handoff capacity, also capped at 16 MiB of encoded records. Excess records are dropped. |
| `LARAOWL_INGEST_TIMEOUT` | 5 | Seconds per delivery attempt. |
| `LARAOWL_INGEST_ASYNC` | true | Set to false to send directly and avoid the local handoff. |
| `LARAOWL_INGEST_SPOOL` | unset | Optional private directory for longer outage recovery, up to 20 attempts. |
| `LARAOWL_QUEUE_CONNECTION` | unset | Explicitly use your existing Laravel queue and its worker instead of the automatic sender. |
| `LARAOWL_QUEUE_RETRY` | false | Enables up to 20 attempts for the explicit Laravel queue. |

The outbox contains filtered telemetry. Keep its directory off the public web root. The automatic sender expires unsent rows after five minutes, or after 24 hours with an explicit spool. A later request can restart a stopped sender. Review access and retention when rotating tokens, which isolate outboxes by destination and token. Monitor application queue depth separately with `LARAOWL_MONITOR_QUEUES`.

## Development

Run the PHP unit tests from this repository.

```sh
composer install
vendor/bin/phpunit
```

[Laravel setup guide](https://docs.laraowl.com/client) · [Delivery](https://docs.laraowl.com/delivery) · [Privacy](https://docs.laraowl.com/privacy)

## License

[MIT](LICENSE.md)
