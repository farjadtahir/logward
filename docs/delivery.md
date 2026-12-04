# Delivery and reliability

How batches reach network destinations, what happens when a service fails, and how failed lines are sent again. For every config key, see [configuration.md](configuration.md).

* [Delivery modes](#delivery-modes)
* [Spool and ship](#spool-and-ship)
* [Queue](#queue)
* [Retries and failures](#retries-and-failures)
* [Network safety](#network-safety)
* [Fallback files and replay](#fallback-files-and-replay)
* [Error handling](#error-handling)

## Delivery modes

Set `delivery` per channel (or `LOGWARD_DELIVERY`). Local file destinations are always written directly; the mode decides how batches reach network destinations.

| Mode | How it works | Use it when |
| --- | --- | --- |
| `direct` (default) | The PHP process sends at the end of the request or job, or when a buffer fills | You want no extra moving parts |
| `queue` | Each batch becomes a queued job and a queue worker sends it | You already run queue workers |
| `spool` | Each batch is written to a local spool file; `logward:ship` sends it | You want requests to never touch the network |

## Spool and ship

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

### Encrypting the spool

Spool files hold redacted but readable logs. To keep them unreadable on disk:

```dotenv
LOGWARD_SPOOL_ENCRYPT=true
LOGWARD_ENCRYPTION_KEY=base64:...   # php artisan logward:key --type=encryption
```

Every line is then encrypted with AES 256 GCM before it is written, in files ending `.batch.enc`, and `logward:ship` decrypts them in memory just before sending. Destinations receive the same records as without encryption. Lines kept for a retry and lines moved to the `failed` folder stay encrypted. Turning the flag off later is safe: as long as the key is still set, the shipper still reads files that were written encrypted. A file that cannot be decrypted (wrong key, edited) is moved to the `failed` folder unchanged.

In a local test, writing to the spool cost about 0.5 microseconds per record on the request side.

## Queue

```dotenv
LOGWARD_DELIVERY=queue
LOGWARD_QUEUE_CONNECTION=redis
LOGWARD_QUEUE=logs
```

Each batch is a `ShipLogBatch` job. The job never throws, so a failing destination cannot start a loop of error logs about failed log jobs. A temporary failure releases the job with the configured backoff (`5, 30, 120, 300` seconds by default, 5 tries); a partial failure queues a new job with only the undelivered lines; a refused payload or the last attempt goes to the fallback file. With the `sync` connection there is no later attempt, so failures go straight to the fallback file.

Queue drivers limit message size. Amazon SQS accepts 256 KB, so with SQS keep `LOGWARD_BATCH_BYTES` well below that (for example 200000).

## Retries and failures

* Failed requests are retried up to 3 times with growing, randomised waits (200 ms base, 2 s cap). Network errors, 408, 425, 429 and 5xx are retried; other 4xx are not, because sending the same request again cannot fix them.
* A `Retry-After` header is honoured. If it asks for a longer wait than the cap, Logward stops retrying and pauses that destination for the requested time.
* After 5 failed batches in a row a destination is paused for 30 seconds (the circuit breaker). While paused, batches go straight to the fallback file with no network call. One failure after the pause starts it again.
* A 413 splits the batch in half and sends each half.
* When part of a batch was delivered, only the undelivered lines go to the fallback file, so nothing is sent twice.
* All of these are adjustable per destination with `timeout`, `connect_timeout`, `retry` and `circuit`.

Azure tokens and the circuit breaker state live in your default cache store, so every PHP worker shares them. Set `LOGWARD_STATE_STORE` to use another store, or `memory` to keep them in each process.

## Network safety

* Destination URLs must use HTTPS (plain HTTP is accepted only for localhost), may not contain credentials, and are checked when the channel starts.
* Certificates are always verified, TLS 1.2 is the minimum, and redirects are never followed. For a server whose certificate comes from your own certificate authority, set `ca_file` on the destination to that authority's certificate; verification stays on.
* `LOGWARD_ALLOWED_HOSTS` restricts where logs may go, for example `*.ingest.monitor.azure.com,http-intake.logs.datadoghq.eu`. A channel pointing anywhere else refuses to start.
* API keys, client secrets, signing secrets and tokens are hidden from `var_dump` and `print_r` output.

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
