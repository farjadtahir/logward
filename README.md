# Logward

A secure, high volume log driver for Laravel. Logward redacts personal data before it leaves your app, lets you choose how much detail each channel keeps, and sends logs to the destinations you configure.

> **Status:** Phases 1 to 3 (core pipeline, encryption and tamper evidence, cloud destinations). Queue mode and spool and ship are coming in Phase 4.

## Features in this release

* **PII redaction you can switch on or off** per channel, with three modes: mask, keyed hash (so records about one user still correlate) or remove.
* **Key based and pattern based detection**: sensitive keys such as `password` or `email` at any depth, plus built in patterns for emails, card numbers (Luhn checked), IPv4 addresses, JWTs, bearer tokens and US SSNs. You can add your own patterns.
* **Detail profiles** (`minimal`, `standard`, `full`, or your own) that control context, extra fields, stack traces and message length without touching call sites.
* **JSON Lines output** ready for log shippers. Newlines inside messages are escaped, so user input cannot forge log lines.
* **Local file destination** with daily rotation, retention, file permissions and locking.
* **Encrypted logs**: each line encrypted on its own with AES 256 GCM, with key ids and rotation.
* **Tamper evidence**: a keyed hash chain that detects edited, deleted, reordered or inserted lines.
* **Artisan tools**: `logward:key`, `logward:decrypt` and `logward:verify`.
* **Azure Monitor Logs** through the current Logs Ingestion API, with client secret or managed identity.
* **Datadog** through the HTTP logs intake, with reserved attributes filled in.
* **Any HTTP endpoint**, with optional HMAC request signing.
* **Resilient delivery**: retries with backoff and jitter, Retry-After support, a circuit breaker shared across workers, automatic splitting of oversized batches, and partial failure tracking so nothing is lost or sent twice.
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

## Encrypted and tamper evident logs

Both are switched on per destination, so you can encrypt the local file while still sending readable logs elsewhere.

1. Create the keys:

   ```bash
   php artisan logward:key --type=encryption
   php artisan logward:key --type=integrity
   ```

2. Put them in `.env` (or your secret store):

   ```dotenv
   LOGWARD_ENCRYPTION_KEY=base64:...
   LOGWARD_INTEGRITY_KEY=base64:...
   LOGWARD_FILE_ENCRYPT=true
   LOGWARD_FILE_HASH_CHAIN=true
   ```

Encryption and integrity use separate keys, and neither falls back to `APP_KEY`, so rotating `APP_KEY` never makes old logs unreadable. If a destination asks for encryption and no key is set, the channel refuses to start rather than writing plain text.

### Reading encrypted logs

```bash
php artisan logward:decrypt storage/logs/logward-2026-12-04.log
php artisan logward:decrypt storage/logs/logward-2026-12-04.log --output=/tmp/plain.log
```

The file is streamed, so size does not matter. `--output` never overwrites an existing file and creates the new one readable by its owner only.

### Checking for tampering

```bash
php artisan logward:verify storage/logs/logward-2026-12-0*.log storage/logs/logward-fallback.log
```

The command exits with a non zero status if anything is wrong, so it can run on a schedule. It reports edited lines, lines missing from the middle of the log, lines out of order, lines signed with an unknown key, and lines with no chain fields (use `--allow-unchained` if older, unchained lines are expected).

Each PHP worker keeps its own chain (identified by a random stream id), because many workers append to one file at the same time. Verification does not need the encryption key.

### Rotating keys

Give the new key a new id and keep the old key as a previous key:

```dotenv
LOGWARD_ENCRYPTION_KEY_ID=k2
LOGWARD_ENCRYPTION_KEY=base64:NEW...
LOGWARD_ENCRYPTION_PREVIOUS_KEYS=k1:base64:OLD...
```

New lines use `k2`. Lines written with `k1` stay readable for as long as `k1` is listed. The integrity key rotates the same way with the `LOGWARD_INTEGRITY_*` variables.

### What a line looks like

```json
{"_enc":{"v":1,"kid":"k1","iv":"...","ct":"...","tag":"..."},"_chain":{"kid":"i1","sid":"9f2c41d07a3be815","seq":41,"prev":"...","mac":"..."}}
```

Encryption and the chain add roughly 300 bytes per line, so a typical 200 byte record becomes about 500 bytes on disk. In a local benchmark the two together cost about 5 microseconds per record.

## Sending logs to the cloud

