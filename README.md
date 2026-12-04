<p align="center">
  <img src="art/banner.svg" alt="Logward: secure, high volume logging for Laravel" width="100%">
</p>

<p align="center">
  <a href="https://github.com/farjadtahir/logward/actions/workflows/ci.yml"><img src="https://github.com/farjadtahir/logward/actions/workflows/ci.yml/badge.svg" alt="Tests"></a>
  <a href="https://packagist.org/packages/farjadtahir/logward"><img src="https://img.shields.io/packagist/v/farjadtahir/logward" alt="Latest version"></a>
  <a href="https://packagist.org/packages/farjadtahir/logward"><img src="https://img.shields.io/packagist/dependency-v/farjadtahir/logward/php" alt="PHP version"></a>
  <a href="https://packagist.org/packages/farjadtahir/logward"><img src="https://img.shields.io/packagist/dt/farjadtahir/logward" alt="Downloads"></a>
  <a href="LICENSE"><img src="https://img.shields.io/packagist/l/farjadtahir/logward" alt="MIT license"></a>
</p>

<p align="center">
  <b>Redact personal data, encrypt logs at rest, and ship them to Datadog, CloudWatch, Azure Monitor, Elasticsearch, Splunk, Loki or any HTTP endpoint, without slowing your app down.</b>
</p>

