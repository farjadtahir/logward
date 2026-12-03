# Changelog

All notable changes to this project are documented here. The format follows Keep a Changelog and the project uses semantic versioning.

## Unreleased

### Added

* `logward` log driver for Laravel 12 and 13.
* Processor pipeline: static context fields, custom processors, detail profiles and PII redaction, in a fixed order.
* PII redaction with mask, hash and remove modes; key matching that ignores case and separators; built in patterns for email, credit card (Luhn checked), IPv4, JWT, bearer token and US SSN; custom patterns.
* Detail profiles `minimal`, `standard` and `full`.
* JSON Lines formatter with log injection protection.
* Local file destination with daily rotation, retention, permissions and locking.
* Batched delivery per destination with a fallback file and rate limited notices.
* Buffer flushing at the end of requests, Artisan commands, queued jobs and Octane requests.
* Destination registry for custom drivers.
