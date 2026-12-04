# Logward

[![ko-fi](https://ko-fi.com/img/githubbutton_sm.svg)](https://ko-fi.com/B5Y52BKCTP)

A secure, high volume log driver for Laravel. Logward redacts personal data before it leaves your app, lets you choose how much detail each channel keeps, and sends logs to the destinations you configure.

> **Status:** Version 1.1.0. Every feature is built and covered by automated tests and stress runs. The Azure Monitor and Datadog destinations follow the documented APIs but have not yet been verified against the live services. If you use either, please share how it went in a [live test report](https://github.com/farjadtahir/logward/issues/new?template=live_test_report.yml).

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
* **Elasticsearch and OpenSearch** through the bulk API, with data stream support and per document failure tracking.
* **Grafana Loki**, self hosted or Grafana Cloud, with labels and structured metadata.
* **Any HTTP endpoint**, with optional HMAC request signing.
* **Resilient delivery**: retries with backoff and jitter, Retry-After support, a circuit breaker shared across workers, automatic splitting of oversized batches, and partial failure tracking so nothing is lost or sent twice.
* **Three delivery modes**: send directly, through a Laravel queue, or spool to disk and ship from a separate worker so requests never wait on the network.
* **Request correlation**: a request id, the route, a keyed hash of the user and OpenTelemetry trace ids on every record, carried into queued jobs.
* **Volume controls**: per level sampling, folding of repeated messages, and a rate limit against log floods, per process or shared across workers.
* **Operations tools**: `logward:ship`, `logward:replay`, `logward:test`, `logward:status`, and a section in `php artisan about`.
* **Built for volume**: config is compiled once, records below the channel level skip all processing, each record is formatted once, and lines are written in batches through one reused file handle.
* **Never breaks your app**: failed batches go to a fallback file, internal errors go to a rate limited `error_log` notice, and nothing is thrown at the code that called `Log::info()`.
* **Testing helper**: `Logward::fake()` records what would be sent, after redaction, with assertions such as `assertNeverSent('jane@example.com')`.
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

Everything lives in `config/logward.php`, and the published file explains each option. [docs/configuration.md](docs/configuration.md) lists every key with its type, default and environment variable. Logward checks the whole file when a channel starts, and an unknown key (usually a typo) stops the channel with a message that suggests the right one. The main sections are:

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
        'destinations' => ['local', 'azure'],   // or 'datadog', 'elasticsearch', 'loki', 'http'
        // ...
    ],
],
```

A channel can send to several destinations at once. Each has its own buffer, retries and circuit breaker, so one slow service never holds up the others.

### Azure Monitor Logs

> Built to Microsoft's documented API and covered by automated tests, but not yet verified against a live Azure workspace. Please [report how it goes](https://github.com/farjadtahir/logward/issues/new?template=live_test_report.yml).

Logward uses the [Logs Ingestion API](https://learn.microsoft.com/azure/azure-monitor/logs/logs-ingestion-api-overview), not the retired HTTP Data Collector API.

1. Create a custom table, for example `LogwardLogs_CL`, with the columns `TimeGenerated` (datetime), `Level` (string), `Channel` (string), `Message` (string), `Context` (dynamic), `Extra` (dynamic), `RequestId` (string), `TraceId` (string) and `SpanId` (string).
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
           "transformKql": "source | project TimeGenerated = timestamp, Level = level, Channel = channel, Message = message, Context = context, Extra = extra, RequestId = tostring(extra.request_id), TraceId = tostring(extra.trace_id), SpanId = tostring(extra.span_id)",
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

The last three columns lift the [request correlation](#request-correlation) ids out of `Extra`, so you can filter and join on them. If Application Insights uses the same workspace, `TraceId` holds the same W3C trace id as its `OperationId` column, so a query can join your logs to `AppRequests` and `AppDependencies` on it. Leave the columns out if you do not use correlation.

Tokens are cached in your cache store and shared by all workers, and renewed five minutes before they expire. For Azure Government or Azure operated by 21Vianet, set `LOGWARD_AZURE_AUTHORITY_HOST` and `LOGWARD_AZURE_AUDIENCE` for that cloud.

Azure limits each call to 1 MB and each DCR to 12,000 requests and 2 GB per minute. Logward keeps every call under 1 MB and gzips it, and backs off when Azure asks it to.

### Datadog

> Built to Datadog's documented API and covered by automated tests, but not yet verified against a live Datadog account. Please [report how it goes](https://github.com/farjadtahir/logward/issues/new?template=live_test_report.yml).

```dotenv
LOGWARD_DATADOG_API_KEY=...
LOGWARD_DATADOG_SITE=datadoghq.eu        # datadoghq.com, us3.datadoghq.com, us5.datadoghq.com, ap1.datadoghq.com...
LOGWARD_DATADOG_SERVICE=shop
LOGWARD_DATADOG_TAGS=env:production,team:payments
```

Records arrive with `ddsource`, `service`, `hostname` and `ddtags` set. Records with an OpenTelemetry trace id from [request correlation](#request-correlation) also get `dd.trace_id` and `dd.span_id`, in the format Datadog documents for OpenTelemetry ids (the low 64 bits as an unsigned decimal), so Datadog links them to their trace. A trace id taken from a `traceparent` header links to the trace; only a span from the OpenTelemetry API links to a span. Datadog reads Logward's `level` as the log status and `timestamp` as the log date by default, so no pipeline setup is needed. Requests stay within Datadog's limits of 5 MB and 1,000 logs, and are gzipped.

### Elasticsearch and OpenSearch

> Built to the documented bulk API and covered by automated tests, but not yet verified against a live cluster. Please [report how it goes](https://github.com/farjadtahir/logward/issues/new?template=live_test_report.yml).

```dotenv
LOGWARD_ELASTICSEARCH_URL=https://my-deployment.es.us-east-1.aws.elastic.cloud
LOGWARD_ELASTICSEARCH_API_KEY=...        # the encoded API key, or use USERNAME and PASSWORD
LOGWARD_ELASTICSEARCH_INDEX=logs-laravel-default
```

For OpenSearch, use `'driver' => 'opensearch'`; it behaves the same. Amazon OpenSearch Service with IAM request signing is not supported; use its fine grained access control with a user name and password.

Records are written with `create` actions, so the default `logs-laravel-default` becomes a data stream under Elasticsearch's built in `logs-*-*` template, and a plain index works too. The `timestamp` field is renamed to `@timestamp`, which data streams need.

The bulk API reports failures per document. Logward reads them and keeps only the failed lines: a 429 or 5xx means retry later; anything else, such as a mapping conflict, means the document was refused.

`context` and `extra` hold whatever your code logs, so the same key can be a string in one record and an object in another, which Elasticsearch refuses as a mapping conflict. To avoid that, give the index a template that maps both as `flattened` (in OpenSearch, `flat_object`), before the first record arrives:

```json
PUT _index_template/logs-laravel
{
  "index_patterns": ["logs-laravel-*"],
  "data_stream": {},
  "priority": 500,
  "template": {
    "mappings": {
      "properties": {
        "@timestamp": { "type": "date" },
        "level": { "type": "keyword" },
        "channel": { "type": "keyword" },
        "message": { "type": "text" },
        "context": { "type": "flattened" },
        "extra": { "type": "flattened" }
      }
    }
  }
}
```

Fields under a flattened object are still searchable, for example `extra.request_id: "01938c2a-..."` in Kibana.

Plain `http://` is refused except for localhost. For a cluster on your private network, set `LOGWARD_ELASTICSEARCH_ALLOW_HTTP=true`; requests then travel unencrypted.

To try it locally, with security off and only for testing:

```bash
docker run -d --name es -p 9200:9200 -e discovery.type=single-node -e xpack.security.enabled=false elastic/elasticsearch:9.3.2
# LOGWARD_ELASTICSEARCH_URL=http://localhost:9200, add "elasticsearch" to the channel, then:
php artisan logward:test
curl 'http://localhost:9200/logs-laravel-default/_search?pretty'
```

### Grafana Loki

> Built to Loki's documented push API and covered by automated tests, but not yet verified against a live Loki server. Please [report how it goes](https://github.com/farjadtahir/logward/issues/new?template=live_test_report.yml).

```dotenv
# Grafana Cloud: the Loki URL, user id and an access policy token with logs:write
LOGWARD_LOKI_URL=https://logs-prod-012.grafana.net
LOGWARD_LOKI_USERNAME=123456
LOGWARD_LOKI_PASSWORD=glc_...

# Self hosted
LOGWARD_LOKI_URL=https://loki.example.com
LOGWARD_LOKI_TENANT=team-a              # only for multi tenant Loki
```

Each record is stored as its JSON line, so LogQL's `| json` gives you every field:

```logql
{app="shop", level="error"} | json | extra_request_id="01938c2a-7f5e-7d41-9b3a-5c2e8f1a0b6d"
```

Labels are `app` and `env` from config, plus `level` and `channel` from each record. Keep labels few and low in variety, because Loki creates one stream per distinct combination; never use ids as labels. To filter quickly on request and trace ids, send them as structured metadata instead (Loki 3, where it is on by default):

```dotenv
LOGWARD_LOKI_METADATA=request_id,trace_id,span_id
```

```logql
{app="shop"} | trace_id="4bf92f3577b34da6a3ce929d0e0e4736"
```

Plain `http://` is refused except for localhost. For a Loki server on your private network, set `LOGWARD_LOKI_ALLOW_HTTP=true`; requests then travel unencrypted.

To try it locally, start Loki, set `LOGWARD_LOKI_URL=http://localhost:3100`, add `loki` to the channel's destinations, and send a test record:

```bash
docker run -d --name loki -p 3100:3100 grafana/loki:latest
php artisan logward:test
curl -G http://localhost:3100/loki/api/v1/query_range --data-urlencode 'query={env="local"}'
```

Use your own `APP_ENV` value in the query.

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

## Delivery modes

Set `delivery` per channel (or `LOGWARD_DELIVERY`). Local file destinations are always written directly; the mode decides how batches reach network destinations.

| Mode | How it works | Use it when |
| --- | --- | --- |
| `direct` (default) | The PHP process sends at the end of the request or job, or when a buffer fills | You want no extra moving parts |
| `queue` | Each batch becomes a queued job and a queue worker sends it | You already run queue workers |
| `spool` | Each batch is written to a local spool file; `logward:ship` sends it | You want requests to never touch the network |

### Spool and ship

```dotenv
LOGWARD_DELIVERY=spool
```

Then run the shipper, either as a long running worker under Supervisor:

```bash
php artisan logward:ship
```

or from the scheduler:

```php
Schedule::command('logward:ship --max-time=55')->everyMinute()->withoutOverlapping();
```

* Batches are written atomically (temporary file, then rename), so the shipper never reads half a batch.
* A spool file is deleted only after its lines are delivered. A crash can cause a resend, never a loss.
* After a partial failure only the undelivered lines stay in the spool.
* Lines the service refuses (400, 413, 422, or too large) move to a `failed` folder next to the spool so they never block what comes after. Everything else, including bad credentials, stays in the spool until it goes through, so fixing the config is enough.
* Several shippers can run at once; a lock per destination stops them sending the same batch twice.
* When the disk has less than `LOGWARD_SPOOL_MIN_FREE_MB` (512 MB by default) free, batches go to the fallback file instead.
* The shipper lists the spool once and works through that list, so a large backlog does not slow every pass down.

#### Encrypting the spool

Spool files hold redacted but readable logs. To keep them unreadable on disk:

```dotenv
LOGWARD_SPOOL_ENCRYPT=true
LOGWARD_ENCRYPTION_KEY=base64:...   # php artisan logward:key --type=encryption
```

Every line is then encrypted with AES 256 GCM before it is written, in files ending `.batch.enc`, and `logward:ship` decrypts them in memory just before sending. Destinations receive the same records as without encryption. Lines kept for a retry and lines moved to the `failed` folder stay encrypted. Turning the flag off later is safe: as long as the key is still set, the shipper still reads files that were written encrypted. A file that cannot be decrypted (wrong key, edited) is moved to the `failed` folder unchanged.

In a local test, writing to the spool cost about 0.5 microseconds per record on the request side.

### Queue

```dotenv
LOGWARD_DELIVERY=queue
LOGWARD_QUEUE_CONNECTION=redis
LOGWARD_QUEUE=logs
```

Each batch is a `ShipLogBatch` job. The job never throws, so a failing destination cannot start a loop of error logs about failed log jobs. A temporary failure releases the job with the configured backoff (`5, 30, 120, 300` seconds by default, 5 tries); a partial failure queues a new job with only the undelivered lines; a refused payload or the last attempt goes to the fallback file. With the `sync` connection there is no later attempt, so failures go straight to the fallback file.

Queue drivers limit message size. Amazon SQS accepts 256 KB, so with SQS keep `LOGWARD_BATCH_BYTES` well below that (for example 200000).

## Request correlation

Turn it on to tie every log line of a request, and of the jobs it dispatches, together:

```dotenv
LOGWARD_CORRELATION=true
```

Each request then adds these fields to the `extra` of its records:

| Field | Value |
| --- | --- |
| `request_id` | The incoming `X-Request-Id` header if it is valid, otherwise a new UUID (version 7, so ids sort by time) |
| `route` | The route name, or the method and URI pattern such as `GET orders/{order}` |
| `user_hash` | A keyed hash of the signed in user's id (HMAC SHA 256 with `APP_KEY`, first 16 hex characters) |
| `trace_id`, `span_id` | The active OpenTelemetry span, when the OpenTelemetry API is installed |
| `trace_id`, `parent_span_id` | Otherwise, from a W3C `traceparent` header sent by a proxy or another service |

The request id is also sent back in the `X-Request-Id` response header, so a user reporting an error can quote it.

How it works: a global middleware, added only when correlation is on, puts the fields in [Laravel's Context](https://laravel.com/docs/context). Laravel adds Context to every log record, on every channel, and passes it to queued jobs, so a job's logs carry the request id of the request that dispatched it. A request id your app puts in Context first is kept.

Details:

* Incoming request ids are accepted only if they are 1 to 128 letters, digits, `.`, `_`, `:` or `-`; anything else is replaced. Set `LOGWARD_TRUST_REQUEST_ID=false` to always generate one, and `LOGWARD_REQUEST_ID_HEADER` to use another header.
* The user is recorded once a guard has loaded them. Logging never triggers an authentication query. Guards that fire Laravel's `Authenticated` event (the session guard) are picked up at once; request guards such as Sanctum's are picked up at the next log call after authentication.
* `LOGWARD_CORRELATION_USER=id` records the plain id as `user_id` instead, and `false` leaves users out. Changing `APP_KEY` changes every user hash.
* The `minimal` profile, which drops `extra`, still keeps these fields.
* PII redaction leaves `trace_id`, `span_id`, `parent_span_id` and `user_hash` alone when they hold plain hex ids, so a run of digits in an id is never masked as a card number.

## Volume controls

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

All three run before any processing, so dropped records cost almost nothing. Levels not listed under `sampling` are always kept. Folded repeats and records dropped by the rate limit are reported in summary records, so you always know something was left out.

The rate limit counts per PHP process by default. With `rate_limit_scope` set to `shared` (or `LOGWARD_RATE_LIMIT_SCOPE=shared`), every worker counts against one total in your cache store. Workers reserve a tenth of the limit at a time, so this costs one cache call per block, not per record; the shared total can fall slightly short of the limit but never goes above it. If the cache is unavailable, each process falls back to its own count. Sampling needs no sharing: a random 10% sample is 10% whatever the number of processes.

## Fallback files and replay

Failed batches go to `storage/logs/logward-fallback-{destination}.log`, one file per destination. To send them again:

```bash
php artisan logward:replay datadog --dry-run   # count the lines
php artisan logward:replay datadog
```

To keep failed batches unreadable on disk:

```dotenv
LOGWARD_FALLBACK_ENCRYPT=true
LOGWARD_ENCRYPTION_KEY=base64:...   # php artisan logward:key --type=encryption
```

Every line is then encrypted with AES 256 GCM before it is written, to the fallback path plus `.enc` (for example `logward-fallback-datadog.log.enc`), so plain and encrypted lines never share a file. `logward:replay` handles both files, decrypts lines only in memory, and puts lines that still fail back encrypted. Turning the flag off later is safe while the key is still set. A line that cannot be decrypted (wrong key, or altered) is moved to `*.enc.undecryptable` unchanged, so it cannot hold up the lines after it. `logward:decrypt` also reads `.enc` fallback files.

The file is moved aside first, so new failures start a fresh file while the replay runs. Lines that still fail go back into the fallback file for the next replay. The replayed copy is kept as `*.replayed-<time>` unless you add `--delete-after`.

To replay every destination of every channel at once:

```bash
php artisan logward:replay --all --delete-after
```

To have Laravel's scheduler do that on its own, so fallback files drain once a destination recovers:

```dotenv
LOGWARD_REPLAY_SCHEDULE=true
LOGWARD_REPLAY_EVERY_MINUTES=5
```

This needs the scheduler running (`php artisan schedule:work`, or the usual cron entry). A destination that is still down fails fast through its circuit breaker, and its lines simply wait for the next run.

## Artisan commands

| Command | What it does |
| --- | --- |
| `logward:test [channel]` | Sends one test record straight to every destination and reports each result |
| `logward:status` | Shows each channel's settings, spool backlog, refused batches and fallback files |
| `logward:ship` | Sends spooled batches (`--once`, `--max-time`, `--sleep`, `--channel`) |
| `logward:replay {destination}` | Resends a fallback file (`--channel`, `--all`, `--file`, `--dry-run`, `--delete-after`) |
| `logward:key` | Creates an encryption or integrity key |
| `logward:decrypt {path}` | Decrypts an encrypted log file |
| `logward:verify {paths}` | Checks the hash chain of log files |

`php artisan about` also lists each Logward channel.

## How it works

```
Log::info()
  → level check (records below the level stop here)
  → context fields → your processors → detail profile → PII redaction
  → JSON Lines formatter (once per record)
  → gate: sampling, deduplication, rate limit (if enabled)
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
| Spool disk nearly full | Batches go to the fallback file instead |
| Queue unreachable when dispatching | The batch goes to the fallback file |
| A service refuses a spooled or queued batch | Moved to the spool's `failed` folder, or the fallback file in queue mode |

## Known limits

* Values are scanned only if they are strings, arrays or objects. Numbers are not pattern checked, so put numeric identifiers under a sensitive key if they must be hidden.
* Objects that are not `Stringable`, `JsonSerializable`, enums, dates or exceptions are logged as `[object ClassName]` when PII is on, so their properties never leak.
* Pattern detection reduces risk; it does not guarantee that no personal data reaches your logs. Review what you log.
* The hash chain cannot detect removal of the most recent lines of a stream, or of a whole stream. Ship logs off the host promptly if that matters to you.
* A batch that goes to the fallback file leaves a gap in the main file's chain. Include the fallback file when you verify.
* Each encryption key is safe for about four billion lines. Rotate well before that.
* Lost encryption keys mean unreadable logs. Back them up.
* In `direct` mode, network sends happen in the PHP process: at the end of each request (after the response is sent under PHP-FPM), after each queued job, and whenever a buffer fills. A buffer that fills mid request adds the send time to that request. Use `spool` or `queue` delivery to keep the network out of requests.
* Azure Monitor and Datadog accept a request before indexing it. A successful response means accepted, not yet searchable.
* Fallback files are replayed automatically only when `LOGWARD_REPLAY_SCHEDULE` is on; otherwise run `logward:replay`.
* Deduplication folds repeats within one PHP process; it does not compare records across workers.
* Loki can store the valid entries of a push and refuse the rest with a 400 (for example entries older than its limit). Logward then treats the whole request as refused and keeps it in the fallback file, so replaying it can store the accepted entries a second time.

## Testing your app

`Logward::fake()` replaces every destination with an in memory recorder for the rest of the test. Correlation, profiles, redaction and sampling still run, so you check exactly what would have been sent:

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

| Method | Checks |
| --- | --- |
| `assertLogged($match, $destination = null)` | At least one record matches |
| `assertLoggedTimes($match, $times, $destination = null)` | Exactly that many records match |
| `assertNotLogged($match, $destination = null)` | No record matches |
| `assertNothingLogged($destination = null)` | Nothing was sent |
| `assertNeverSent($text)` | The text appears in no line sent anywhere, including context and extra |
| `records($destination = null)` | Returns the sent records as arrays |
| `lines($destination = null)` | Returns the sent lines exactly as a destination would receive them |

`$match` is a message, compared exactly, or a closure that receives each record as an array and returns true for a match. `$destination` is a destination name such as `datadog`, or a channel and name such as `production/datadog`; leave it out to check every destination. A record sent to two destinations counts once for each.

Details:

* Channels Laravel built before the call are rebuilt, so the fake catches everything logged after `Logward::fake()`. Records buffered before it still go to the real destinations.
* The fake records plain lines: queue and spool delivery, encryption and the hash chain are skipped.
* Buffers are flushed before every assertion, so there is nothing to flush by hand.

## Developing Logward

```bash
composer install
composer check   # Pint, Larastan and Pest
composer bench   # PHPBench benchmarks
```

On every pull request, CI benchmarks the base branch and the pull request on the same machine and fails if anything gets more than 25% slower.

## Roadmap

1. **Core** (done): pipeline, redaction, profiles, local file destination
2. **Security** (done): encrypted files (AES 256 GCM), key rotation, hash chain tamper evidence
3. **Cloud destinations** (done): Azure Monitor Logs Ingestion API, Datadog, signed HTTP, retries and circuit breaker
4. **Reliability** (done): queue mode, spool and ship, fallback replay, volume controls, Artisan tools
5. **Version 1.0** (released): stable configuration and API; live verification of Azure Monitor and Datadog continues through user reports
6. **Version 1.1** (released): spool encryption, shared rate limit, scheduled replay, request correlation, and `Logward::fake()` for testing

## Support

Logward is free and open source. If it saves you time, you can support its development on Ko-fi:

[![ko-fi](https://ko-fi.com/img/githubbutton_sm.svg)](https://ko-fi.com/B5Y52BKCTP)

## Contributing and security

See [CONTRIBUTING.md](CONTRIBUTING.md). Please report vulnerabilities privately as described in [SECURITY.md](SECURITY.md).

## License

MIT. See [LICENSE](LICENSE).
