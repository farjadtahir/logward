# Contributing

Thanks for helping improve Logward.

## Getting started

```bash
git clone https://github.com/farjadtahir/logward.git
cd logward
composer install
composer check
```

`composer check` runs Pint (code style), Larastan (static analysis at the highest level) and Pest. Pull requests need all three to pass.

`composer bench` runs the PHPBench benchmarks in `benchmarks/`. On every pull request, CI benchmarks the base branch and the pull request on the same machine and fails if any benchmark gets more than 25% slower. Add a benchmark when you change code that runs for every log record.

## Standards

* Every PHP file starts with `declare(strict_types=1);` and uses typed properties, parameters and returns.
* Classes are `final` unless they are designed to be extended.
* Docblocks explain why a class or method exists; inline comments explain why, not what.
* Contracts live in `src/Contracts` and are named by role, without an `Interface` suffix.
* Config keys are snake_case. Environment variables start with `LOGWARD_`. Artisan commands start with `logward:`.
* Code that runs per log record must not allocate more than it needs, read config, or call the network. Do that work once when the channel is built.
* Logging must never throw into the host application. Catch at the boundary and route failures to the fallback writer.

## Pull requests

1. Open an issue first for larger changes, so the approach can be agreed.
2. Add tests for new behaviour and for every bug fix.
3. Update `CHANGELOG.md` under "Unreleased".
4. Keep each pull request focused on one change.
