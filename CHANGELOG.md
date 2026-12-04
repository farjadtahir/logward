# Changelog

All notable changes to this project are documented here. The format follows Keep a Changelog and the project uses semantic versioning.

## Unreleased

### Added

* `tools/live/run-local.sh`: starts Loki and Elasticsearch in Docker, sends records through the real destinations and checks what each server stored. The Loki and Elasticsearch destinations are now verified against real servers with it.

### Fixed

* A partial failure that passed through two layers repeated "delivered part of a batch" in its message.

## 1.3.0 (2026-12-04)

### Added

* Splunk destination (`driver` `splunk`) through the HTTP Event Collector: one event per record with the record's own time, `host`, `source`, `sourcetype` and `index` from config, and optional indexed fields from `extra`. When HEC refuses one event for its content, only that event is set aside and the events after it are sent again.
* Amazon CloudWatch Logs destination (`driver` `cloudwatch`) through PutLogEvents, with Signature Version 4 signing checked against Amazon's own signer. Credentials from config, or from the AWS SDK's default chain (roles, profiles, SSO) when `aws/aws-sdk-php` is installed. Events are sorted and batches kept within 24 hours, 1 MiB and 10,000 events; missing streams (and, when allowed, groups) are created; errors are handled by their AWS type, so throttling is retried and only invalid requests are refused; events skipped as too old or too new are reported as refused.
* `logward:health`: exits with 1 when a channel's config is broken, a destination is paused by its circuit breaker, or the spool is behind; fallback files and refused batches are warnings (`--fail-on-fallback` makes them failures); `--json` for monitoring tools. It only reads state.
* `ca_file` on every network destination: a CA bundle to trust for a server with a private certificate authority. Certificates are still verified.

### Changed

* A refused payload (HTTP 400, 413 or 422) no longer counts towards a destination's circuit breaker, since it says nothing about the service's health. Only 413 was excluded before. Authentication errors and server errors still count.

## 1.2.0 (2026-12-04)

### Added

* Elasticsearch and OpenSearch destination (`driver` `elasticsearch` or `opensearch`) through the bulk API: `create` actions for data streams and plain indices, `timestamp` renamed to `@timestamp`, per document results read so only failed lines are reported (429 and 5xx retryable, other errors refused), API key or basic auth, and an optional ingest pipeline.
* Grafana Loki destination (`driver` `loki`), for self hosted Loki and Grafana Cloud: lines are pushed unchanged so `| json` reads every field, grouped into streams by fixed labels plus `level` and `channel`; listed extra fields can go as structured metadata (Loki 3); basic auth, bearer token and `X-Scope-OrgID` tenants are supported.
* `allow_http` on the `elasticsearch`, `loki` and `http` destinations, to allow plain http to a host on a private network. Every other destination stays HTTPS only, and plain http still needs no option for localhost.
* `fallback.encrypt` (`LOGWARD_FALLBACK_ENCRYPT`): failed batches are written encrypted to `<fallback path>.enc`. `logward:replay` reads plain and encrypted files, decrypts only in memory and puts lines that still fail back encrypted; lines that cannot be decrypted are moved to `*.enc.undecryptable` so they cannot block the rest. `logward:status` lists both files.
* Datadog: records with an OpenTelemetry trace id from request correlation get `dd.trace_id` and `dd.span_id` (unsigned decimal of the low 64 bits), so Datadog links them to their traces.
* Docs: the Azure Monitor DCR example adds `RequestId`, `TraceId` and `SpanId` columns, and explains joining with Application Insights on `OperationId`.

### Changed

* The README is reorganised around a quick start and examples, and the detailed guides moved to `docs/`: destinations, security, delivery and known limits.

## 1.1.0 (2026-12-04)

### Upgrading

* `Logward\Contracts\StateStore` has a new method, `increment(string $key, int $by, int $ttlSeconds): ?int`. If you wrote your own state store, add it: atomically add `$by` to the counter, creating it with the given expiry when missing, and return the new value, or null when the store is unavailable. The built in `MemoryStore` and `CacheStore` already have it.
* Lines that still fail during `logward:replay` now go back into the destination's fallback file instead of a separate `*.unsent-<time>` file.

### Added