Add the destination to a channel in `config/logward.php`:

```php
'channels' => [
    'production' => [
        'destinations' => ['local', 'azure'],   // or 'datadog', 'http'
        // ...
    ],
],
```

A channel can send to several destinations at once. Each has its own buffer, retries and circuit breaker, so one slow service never holds up the others.

### Azure Monitor Logs

Logward uses the [Logs Ingestion API](https://learn.microsoft.com/azure/azure-monitor/logs/logs-ingestion-api-overview), not the retired HTTP Data Collector API.

1. Create a custom table, for example `LogwardLogs_CL`, with the columns `TimeGenerated` (datetime), `Level` (string), `Channel` (string), `Message` (string), `Context` (dynamic) and `Extra` (dynamic).
2. Create a Data Collection Rule whose stream matches Logward's records and maps them to the table:

   ```json
   {
     "location": "westeurope",
     "kind": "Direct",
     "properties": {
       "streamDeclarations": {
         "Custom-LogwardLogs": {
           "columns": [
             { "name": "timestamp", "type": "datetime" },
             { "name": "level", "type": "string" },
             { "name": "channel", "type": "string" },
             { "name": "message", "type": "string" },
             { "name": "context", "type": "dynamic" },
             { "name": "extra", "type": "dynamic" }
           ]
         }
       },
       "destinations": {
         "logAnalytics": [
           { "workspaceResourceId": "/subscriptions/.../workspaces/your-workspace", "name": "workspace" }
         ]
       },
       "dataFlows": [
         {
           "streams": ["Custom-LogwardLogs"],
           "destinations": ["workspace"],
           "transformKql": "source | project TimeGenerated = timestamp, Level = level, Channel = channel, Message = message, Context = context, Extra = extra",
           "outputStream": "Custom-LogwardLogs_CL"
         }
       ]
     }
   }
   ```

3. Give the app's identity the **Monitoring Metrics Publisher** role on the DCR.
4. Configure Logward with the DCR's logs ingestion endpoint (or a DCE) and its immutable id:

   ```dotenv
   LOGWARD_AZURE_ENDPOINT=https://your-dcr-xxxx.westeurope-1.ingest.monitor.azure.com
   LOGWARD_AZURE_RULE_ID=dcr-00000000000000000000000000000000
   LOGWARD_AZURE_STREAM=Custom-LogwardLogs

   # Either a service principal...
   LOGWARD_AZURE_AUTH=client_secret
   LOGWARD_AZURE_TENANT_ID=...
   LOGWARD_AZURE_CLIENT_ID=...
   LOGWARD_AZURE_CLIENT_SECRET=...

   # ...or a managed identity (App Service, Functions, Container Apps, VMs, AKS)
   LOGWARD_AZURE_AUTH=managed_identity
   LOGWARD_AZURE_CLIENT_ID=...   # only for a user assigned identity
   ```

Tokens are cached in your cache store and shared by all workers, and renewed five minutes before they expire. For Azure Government or Azure operated by 21Vianet, set `LOGWARD_AZURE_AUTHORITY_HOST` and `LOGWARD_AZURE_AUDIENCE` for that cloud.

Azure limits each call to 1 MB and each DCR to 12,000 requests and 2 GB per minute. Logward keeps every call under 1 MB and gzips it, and backs off when Azure asks it to.

### Datadog

```dotenv
LOGWARD_DATADOG_API_KEY=...
LOGWARD_DATADOG_SITE=datadoghq.eu        # datadoghq.com, us3.datadoghq.com, us5.datadoghq.com, ap1.datadoghq.com...
LOGWARD_DATADOG_SERVICE=shop
LOGWARD_DATADOG_TAGS=env:production,team:payments
```

Records arrive with `ddsource`, `service`, `hostname` and `ddtags` set. Datadog reads Logward's `level` as the log status and `timestamp` as the log date by default, so no pipeline setup is needed. Requests stay within Datadog's limits of 5 MB and 1,000 logs, and are gzipped.

### Any HTTP endpoint

```dotenv
LOGWARD_HTTP_URL=https://collector.example.com/logs
LOGWARD_HTTP_FORMAT=ndjson               # or json for a JSON array
LOGWARD_HTTP_SIGNING_SECRET=...          # optional
```

With a signing secret, each request carries `X-Logward-Timestamp` and `X-Logward-Signature: sha256=...`, an HMAC of `"{timestamp}.{body}"` over the exact bytes sent. To check it on the receiving side:

```php
$expected = 'sha256='.hash_hmac('sha256', $timestamp.'.'.$rawBody, $secret);

$valid = hash_equals($expected, $signature) && abs(time() - (int) $timestamp) < 300;
```

### Delivery, retries and failures

* Failed requests are retried up to 3 times with growing, randomised waits (200 ms base, 2 s cap). Network errors, 408, 425, 429 and 5xx are retried; other 4xx are not, because sending the same request again cannot fix them.
* A `Retry-After` header is honoured. If it asks for a longer wait than the cap, Logward stops retrying and pauses that destination for the requested time.
* After 5 failed batches in a row a destination is paused for 30 seconds (the circuit breaker). While paused, batches go straight to the fallback file with no network call. One failure after the pause starts it again.
* A 413 splits the batch in half and sends each half.
* When part of a batch was delivered, only the undelivered lines go to the fallback file, so nothing is sent twice.
* All of these are adjustable per destination with `timeout`, `connect_timeout`, `retry` and `circuit`.

Azure tokens and the circuit breaker state live in your default cache store, so every PHP worker shares them. Set `LOGWARD_STATE_STORE` to use another store, or `memory` to keep them in each process.

### Network safety

* Destination URLs must use HTTPS (plain HTTP is accepted only for localhost), may not contain credentials, and are checked when the channel starts.
* Certificates are always verified, TLS 1.2 is the minimum, and redirects are never followed.
* `LOGWARD_ALLOWED_HOSTS` restricts where logs may go, for example `*.ingest.monitor.azure.com,http-intake.logs.datadoghq.eu`. A channel pointing anywhere else refuses to start.
* API keys, client secrets, signing secrets and tokens are hidden from `var_dump` and `print_r` output.

## How it works

```
Log::info()
  → level check (records below the level stop here)
  → context fields → your processors → detail profile → PII redaction
  → JSON Lines formatter (once per record)
  → per destination: encryption, then hash chain (if enabled)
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
| Encryption fails | That record is dropped and reported; it is never written in plain text |
| A destination with encryption fails | The fallback file receives the encrypted lines, not plain text |
| A network destination is down | Retries, then the fallback file; repeated failures pause the destination |
| Part of a batch fails | Only the undelivered lines go to the fallback file |
| Unknown `LOGWARD_STATE_STORE` | `ConfigurationException` when the channel is built |

## Known limits

* Values are scanned only if they are strings, arrays or objects. Numbers are not pattern checked, so put numeric identifiers under a sensitive key if they must be hidden.
* Objects that are not `Stringable`, `JsonSerializable`, enums, dates or exceptions are logged as `[object ClassName]` when PII is on, so their properties never leak.
* Pattern detection reduces risk; it does not guarantee that no personal data reaches your logs. Review what you log.
* The hash chain cannot detect removal of the most recent lines of a stream, or of a whole stream. Ship logs off the host promptly if that matters to you.
* A batch that goes to the fallback file leaves a gap in the main file's chain. Include the fallback file when you verify.
* Each encryption key is safe for about four billion lines. Rotate well before that.
* Lost encryption keys mean unreadable logs. Back them up.
* Network sends happen in the PHP process: at the end of each request (after the response is sent under PHP-FPM), after each queued job, and whenever a buffer fills. A buffer that fills mid request adds the send time to that request. Phase 4's spool and ship mode will move all network work to a separate worker.
* Azure Monitor and Datadog accept a request before indexing it. A successful response means accepted, not yet searchable.
* Records in the fallback file are not resent automatically yet. Phase 4 adds a replay command.

## Testing

```bash
composer install
composer check   # Pint, Larastan and Pest
```

## Roadmap

1. **Core** (done): pipeline, redaction, profiles, local file destination
2. **Security** (done): encrypted files (AES 256 GCM), key rotation, hash chain tamper evidence
3. **Cloud destinations** (done): Azure Monitor Logs Ingestion API, Datadog, signed HTTP, retries and circuit breaker
4. **Reliability**: queue mode, spool and ship, fallback replay and more Artisan tools
5. **Version 1.0**

## Contributing and security

See [CONTRIBUTING.md](CONTRIBUTING.md). Please report vulnerabilities privately as described in [SECURITY.md](SECURITY.md).

## License

MIT. See [LICENSE](LICENSE).
