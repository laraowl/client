# LaraOwl for Laravel

> **Upgrading to v1.4.0?** [Follow the upgrade checklist](RELEASE_NOTES.md#upgrade-from-v130). Update Community to v1.5.0 and migrate first, or confirm Cloud accepts security events and inventory. On older receivers, set both `LARAOWL_CAPTURE_SECURITY_EVENTS=false` and `LARAOWL_DEPENDENCY_MONITORING=false` before upgrading. Older servers may reject mixed batches.

`laraowl/client` connects a Laravel application to LaraOwl. Follow a request from its route to the queries, cache operations, outgoing HTTP calls and exceptions it triggered. The client also tracks jobs, commands, scheduled tasks, mail and notifications.

> **Carbon 2 security warning** — Laravel 10 requires Carbon 2, which is affected by [GHSA-5cvh-686p-h46c](https://github.com/CarbonPHP/carbon/security/advisories/GHSA-5cvh-686p-h46c) and [GHSA-3hfg-7jjg-93f8](https://github.com/CarbonPHP/carbon/security/advisories/GHSA-3hfg-7jjg-93f8). Long inputs to `Carbon::translateTimeString()` or `CarbonInterval::createFromFormat()` can cause excessive CPU use. This SDK retains Carbon 2 compatibility without fixing those issues. Avoid passing untrusted input to these methods. Upgrade to a compatible Laravel release and require `nesbot/carbon:^3.17` in your application, then run `composer audit --no-dev`. The SDK requires at least 3.17.0 when using Carbon 3.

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

## Activity privacy

Set these options in the monitored service. Each defaults to `true`. Set
`LARAOWL_CAPTURE_CACHE_KEYS=false` to hide cache keys, `LARAOWL_CAPTURE_SERVER=false`
to omit server names or `LARAOWL_CAPTURE_EXECUTION_IDS=false` to omit worker and
execution identifiers. Sensitive cache keys stay redacted. Use
`LARAOWL_CAPTURE_SQL=false` to omit SQL text. Trace and span IDs still link events.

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

## Dependency monitoring

The Laravel scheduler runs `laraowl:dependencies` hourly when the client is enabled. It reports the scheduler's PHP version, Laravel version, selected loaded extensions and allowed non-development Composer packages. Run it with the same release and PHP environment as the service you want to monitor. A scheduler on one node cannot inspect other nodes.

The SDK reads Composer's installed versions and uses `composer.lock` only as a fallback. It sends names, versions and dependency kinds for allowed packages, plus an omitted count. It does not upload the manifest or lock file. Extend the built-in list with `LARAOWL_PUBLIC_PACKAGES=vendor/public-one,vendor/public-two` only for names approved for reporting. Laravel's version belongs to runtime capture. Disabling inventory alone leaves the separate security audit in place.

| Application setting | Default | Effect |
| --- | --- | --- |
| `LARAOWL_DEPENDENCY_MONITORING` | `true` | Send scheduled inventory reports |
| `LARAOWL_CAPTURE_RUNTIME_VERSIONS` | `true` | Include runtime versions in the inventory |
| `LARAOWL_CAPTURE_DEPENDENCIES` | `true` | Include supported package versions |
| `LARAOWL_INSTANCE_ID` | Automatic | Override the identity of this reporting instance |

Leave `LARAOWL_INSTANCE_ID` unset to use the hostname. For changing hostnames, assign a stable, distinct value to each concurrent replica of the same service, such as `web-01` and `web-02`. The inventory sends a SHA-256 digest of the identifier. Avoid secrets and customer data in this value.

The PHP SDK now includes Livewire and discovers public packages from local Composer metadata. It checks the Packagist notification URL and matches the installed reference and version. No registry request is made. This is a metadata signal, not proof of origin. For private mirrors or forks, set `LARAOWL_DISCOVER_PACKAGES=false` to use only built-in and explicitly approved names. Use `LARAOWL_EXCLUDE_PACKAGES` for comma-separated exact package names to omit, including built-in packages. Runtime and framework reporting are configured separately. Issue and notification thresholds are managed on the v1.5.0 receiver.

An unchanged inventory can send a heartbeat instead of the package list for up to 24 hours. Check **Insights → Dependencies** after the first scheduled report. The receiving server matches reported versions against its local advisory feeds. Missing coverage cannot establish that an application is free of vulnerabilities.

## Security events

Upgrade your ingestion server to support `security-event` records before updating the client. Capture is on by default and follows trace sampling. Set `LARAOWL_CAPTURE_SECURITY_EVENTS=false` to disable it. Rebuild cached configuration and restart long-running processes after changing this setting.

| Source | Recorded outcomes |
| --- | --- |
| Laravel authentication events | `auth.login_success`, `auth.login_failed`, `auth.lockout`, `auth.password_reset`, `session.invalidated` (sign-out of a known account on this or other devices) |
| Fortify two-factor failure | `auth.mfa_failed` |
| Spatie Permission role or permission changes on users, when package events are enabled | `user.permission_changed` |
| Authorization exception on a handled response or HTTP 429 | `authorization.denied`, `api.rate_limited` |

Each outcome shares its trace ID with the request. A login redirect, a hidden menu item or a 403 status alone does not count as a failed login. The client records observations without blocking requests.

For custom authentication flows, record an outcome from the table only when your application does not already dispatch the corresponding event. Use `upload.suspicious` for confirmed scanner findings and `response.sensitive_data` for confirmed exposures your application detects.

```php
use Laraowl\Client\Facades\LaraowlClient;

if ($scannerConfirmedSuspiciousUpload) {
    LaraowlClient::securityEvent('upload.suspicious', $request->user());
}
```

The optional second argument accepts an authenticated user or its ID. Security events use a pseudonym scoped to the ingestion token and never include credentials, raw account IDs, file contents or response bodies. When Laravel resolves the account, a failed login can be correlated with a subsequent success. An unknown account has no pseudonym. Rotating the token changes the pseudonym. Disable user or user ID capture to omit it. Disable IP capture to omit the request IP. Ordinary request and profile records follow their own privacy settings.

Set `LARAOWL_DETECT_TOKEN_EXPOSURE=true` to check for your project's exact `owl_ing_` key in response headers at the framework hook. This optional check skips Set-Cookie and stops after 16 KiB of header values. It emits `response.sensitive_data` without copying the matching header or reading the response body. It does not inspect files or detect arbitrary secrets. Leave it off for endpoints that intentionally return an ingestion key.

## Releases and distributed traces

Give each service a stable name. LaraOwl detects releases from deployment variables, Git metadata or the root package version when Laravel loads or caches configuration. Set `LARAOWL_RELEASE` explicitly if your build omits that metadata.

For a trace spanning multiple services, use a separate ingestion key for each service in the same project. Add trusted downstream hosts to `LARAOWL_TRACE_HOSTS`. Only enable `LARAOWL_ACCEPT_TRACEPARENT` behind an ingress that strips untrusted trace headers.

## Automatic delivery

No separate queue worker is required. Requests and commands hand off filtered records to a private SQLite outbox in Laravel storage. A PHP CLI process starts on demand, shares batches across local requests, then exits when idle. This requires a writable local filesystem, a Unix shell, PHP CLI, PDO SQLite, cURL and `proc_open`. On restricted hosts the SDK sends directly. Explicit records and fatal errors use direct delivery.

The sender targets 500 events or one second from the oldest event, with up to two requests in flight and a 4 MiB payload budget. JSON bodies of at least 16 KiB use gzip and fall back to plain JSON on HTTP 415. A timeout, 408, 429 or 5xx can trigger up to three total attempts with the same batch ID.

| Setting | Default | Effect |
| --- | --- | --- |
| `LARAOWL_INGEST_BUFFER` | 5000 | Maximum pending events in the automatic outbox. |
| `LARAOWL_INGEST_MAX_BYTES` | 16777216 | Maximum encoded payload bytes per outbox (16 MiB). Non-positive values use the default. |
| `LARAOWL_INGEST_TIMEOUT` | 5 | Seconds per delivery attempt. |
| `LARAOWL_INGEST_ASYNC` | true | Set to false to send directly and avoid the local handoff. |
| `LARAOWL_INGEST_SPOOL` | unset | Optional private directory for longer outage recovery, up to 20 attempts. |
| `LARAOWL_QUEUE_CONNECTION` | unset | Explicitly use your existing Laravel queue and its worker instead of the automatic sender. |
| `LARAOWL_QUEUE_RETRY` | false | Enables up to 20 attempts for the explicit Laravel queue. |

The outbox contains filtered telemetry. Keep its directory off the public web root. The automatic sender expires unsent rows after five minutes, or after 24 hours with an explicit spool. A later request can restart a stopped sender. Review access and retention when rotating tokens, which isolate outboxes by destination and token. Monitor application queue depth separately with `LARAOWL_MONITOR_QUEUES`.

The sender pauses all batches in the same local outbox after a network failure, HTTP 408, 429 or 5xx. Consecutive failed rounds wait 1, 2, 4, 8, 16, 32 and then 60 seconds. A longer `Retry-After` can extend the pause up to 300 seconds. A round without transient errors resets the backoff. New requests can still enqueue during the pause. Each endpoint and token pair has its own outbox.

When either capacity limit would be exceeded, the SDK drops the incoming group and counts its records. Lowering the limit does not delete pending events. SQLite indexes, file overhead and unused pages are outside the byte budget. Restart long-running workers and refresh cached configuration after changing settings.

### Diagnose an empty dashboard

Run these commands in the monitored Laravel application on the host you want to inspect.

```bash
php artisan laraowl:doctor
php artisan laraowl:doctor --test
php artisan laraowl:doctor --test --report > doctor.json
```

Without `--test`, Doctor stays offline. Add `--test` to check connectivity and the project key. It sends one empty POST to `/api/records` with a deliberately invalid batch ID. The current receiver authenticates before returning HTTP 422 with `Invalid batch ID.` Only that response confirms the key. Redirects are never followed. An unrecognized response leaves authentication unverified.

No test event enters project statistics. `processing: unverified` means the check cannot confirm intake limits, queue processing, storage or dashboard visibility. If the key works, check the project and time range, delivery backlog and receiver workers.

`--report` and `--json` print JSON without the token, destination, local paths, response body or customer records. Redirect stdout to save it. A `problem_` entry exits with code 1. Warnings flag settings worth reviewing, including zero sampling.

The report reads the local outbox without sending data or showing event contents, tokens or paths. It shows pending records, encoded bytes, the configured byte limit, age of the oldest record in seconds, cumulative sent and dropped counts, last HTTP status (0 for a transport error) and remaining cooldown. No existing outbox means zero pending records. The mode reflects configuration, not a server connectivity test. Direct delivery, disabled monitoring and Laravel queues have no automatic outbox report.

Thanks to [S M Rishad (@rishadblack)](https://github.com/laraowl/client/pull/8) for the offline delivery proposal that inspired these improvements to the SQLite sender.


## Development

Run the PHP unit tests from this repository.

```sh
composer install
vendor/bin/phpunit
```

[Laravel setup guide](https://docs.laraowl.com/client) · [Delivery](https://docs.laraowl.com/delivery) · [Privacy](https://docs.laraowl.com/privacy)

## License

[MIT](LICENSE.md)