* `spool.encrypt` (`LOGWARD_SPOOL_ENCRYPT`): spool files are encrypted at rest as `.batch.enc` and decrypted only in memory by the shipper; kept and refused lines stay encrypted, and files written while it was on remain readable after it is turned off.
* `rate_limit_scope` (`LOGWARD_RATE_LIMIT_SCOPE`): `shared` counts the rate limit across all workers through the state store, reserving tokens in blocks, with a local fallback when the store is unavailable.
* `logward:replay --all` replays every destination of every channel, and `--delete-after` removes the replayed copy.
* `replay.schedule` (`LOGWARD_REPLAY_SCHEDULE`) adds `logward:replay --all --delete-after` to Laravel's scheduler every `replay.every_minutes` minutes.
* `StateStore::increment()` for atomic counters.
* `Logward::fake()` (facade `Logward\Facades\Logward`): replaces every destination with an in memory recorder and adds `assertLogged`, `assertLoggedTimes`, `assertNotLogged`, `assertNothingLogged`, `assertNeverSent`, `records` and `lines`. Records are captured after correlation, profiles and redaction.
* Request correlation (`LOGWARD_CORRELATION`): a global middleware puts `request_id`, `route`, `user_hash` (or `user_id`) and trace ids from OpenTelemetry or a `traceparent` header into Laravel's Context, so they reach every record and every dispatched job; the request id is echoed in the `X-Request-Id` response header. Detail profiles keep these fields even when they drop `extra`, and redaction leaves hex ids untouched.

### Changed

* `logward:ship` lists the spool once and works through that list, instead of listing and sorting it on every pass.
* Lines that still fail during a replay go back into the destination's fallback file instead of a separate `*.unsent-<time>` file.

## 1.0.0 (2026-12-04)

First stable release. The Azure Monitor and Datadog destinations are built to the documented APIs and covered by automated tests; live verification is pending.

### Added

* PHPBench benchmarks for redaction, the record pipeline, encryption, the hash chain and delivery, with a pull request job that fails on a slowdown of more than 25% against the base branch.
* Unknown keys in any built in config section are rejected, with the closest valid key suggested.
* Full configuration reference in `docs/configuration.md`.
* Ko-fi support link and GitHub `FUNDING.yml`.
* Delivery modes per channel: `direct`, `queue` (ShipLogBatch job that never throws) and `spool` (atomic batch files sent by `logward:ship`, with locking and a failed folder for refused lines).
* Volume controls per channel: per level sampling, folding of repeated records, and a per process rate limit, each reported through summary records.
* Per destination fallback files via a `{destination}` placeholder, now the default path.
* Artisan commands `logward:ship`, `logward:replay`, `logward:test` and `logward:status`, and a Logward section in `php artisan about`.
* `DestinationException::isRejected()` for payloads a service refuses; other chunks keep sending after a refused one.
* `illuminate/bus`, `illuminate/console` and `illuminate/queue` requirements.

* Azure Monitor Logs destination (`azure_monitor`) using the Logs Ingestion API, with client secret and managed identity (App Service and IMDS) authentication and a shared token cache.
* Datadog destination (`datadog`) using the HTTP logs intake v2, with reserved attributes and regional sites.
* Generic HTTP destination (`http`) with NDJSON or JSON arrays, custom headers and HMAC request signing.
* Retries with exponential backoff and jitter, Retry-After support, and a circuit breaker shared through the cache.
* Batch splitting to each service's limits, 413 handling, and partial failure tracking so only undelivered lines reach the fallback file.
* HTTPS only destinations, host allow list (`LOGWARD_ALLOWED_HOSTS`), certificate verification and no redirects.
* `ext-curl` and `ext-zlib` requirements.
* Per destination `encrypt` option: every line encrypted with AES 256 GCM in a JSON envelope, with the key id bound into the authenticated data.
* Per destination `hash_chain` option: keyed HMAC chain per writer stream that detects edited, deleted, reordered and inserted lines.
* Key rings with key ids and previous keys for rotation, using separate encryption and integrity keys.
* Transformers run before buffering, so fallback files stay encrypted.
* Artisan commands `logward:key`, `logward:decrypt` and `logward:verify`.
* `ext-openssl` requirement.
* `logward` log driver for Laravel 12 and 13.
* Processor pipeline: static context fields, custom processors, detail profiles and PII redaction, in a fixed order.
* PII redaction with mask, hash and remove modes; key matching that ignores case and separators; built in patterns for email, credit card (Luhn checked), IPv4, JWT, bearer token and US SSN; custom patterns.
* Detail profiles `minimal`, `standard` and `full`.
* JSON Lines formatter with log injection protection.
* Local file destination with daily rotation, retention, permissions and locking.
* Batched delivery per destination with a fallback file and rate limited notices.
* Buffer flushing at the end of requests, Artisan commands, queued jobs and Octane requests.
* Destination registry for custom drivers.

### Changed

* The profile option `max_message_length` is now `max_message_bytes`, because the limit is in bytes.
* The channel section `transport` is now `buffer`; its keys are unchanged.
* The default fallback file is now `storage/logs/logward-fallback-{destination}.log`, one per destination. A fixed `fallback.path` in your config keeps working as before.