> **Status:** version 1.3.0. Every feature is covered by automated tests and stress runs. Elasticsearch and Loki are also verified against real servers ([how](docs/live-testing.md#loki-and-elasticsearch-on-your-machine)). Azure Monitor, CloudWatch, Datadog, OpenSearch and Splunk follow each service's documented API but have not yet been verified against the live services. If you use one, please share how it went in a [live test report](https://github.com/farjadtahir/logward/issues/new?template=live_test_report.yml).

## Contents

* [Why Logward](#why-logward)
* [Quick start](#quick-start)
* [Examples](#examples)
* [Destinations](#destinations)
* [PII redaction](#pii-redaction)
* [Encryption and tamper evidence](#encryption-and-tamper-evidence)
* [Delivery and reliability](#delivery-and-reliability)
* [Request correlation](#request-correlation)
* [Detail profiles and volume controls](#detail-profiles-and-volume-controls)
* [Testing your app](#testing-your-app)
* [Artisan commands](#artisan-commands)
* [How it works](#how-it-works)
* [Documentation](#documentation)
* [Roadmap](#roadmap) · [Support](#support) · [Contributing](#contributing-and-security) · [License](#license)

## Why Logward

| You need | Logward gives you |
| --- | --- |
| No personal data in your logs | Emails, card numbers, tokens, passwords and your own identifiers are redacted before any destination sees them |
| Logs nobody can read or alter on disk | AES 256 GCM encryption per line, plus a keyed hash chain that detects edited, deleted or reordered lines |
| Logs in the service your team uses | Azure Monitor, Amazon CloudWatch, Datadog, Elasticsearch, OpenSearch, Splunk, Grafana Loki, any HTTP endpoint, or several at once |
| No slowdown under load | Batching, one format pass per record, and spool or queue delivery that keeps the network out of requests |
| No lost logs when a service is down | Retries, a circuit breaker, fallback files, automatic replay, and a health check for your monitoring |
| One thread through a request | A request id, route, user hash and trace ids on every line, carried into queued jobs |
| Proof in your tests | `Logward::fake()` with assertions such as `assertNeverSent('jane@example.com')` |

Logward never throws at the code that called `Log::info()`: if something fails inside it, your request carries on.

## Quick start

**Requirements:** PHP 8.2 or newer (8.3 or newer for Laravel 13), Laravel 12 or 13.

**1. Install and publish the config.**

```bash
composer require farjadtahir/logward
php artisan vendor:publish --tag=logward-config
```

**2. Add a channel** to `config/logging.php`:

```php
'channels' => [
    'secure' => [
        'driver' => 'logward',
        'channel' => 'production', // a key under "channels" in config/logward.php
        'level' => env('LOG_LEVEL', 'debug'),
    ],

    // Optional: make it part of your stack
    'stack' => [
        'driver' => 'stack',
        'channels' => ['secure'],
    ],
],
```

**3. Log as usual.**

```php
Log::channel('secure')->info('User jane@example.com signed in', [
    'user_id' => 42,
    'password' => 'hunter2',
]);
```

The record is written to `storage/logs/logward.log` as one JSON line, already redacted:

```json
{"timestamp":"2026-12-04T10:15:30.123+00:00","level":"info","channel":"production","message":"User [REDACTED] signed in","context":{"user_id":42,"password":"[REDACTED]"},"extra":{"app":"Shop","env":"production","host":"web1"}}
```

That is all it takes. Everything else is configured in `config/logward.php`, which explains each option, and Logward checks the whole file when a channel starts: a typo in a key stops the channel with a message that suggests the right key.

## Examples

Short recipes for common jobs. Each one is complete; combine them as you need.

### Send logs to Datadog, with personal data removed

```dotenv
LOGWARD_DATADOG_API_KEY=your-api-key
LOGWARD_DATADOG_SITE=datadoghq.eu
LOGWARD_DATADOG_SERVICE=shop
```

```php
// config/logward.php
'channels' => [
    'production' => [
        'destinations' => ['local', 'datadog'], // a local copy and Datadog
        // ...
    ],
],
```

Redaction is on by default, so Datadog only ever receives the redacted record. Check the connection with `php artisan logward:test`.

### Keep an encrypted, tamper evident local copy

```bash
php artisan logward:key --type=encryption
php artisan logward:key --type=integrity
```

```dotenv
LOGWARD_ENCRYPTION_KEY=base64:...
LOGWARD_INTEGRITY_KEY=base64:...
LOGWARD_FILE_ENCRYPT=true
LOGWARD_FILE_HASH_CHAIN=true
```

Read it back, or prove nobody changed it:

```bash
php artisan logward:decrypt storage/logs/logward-2026-12-04.log
php artisan logward:verify storage/logs/logward-2026-12-0*.log
```

### Keep the network out of your requests

```dotenv
LOGWARD_DELIVERY=spool
```

```php
// routes/console.php
Schedule::command('logward:ship --max-time=55')->everyMinute()->withoutOverlapping();
```

Requests now only append to a local spool file (about half a microsecond per record in a local test), and `logward:ship` sends the batches. Nothing is deleted until it is delivered.

### Follow one request through every log line and job

```dotenv
LOGWARD_CORRELATION=true
```

Every record of the request, and of the jobs it dispatches, now carries the same fields:

```json
"extra": {"request_id": "01938c2a-7f5e-7d41-9b3a-5c2e8f1a0b6d", "route": "orders.store", "user_hash": "3f9a1c0e7b2d4a6f"}
```

The id is also returned in the `X-Request-Id` response header, so a customer reporting an error can quote it.

### Hide your own identifiers

```php
// config/logward.php
'pii' => [
    'mode' => 'hash', // a keyed hash instead of [REDACTED], so one customer's records still group together
    'keys' => [
        // ...the keys shipped in the config file, plus:
        'national_id',
    ],
    'custom_patterns' => [
        'order_reference' => '/\bORD\d{8}\b/',
    ],
],
```

### Log less on a busy path

```php
// config/logward.php
'channels' => [
    'checkout' => [
        'profile' => 'minimal',                          // short messages, no context, no traces
        'destinations' => ['datadog'],
        'sampling' => ['debug' => 0.05, 'info' => 0.25], // keep 5% of debug and 25% of info
        'rate_limit' => 500,                             // at most 500 records per second
    ],
],
```

```php
// config/logging.php
'checkout' => ['driver' => 'logward', 'channel' => 'checkout'],
```

### Prove in a test that no email leaves the app

```php
use Illuminate\Support\Facades\Log;
use Logward\Facades\Logward;

it('never sends the customer email', function () {
    Logward::fake();

    Log::channel('secure')->info('Order placed by jane@example.com');

    Logward::assertLogged('Order placed by [REDACTED]');
    Logward::assertNeverSent('jane@example.com');
});
```

## Destinations

| Driver | Service | Authentication | Setup |
| --- | --- | --- | --- |
| `file` | Local JSON Lines file, with daily rotation and retention | | [Config](docs/configuration.md#file) |
| `azure_monitor` | Azure Monitor Logs (Logs Ingestion API) | Client secret or managed identity | [Guide](docs/destinations.md#azure-monitor-logs) |
| `cloudwatch` | Amazon CloudWatch Logs | Access keys, or roles through the AWS SDK | [Guide](docs/destinations.md#amazon-cloudwatch-logs) |
| `datadog` | Datadog HTTP logs intake | API key | [Guide](docs/destinations.md#datadog) |
| `elasticsearch`, `opensearch` | Elasticsearch or OpenSearch bulk API | API key or basic auth | [Guide](docs/destinations.md#elasticsearch-and-opensearch) |
| `splunk` | Splunk HTTP Event Collector | HEC token | [Guide](docs/destinations.md#splunk) |
| `loki` | Grafana Loki, self hosted or Grafana Cloud | Basic auth, bearer token, tenant header | [Guide](docs/destinations.md#grafana-loki) |
| `http` | Any HTTP endpoint (NDJSON or JSON) | Optional HMAC request signing | [Guide](docs/destinations.md#any-http-endpoint) |

A channel can send to several destinations at once. Each has its own buffer, retries and circuit breaker, so one slow service never holds up the others. You can also [write your own destination](docs/destinations.md#writing-your-own-destination) in a few lines.

## PII redaction

Redaction runs inside your app, before any destination sees a record. It looks in three places:

* **Keys** such as `password`, `token` or `email`, at any depth. Case and separators are ignored, so `creditCard` matches `credit_card`.
* **Patterns** in any text, including the message: emails, card numbers (Luhn checked), JWTs and bearer tokens by default, plus IPv4 addresses and US SSNs if you turn them on.
* **Your own patterns**, through `custom_patterns`.

| Mode | A sensitive value becomes | Use it when |
| --- | --- | --- |
| `mask` (default) | `[REDACTED]` | You never need the value |
| `hash` | A keyed hash, the same for the same value | You need to group records about one user |
| `remove` | Nothing: the key is dropped (text matches are masked) | You want the smallest records |

Turn it off for one channel with `'pii' => false`, or for everything with `LOGWARD_PII_ENABLED=false`. Keys under `allow` are never redacted. See [configuration.md](docs/configuration.md#pii) for every option.

## Encryption and tamper evidence

Both are switched on per destination, so you can encrypt the local file while still sending readable logs to Datadog.

* **Encryption:** every line on its own, with AES 256 GCM, key ids and rotation. Without the key nothing is readable; if a destination asks for encryption and no key is set, the channel refuses to start rather than writing plain text.
* **Tamper evidence:** a keyed hash chain across lines. `logward:verify` reports edited, deleted, reordered or inserted lines, and exits non zero so it can run on a schedule.
* **Files Logward keeps:** spool files and fallback files can be encrypted too, with `LOGWARD_SPOOL_ENCRYPT` and `LOGWARD_FALLBACK_ENCRYPT`.

Keys are separate from `APP_KEY`, so rotating `APP_KEY` never makes old logs unreadable. The [security guide](docs/security.md) covers keys, rotation and verification.

## Delivery and reliability

| Mode | How batches are sent | Use it when |
| --- | --- | --- |
| `direct` (default) | By the PHP process, at the end of the request or job, or when a buffer fills | You want no extra moving parts |
| `queue` | As queued jobs, by your queue workers | You already run queue workers |
| `spool` | From a local spool file, by `logward:ship` | Requests must never touch the network |

Whatever the mode:

* Failed requests are retried with growing, randomised waits, and `Retry-After` is honoured.
* After repeated failures a destination is paused for a short time (a circuit breaker shared by all workers), so an outage costs no time per request.
* When part of a batch is delivered, only the rest is kept, so nothing is sent twice.
* Anything that could not be delivered goes to a fallback file. `logward:replay` sends it again, and `LOGWARD_REPLAY_SCHEDULE=true` does that every few minutes on its own.
* Destination URLs must use HTTPS (plain HTTP only for localhost, or where a destination opts in with `allow_http`), are checked when the channel starts, and can be limited to an allow list with `LOGWARD_ALLOWED_HOSTS`.

The [delivery guide](docs/delivery.md) covers spool, queue, retries, fallback files and every failure case.

## Request correlation

Turn it on with `LOGWARD_CORRELATION=true`. Each request then adds these fields to the `extra` of its records, and Laravel carries them into the queued jobs it dispatches:

| Field | Value |
| --- | --- |
| `request_id` | The incoming `X-Request-Id` header if it is valid, otherwise a new UUID (version 7, so ids sort by time) |
| `route` | The route name, or the method and URI pattern such as `GET orders/{order}` |
| `user_hash` | A keyed hash of the signed in user's id (HMAC SHA 256 with `APP_KEY`, first 16 hex characters) |
| `trace_id`, `span_id` | The active OpenTelemetry span, when the OpenTelemetry API is installed |
| `trace_id`, `parent_span_id` | Otherwise, from a W3C `traceparent` header sent by a proxy or another service |

The request id is also sent back in the `X-Request-Id` response header. Datadog records get `dd.trace_id` and `dd.span_id`, so Datadog links them to their traces, and the [Azure guide](docs/destinations.md#azure-monitor-logs) shows how to join logs with Application Insights.

<details>
<summary>How it works, and the details</summary>

A global middleware, added only when correlation is on, puts the fields in [Laravel's Context](https://laravel.com/docs/context). Laravel adds Context to every log record, on every channel, and passes it to queued jobs, so a job's logs carry the request id of the request that dispatched it. A request id your app puts in Context first is kept.

* Incoming request ids are accepted only if they are 1 to 128 letters, digits, `.`, `_`, `:` or `-`; anything else is replaced. Set `LOGWARD_TRUST_REQUEST_ID=false` to always generate one, and `LOGWARD_REQUEST_ID_HEADER` to use another header.
* The user is recorded once a guard has loaded them. Logging never triggers an authentication query. Guards that fire Laravel's `Authenticated` event (the session guard) are picked up at once; request guards such as Sanctum's are picked up at the next log call after authentication.
* `LOGWARD_CORRELATION_USER=id` records the plain id as `user_id` instead, and `false` leaves users out. Changing `APP_KEY` changes every user hash.
* The `minimal` profile, which drops `extra`, still keeps these fields.
* PII redaction leaves `trace_id`, `span_id`, `parent_span_id` and `user_hash` alone when they hold plain hex ids, so a run of digits in an id is never masked as a card number.

</details>

## Detail profiles and volume controls

**Profiles** decide how much of each record is kept, without touching your code:

| Profile | Context | Extra | Stack traces | Message cap |
| --- | --- | --- | --- | --- |
| `minimal` | No | No (correlation fields are kept) | No | 1 KB |
| `standard` (default) | Yes | Yes | 15 frames | 8 KB |
| `full` | Yes | Yes | 50 frames | None |

Add your own under `profiles`, and pick one per channel with `profile` (or `LOGWARD_PROFILE`).

**Volume controls** protect you from log floods. They run before any processing, so a dropped record costs almost nothing:

```php
'channels' => [
    'production' => [
        'sampling' => ['debug' => 0.1, 'info' => 0.5],  // keep 10% of debug and half of info
        'dedupe' => true,                               // fold repeats into "repeated N more time(s)"
        'rate_limit' => 1000,                           // at most 1000 records per second
        'rate_limit_scope' => 'shared',                 // count across all workers (default: 'process')
    ],
],
```

Levels not listed under `sampling` are always kept, and folded repeats and records dropped by the rate limit are reported in summary records, so you always know something was left out.

<details>
<summary>How the shared rate limit works</summary>

The rate limit counts per PHP process by default. With `rate_limit_scope` set to `shared` (or `LOGWARD_RATE_LIMIT_SCOPE=shared`), every worker counts against one total in your cache store. Workers reserve a tenth of the limit at a time, so this costs one cache call per block, not per record; the shared total can fall slightly short of the limit but never goes above it. If the cache is unavailable, each process falls back to its own count. Sampling needs no sharing: a random 10% sample is 10% whatever the number of processes.

</details>

## Testing your app

`Logward::fake()` replaces every destination with an in memory recorder for the rest of the test. Correlation, profiles, redaction and sampling still run, so you check exactly what would have been sent (see the [example](#prove-in-a-test-that-no-email-leaves-the-app) above).

| Method | Checks |
| --- | --- |
| `assertLogged($match, $destination = null)` | At least one record matches |
| `assertLoggedTimes($match, $times, $destination = null)` | Exactly that many records match |
| `assertNotLogged($match, $destination = null)` | No record matches |
| `assertNothingLogged($destination = null)` | Nothing was sent |
| `assertNeverSent($text)` | The text appears in no line sent anywhere, including context and extra |
| `records($destination = null)` | Returns the sent records as arrays |
| `lines($destination = null)` | Returns the sent lines exactly as a destination would receive them |

`$match` is a message, compared exactly, or a closure that receives each record as an array:

```php
Logward::assertLogged(fn (array $record) => $record['level'] === 'error'
    && $record['context']['order_id'] === 1042, 'datadog');
```

`$destination` is a destination name such as `datadog`, or a channel and name such as `production/datadog`; leave it out to check every destination. A record sent to two destinations counts once for each.

<details>
<summary>Details</summary>

* Channels Laravel built before the call are rebuilt, so the fake catches everything logged after `Logward::fake()`. Records buffered before it still go to the real destinations.
* The fake records plain lines: queue and spool delivery, encryption and the hash chain are skipped.
* Buffers are flushed before every assertion, so there is nothing to flush by hand.

</details>

## Artisan commands

| Command | What it does |
| --- | --- |
| `logward:test [channel]` | Sends one test record straight to every destination and reports each result |
| `logward:status` | Shows each channel's settings, spool backlog, refused batches and fallback files |
| `logward:health` | Exits with 1 when a destination is paused, the spool is behind, or the config is broken, for monitoring (`--json`, `--fail-on-fallback`) |
| `logward:ship` | Sends spooled batches (`--once`, `--max-time`, `--sleep`, `--channel`) |
| `logward:replay {destination}` | Resends a fallback file (`--channel`, `--all`, `--file`, `--dry-run`, `--delete-after`) |
| `logward:key` | Creates an encryption or integrity key |
| `logward:decrypt {path}` | Decrypts an encrypted log, spool or fallback file |
| `logward:verify {paths}` | Checks the hash chain of log files |

`php artisan about` also lists each Logward channel.

### Monitoring

`logward:health` only reads state and sends nothing, so it is safe to run every minute from cron, an uptime monitor or a deploy check:

```bash
php artisan logward:health --max-spool-age=300
```

It fails (exit code 1) when a channel's config is broken, when a destination is paused by its circuit breaker, or when the spool is too far behind (`--max-spool-age` seconds for the oldest batch, `--max-spool-batches` in total). Fallback files and refused batches are warnings, or failures with `--fail-on-fallback`. `--json` prints the result for tools to read:

```json
{
    "status": "fail",
    "checks": [
        {
            "status": "fail",
            "channel": "production",
            "destination": "datadog",
            "check": "circuit",
            "detail": "paused after repeated failures; next try in 24s"
        }
    ]
}
```

## How it works

```
Log::info()
  → level check (records below the level stop here)
  → context fields → correlation → your processors → detail profile → PII redaction
  → JSON Lines formatter (once per record)
  → gate: sampling, deduplication, rate limit (if enabled)
  → per destination: encryption, then hash chain (if enabled)
  → one buffer per destination (flushed by size, bytes, time, or end of request or job)
  → destination, or the fallback file if it fails
```

Buffers are flushed when a request or Artisan command ends, after each queued job, and after each Octane request, task or tick. Config is compiled once per channel, so the per record path does no config lookups. In a local benchmark a full log call took about 7 microseconds, or about 17 with redaction on.

To add your own processor, list any invokable class that takes and returns a `Monolog\LogRecord`. Processors run before profile trimming and redaction, so anything they add is still cleaned:

```php
'processors' => [App\Logging\AddTenantId::class],
```

## Documentation

| Guide | Covers |
| --- | --- |
| [Configuration reference](docs/configuration.md) | Every key, its type, default and environment variable |
| [Destinations](docs/destinations.md) | Setup for Azure Monitor, CloudWatch, Datadog, Elasticsearch, OpenSearch, Splunk, Loki and HTTP, and custom drivers |
| [Encryption and tamper evidence](docs/security.md) | Keys, rotation, decrypting and verifying |
| [Delivery and reliability](docs/delivery.md) | Spool, queue, retries, network safety, fallback files and error handling |
| [Known limits](docs/limits.md) | What Logward does not do, or does only partly |
| [Live testing](docs/live-testing.md) | How to check a destination against the real service |
| [Changelog](CHANGELOG.md) | What changed in each release |

## Developing Logward

```bash
composer install
composer check   # Pint, Larastan and Pest
composer bench   # PHPBench benchmarks
```

On every pull request, CI benchmarks the base branch and the pull request on the same machine and fails if anything gets more than 25% slower.

## Roadmap

* **1.0** (released): redaction, profiles, encryption, tamper evidence, Azure Monitor, Datadog, HTTP, queue and spool delivery, fallback replay, volume controls
* **1.1** (released): spool encryption, shared rate limit, scheduled replay, request correlation, `Logward::fake()`
* **1.2** (released): Elasticsearch and OpenSearch, Grafana Loki, Datadog trace links, encrypted fallback files
* **1.3** (released): Splunk HTTP Event Collector, Amazon CloudWatch Logs, `logward:health`, and a `ca_file` option for servers with a private certificate authority
* **Ideas:** a Laravel Pulse card for delivery status; tell us what you need in an issue

Live verification of the cloud destinations continues through user reports.

## Support

Logward is free and open source. If it saves you time, you can support its development on Ko-fi:

[![ko-fi](https://ko-fi.com/img/githubbutton_sm.svg)](https://ko-fi.com/B5Y52BKCTP)

## Contributing and security

See [CONTRIBUTING.md](CONTRIBUTING.md). Please report vulnerabilities privately as described in [SECURITY.md](SECURITY.md).

## License

MIT. See [LICENSE](LICENSE).
