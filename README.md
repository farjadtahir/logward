# Logward

A secure, high volume log driver for Laravel. Logward redacts personal data before it leaves your app, lets you choose how much detail each channel keeps, and sends logs to the destinations you configure.

> **Status:** Phase 1 (core pipeline and local file destination). Azure Monitor Logs, Datadog, HTTP destinations and encrypted files are coming in later phases.

## Features in this release

* **PII redaction you can switch on or off** per channel, with three modes: mask, keyed hash (so records about one user still correlate) or remove.
* **Key based and pattern based detection**: sensitive keys such as `password` or `email` at any depth, plus built in patterns for emails, card numbers (Luhn checked), IPv4 addresses, JWTs, bearer tokens and US SSNs. You can add your own patterns.
* **Detail profiles** (`minimal`, `standard`, `full`, or your own) that control context, extra fields, stack traces and message length without touching call sites.
* **JSON Lines output** ready for log shippers. Newlines inside messages are escaped, so user input cannot forge log lines.
* **Local file destination** with daily rotation, retention, file permissions and locking.
* **Built for volume**: config is compiled once, records below the channel level skip all processing, each record is formatted once, and lines are written in batches through one reused file handle.
* **Never breaks your app**: failed batches go to a fallback file, internal errors go to a rate limited `error_log` notice, and nothing is thrown at the code that called `Log::info()`.
* **Extensible**: add your own destinations and processors.

## Requirements

* PHP 8.2 or newer (8.3 or newer for Laravel 13)
* Laravel 12 or 13

## Installation

```bash
composer require farjadtahir/logward
php artisan vendor:publish --tag=logward-config
```

Add a channel to `config/logging.php`:

```php
'channels' => [
    'secure' => [
        'driver' => 'logward',
        'channel' => 'production', // a key under "channels" in config/logward.php
        'level' => env('LOG_LEVEL', 'debug'),
    ],

    // Or make it part of your stack:
    'stack' => [
        'driver' => 'stack',
        'channels' => ['secure'],
    ],
],
```

Then log as usual:

```php
Log::channel('secure')->info('User jane@example.com signed in', [
    'user_id' => 42,
    'password' => 'hunter2',
]);
```

which writes:

```json
{"timestamp":"2026-12-04T10:15:30.123+00:00","level":"info","channel":"production","message":"User [REDACTED] signed in","context":{"user_id":42,"password":"[REDACTED]"},"extra":{"app":"Shop","env":"production","host":"web1"}}
```

## Configuration

Everything lives in `config/logward.php`, and the published file explains each option. The main sections are:

| Section | What it controls |
| --- | --- |
| `profiles` | How much detail is kept: context, extra, traces, message length |
| `pii` | Redaction mode, sensitive keys, allow list, patterns, custom patterns |
| `destinations` | Named places to send logs, each with a `driver` |
| `channels` | Ties a profile, PII setting, destinations, batching and fallback together |

Useful environment variables:

| Variable | Default | Purpose |
| --- | --- | --- |
| `LOGWARD_PII_ENABLED` | `true` | Global PII switch |
| `LOGWARD_PII_MODE` | `mask` | `mask`, `hash` or `remove` |
| `LOGWARD_PII_HASH_KEY` | `APP_KEY` | Secret for hash mode |
| `LOGWARD_PROFILE` | `standard` | Profile for the default channel |
| `LOGWARD_BATCH_SIZE` | `100` | Records per batch |
| `LOGWARD_FLUSH_INTERVAL` | `2` | Seconds before a waiting batch is flushed on the next record |

### Turning PII off for one channel

```php
'channels' => [
    'debugging' => [
        'pii' => false,
        // ...
    ],
],
```

### Adding a processor

Any invokable class that takes and returns a `Monolog\LogRecord` works. Processors run before profile trimming and redaction, so anything they add is still cleaned.

```php
'processors' => [App\Logging\AddRequestId::class],
```

### Adding a destination

Register a driver in a service provider, then reference it in `destinations`:

```php
use Logward\Destinations\DestinationRegistry;

public function boot(DestinationRegistry $destinations): void
{
    $destinations->extend('kafka', fn (string $name, array $config) => new KafkaDestination($name, $config));
}
```

Your class implements `Logward\Contracts\Destination`, which has three methods: `name()`, `send(array $lines)` and `close()`. Throw `Logward\Exceptions\DestinationException` on failure and Logward will move the batch to the fallback file.

## How it works

```
Log::info()
  → level check (records below the level stop here)
  → context fields → your processors → detail profile → PII redaction
  → JSON Lines formatter (once per record)
  → one buffer per destination (flushed by size, bytes, time, or end of request/job)
  → destination, or the fallback file if it fails
```

Buffers are flushed when a request or Artisan command ends, after each queued job, and after each Octane request, task or tick.

## Error handling

| Situation | What happens |
| --- | --- |
| Invalid config | `ConfigurationException` when the channel is built; Laravel switches to its emergency logger and records why |
| Destination fails | The batch is appended unchanged to the fallback file and a notice goes to `error_log` (at most once a minute) |
| Fallback file fails | The batch is dropped and the notice says so |
| A processor throws | That record is dropped and reported; your request carries on |
| Redaction regex fails | The whole string is replaced (fail closed) |

## Known limits

* Values are scanned only if they are strings, arrays or objects. Numbers are not pattern checked, so put numeric identifiers under a sensitive key if they must be hidden.
* Objects that are not `Stringable`, `JsonSerializable`, enums, dates or exceptions are logged as `[object ClassName]` when PII is on, so their properties never leak.
* Pattern detection reduces risk; it does not guarantee that no personal data reaches your logs. Review what you log.

## Testing

```bash
composer install
composer check   # Pint, Larastan and Pest
```

## Roadmap

1. **Core** (this release): pipeline, redaction, profiles, local file destination
2. **Security**: encrypted files (AES 256 GCM), key rotation, hash chain tamper evidence
3. **Cloud destinations**: Azure Monitor Logs Ingestion API, Datadog, signed HTTP, retries and circuit breaker
4. **Reliability**: queue mode, spool and ship, Artisan tools
5. **Version 1.0**

## Contributing and security

See [CONTRIBUTING.md](CONTRIBUTING.md). Please report vulnerabilities privately as described in [SECURITY.md](SECURITY.md).

## License

MIT. See [LICENSE](LICENSE).
