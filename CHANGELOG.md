# Changelog

All notable changes to this project are documented here. The format follows Keep a Changelog and the project uses semantic versioning.

## Unreleased

### Added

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
