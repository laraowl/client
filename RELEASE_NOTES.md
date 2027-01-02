# LaraOwl PHP SDK v1.4.1

## LaraOwl Doctor

Run `php artisan laraowl:doctor` in the monitored Laravel application to check cached configuration, sampling and delivery mode. For automatic delivery, inspect the oldest pending record, sent and dropped counts, last HTTP status and remaining retry delay.

The SQLite sender now shares retry delays across processes, respects bounded Retry-After delays and preserves batch IDs across retries. Set `LARAOWL_INGEST_MAX_BYTES` to change the default 16 MiB encoded outbox limit. The record count limit still applies. Thanks to [S M Rishad (@rishadblack)](https://github.com/laraowl/client/pull/8) for the offline delivery proposal.

Doctor works offline by default. With `--test`, it sends an empty batch with a deliberately invalid ID. The expected HTTP 422 response confirms that the receiver accepted the project key. This check creates no monitoring event and cannot confirm processing or dashboard visibility. No Cloud or Community upgrade is required for Doctor. Older receivers may return an unrecognized response.

## Upgrade from v1.4.0

Review the Carbon compatibility notes below before updating. In the monitored Laravel application, run

```sh
composer require 'laraowl/client:^1.4.1' --with-all-dependencies
composer show laraowl/client
php artisan laraowl:doctor
php artisan laraowl:doctor --test --report > doctor.json
```

If you published the configuration, merge `ingest.max_bytes` from the package defaults. Rebuild cached configuration if you use it and restart long-running workers before checking their environment. Keep the existing outbox directory. The connection check needs PHP cURL.

Review the [Doctor guide](https://docs.laraowl.com/sdks/doctor) for suggested fixes. The JSON report omits credentials, local paths, server URLs and event payloads. If you are skipping releases, also review the earlier receiver requirements below.

---

# LaraOwl PHP SDK v1.4.0

The PHP SDK now includes Livewire and discovers public packages from local Composer metadata. It checks the Packagist notification URL and matches the installed reference and version. No registry request is made. This is a metadata signal, not proof of origin. For private mirrors or forks, set `LARAOWL_DISCOVER_PACKAGES=false` to use only built-in and explicitly approved names. Use `LARAOWL_EXCLUDE_PACKAGES` for comma-separated exact package names to omit, including built-in packages. Runtime and framework reporting are configured separately. Issue and notification thresholds are managed on the v1.5.0 receiver.

## What changed

- Laravel now reports supported login outcomes, lockouts, password resets, session invalidation, authorization denials and rate limits. Fortify and Spatie Permission events add coverage when the application dispatches them. Use the manual API for custom outcomes once per event.
- The scheduler reports PHP, Laravel, selected extensions and allowed production Composer packages. It distinguishes direct and transitive dependencies and skips development packages. Installed versions take priority. Lock-file fallback is informational.
- The security audit no longer sends the complete Composer dependency list. Queued events receive privacy filtering before delivery. Signed URL parameters, verification codes, card security codes and ingestion keys receive additional masking. ID hashing also covers IDs starting with `guest_`.
- HTTP queue delivery has additional compatibility tests across Guzzle versions.

You can control user ID, name, email, IP and security event collection separately. Optional response-header checks report exposure of the configured ingestion key without copying the matching header. Never put credentials, payment data or verification codes in custom events.

## Upgrade from v1.3.0

**Update the receiver first.** Use Community v1.5.0 or later with migrations applied, or confirm Cloud accepts both `security-event` and `inventory_v1`. Older receivers can reject mixed batches or treat inventory as a regular custom event. If the receiver must stay on an older version, set both flags in the monitored service before updating.

```dotenv
LARAOWL_CAPTURE_SECURITY_EVENTS=false
LARAOWL_DEPENDENCY_MONITORING=false
```

Requires PHP 8.2+, zlib and Laravel 10–13. Review the Carbon warning below before changing your lock file.

```sh
composer require 'laraowl/client:^1.4' --with-all-dependencies
composer show laraowl/client
composer show nesbot/carbon
composer audit --no-dev
php artisan schedule:list
```

Review the dependency changes and commit the tested Composer lock file in your application. If you published `config/laraowl.php`, merge the new `inventory` and `privacy` keys from `vendor/laraowl/client/config/laraowl.php` before rebuilding cached configuration. The installer overwrites published configuration. Restart long-running workers and the scheduler. Check for `laraowl:dependencies` and keep Laravel's scheduler running.

Where your application supports Carbon 3, require `nesbot/carbon:^3.17` and repeat the audit. Do not force Carbon 3 into a Laravel 10 application.

> **Carbon 2 security warning** — Laravel 10 requires Carbon 2, which is affected by [GHSA-5cvh-686p-h46c](https://github.com/CarbonPHP/carbon/security/advisories/GHSA-5cvh-686p-h46c) and [GHSA-3hfg-7jjg-93f8](https://github.com/CarbonPHP/carbon/security/advisories/GHSA-3hfg-7jjg-93f8). Long inputs to `Carbon::translateTimeString()` or `CarbonInterval::createFromFormat()` can cause excessive CPU use. This SDK retains Carbon 2 compatibility without fixing those issues. Avoid passing untrusted input to these methods. Upgrade to a compatible Laravel release and require `nesbot/carbon:^3.17` in your application, then run `composer audit --no-dev`. The SDK requires at least 3.17.0 when using Carbon 3.

## Verify the rollout

1. Review capture settings before enabling either feature. Security events and dependency monitoring default to enabled. Use `LARAOWL_CAPTURE_RUNTIME_VERSIONS=false` or `LARAOWL_CAPTURE_DEPENDENCIES=false` to narrow the inventory. `LARAOWL_INSTANCE_ID` is optional.
2. Deploy one instance and verify a normal request and its trace in LaraOwl. Once the receiver supports both features, remove any temporary disable flags and reload the configuration.
3. After the hourly inventory runs, check **Insights → Dependencies** for the correct service, environment, instance and versions. Check that excluded fields stay absent. An ordinary login can be recorded without opening an issue.
4. To roll back, disable the new reports before downgrading the receiver. Restore the previous application build and its locked dependencies, restart long-running processes and verify request delivery.
