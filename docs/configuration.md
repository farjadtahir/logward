# Configuration reference

Every option in `config/logward.php`, with its type, default and environment variable. Logward checks the whole file when a channel starts: a wrong type, an unknown key or a missing required value stops the channel with a `ConfigurationException` that names the exact key, and Laravel falls back to its emergency logger.

Conventions:

* Keys are snake_case.
* Durations are in seconds unless the key ends in `_ms` (milliseconds).
* Sizes are in bytes unless the key ends in `_mb` (megabytes).
* Environment variables start with `LOGWARD_`. Values from `.env` are strings; numeric options accept numeric strings.
* Unknown keys are rejected in every built in section, with the closest valid key suggested. Custom destination drivers receive their whole config and validate it themselves.

## logging.php channel entry

| Key | Type | Default | Notes |
| --- | --- | --- | --- |
| `driver` | string | | Must be `logward` |
| `channel` | string | `default` | A key under `channels` in `config/logward.php` |
| `level` | string | channel's `level` | Overrides the channel's level for this logging.php entry |
| `name` | string | channel name | Monolog channel name shown in records |

## profiles.{name}

| Key | Type | Default | Notes |
| --- | --- | --- | --- |
| `context` | bool | `true` | Keep the context array |
| `extra` | bool | `true` | Keep fields added by processors |
| `trace` | bool | `false` | Keep exception stack traces; frame arguments are never kept |
| `trace_frames` | int, 1 or more | `20` | Frames kept when `trace` is on |
| `max_message_bytes` | int, 0 or more | `0` | Message cap in bytes; `0` means no cap |

Shipped profiles: `minimal`, `standard`, `full`.

## pii

| Key | Type | Default | Env | Notes |
| --- | --- | --- | --- | --- |
| `enabled` | bool | `true` | `LOGWARD_PII_ENABLED` | Global switch; a channel's `pii` overrides it |
| `mode` | `mask`, `hash`, `remove` | `mask` | `LOGWARD_PII_MODE` | |
| `hash_key` | string or null | `APP_KEY` | `LOGWARD_PII_HASH_KEY` | Secret for `hash` mode |
| `replacement` | string | `[REDACTED]` | | Text used in `mask` mode |
| `key_match` | `partial`, `exact` | `partial` | | Partial matching applies to key names of 5 or more characters |
| `max_depth` | int, 1 or more | `8` | | Nesting walked before values are cut off |
| `keys` | list of strings | see file | | Case and separators are ignored |
| `allow` | list of strings | `[]` | | Keys never redacted |
| `patterns` | list | `email, credit_card, jwt, bearer_token` | | Also available: `ipv4`, `us_ssn` |
| `custom_patterns` | map of name to PCRE | `[]` | | Checked when the channel starts |

## destinations.{name}

Every destination:

| Key | Type | Default | Notes |
| --- | --- | --- | --- |
| `driver` | string | | `file`, `azure_monitor`, `cloudwatch`, `datadog`, `elasticsearch`, `opensearch`, `splunk`, `loki`, `http`, or a custom driver |
| `encrypt` | bool | `false` | Needs `security.encryption` |
| `hash_chain` | bool | `false` | Needs `security.integrity` |

### file

| Key | Type | Default | Env | Notes |
| --- | --- | --- | --- | --- |
| `path` | absolute path | | | With daily rotation the date is added before the extension |
| `rotation` | `daily`, `none` | `daily` | `LOGWARD_FILE_ROTATION` | Dates are UTC |
| `retention_days` | int, 0 or more | `14` | `LOGWARD_FILE_RETENTION_DAYS` | `0` keeps every file |
| `permission` | octal int or string | `0640` | | Applied to new files |
| `locking` | bool | `true` | | Exclusive lock per batch write |

Shipped as `local`, with `encrypt` from `LOGWARD_FILE_ENCRYPT` and `hash_chain` from `LOGWARD_FILE_HASH_CHAIN`.

### Every network destination (azure_monitor, cloudwatch, datadog, elasticsearch, splunk, loki, http)

| Key | Type | Default | Notes |
| --- | --- | --- | --- |
| `timeout` | number, 0.1 or more | `5` | Seconds per request |
| `connect_timeout` | number, 0.1 or more | `2` | Seconds to connect |
| `compress` | bool | `true` (`false` for http) | Gzip bodies over 1 KB |
| `compression_level` | int, 1 to 9 | `6` | |
| `retry.attempts` | int, 1 to 10 | `3` | Including the first try |
| `retry.base_delay_ms` | int, 0 or more | `200` | Wait before the second try, before jitter |
| `retry.max_delay_ms` | int, 0 or more | `2000` | Longest single wait; a longer Retry-After pauses the destination instead |
| `circuit.threshold` | int, 1 or more | `5` | Failed batches in a row before pausing |
| `circuit.cooldown` | int, 1 or more | `30` | Seconds paused |
| `ca_file` | path or null | none | CA bundle to trust instead of the system's, for a server with a private certificate authority. Certificates are still verified |

### azure_monitor

| Key | Type | Default | Env |
| --- | --- | --- | --- |
| `endpoint` | https URL | | `LOGWARD_AZURE_ENDPOINT` |
| `rule_id` | string | | `LOGWARD_AZURE_RULE_ID` |
| `stream` | string | `Custom-LogwardLogs` | `LOGWARD_AZURE_STREAM` |
| `auth` | `client_secret`, `managed_identity` | `client_secret` | `LOGWARD_AZURE_AUTH` |
| `tenant_id` | string | | `LOGWARD_AZURE_TENANT_ID` |
| `client_id` | string | | `LOGWARD_AZURE_CLIENT_ID` |
| `client_secret` | string | | `LOGWARD_AZURE_CLIENT_SECRET` |
| `authority_host` | https URL | `https://login.microsoftonline.com` | `LOGWARD_AZURE_AUTHORITY_HOST` |
| `audience` | string | `https://monitor.azure.com` | `LOGWARD_AZURE_AUDIENCE` |

`tenant_id` and `client_secret` are required for `client_secret` auth. With `managed_identity`, `client_id` selects a user assigned identity.

### cloudwatch

| Key | Type | Default | Env | Notes |
| --- | --- | --- | --- | --- |
| `region` | AWS region | | `LOGWARD_CLOUDWATCH_REGION`, then `AWS_DEFAULT_REGION` | For example `eu-west-1` |
| `group` | log group name | | `LOGWARD_CLOUDWATCH_GROUP` | Letters, digits and `. _ - / #` |
| `stream` | log stream name | `{host}` | `LOGWARD_CLOUDWATCH_STREAM` | `{host}` and `{date}` (UTC, `Y-m-d`) are filled in; no `:` or `*` |
| `create_stream` | bool | `true` | | Create the stream when it is missing |
| `create_group` | bool | `false` | `LOGWARD_CLOUDWATCH_CREATE_GROUP` | Create the group when it is missing |
| `key`, `secret` | string or null | none | `AWS_ACCESS_KEY_ID`, `AWS_SECRET_ACCESS_KEY` | Without them, the AWS SDK's default credential chain is used (needs `aws/aws-sdk-php`) |
| `token` | string or null | none | `AWS_SESSION_TOKEN` | For temporary keys |
| `endpoint` | URL or null | `https://logs.{region}.amazonaws.com` | | For VPC endpoints and other partitions |
| `max_batch_records` | int, 1 to 10000 | `10000` | | Batches are also kept under 1 MiB, as CloudWatch counts it |

`compress` has no effect for CloudWatch.

### datadog

| Key | Type | Default | Env |
| --- | --- | --- | --- |
| `api_key` | string | | `LOGWARD_DATADOG_API_KEY` |
| `site` | string | `datadoghq.com` | `LOGWARD_DATADOG_SITE` |
| `service` | string or null | `APP_NAME` | `LOGWARD_DATADOG_SERVICE` |
| `source` | string | `laravel` | |
| `tags` | list or comma separated string | none | `LOGWARD_DATADOG_TAGS` |
| `hostname` | string or null | server host name | `LOGWARD_DATADOG_HOSTNAME` |

### elasticsearch (and opensearch)

| Key | Type | Default | Env | Notes |
| --- | --- | --- | --- | --- |
| `url` | https URL (http for localhost) | | `LOGWARD_ELASTICSEARCH_URL` | The cluster's base URL |
| `allow_http` | bool | `false` | `LOGWARD_ELASTICSEARCH_ALLOW_HTTP` | Allow plain http to any host, for a private network |
| `index` | index or data stream name | `logs-laravel-default` | `LOGWARD_ELASTICSEARCH_INDEX` | Lowercase letters, digits, `.`, `_` and `-` |
| `pipeline` | string or null | none | `LOGWARD_ELASTICSEARCH_PIPELINE` | Ingest pipeline to run on every document |
| `api_key` | string or null | none | `LOGWARD_ELASTICSEARCH_API_KEY` | The encoded key; not together with `username` |
| `username`, `password` | string or null | none | `LOGWARD_ELASTICSEARCH_USERNAME`, `LOGWARD_ELASTICSEARCH_PASSWORD` | Basic auth |
| `max_batch_bytes` | int, 1024 or more | `5000000` | | |
| `max_batch_records` | int, 1 or more | `1000` | | |

### splunk

| Key | Type | Default | Env | Notes |
| --- | --- | --- | --- | --- |
| `url` | https URL (http for localhost) | | `LOGWARD_SPLUNK_URL` | HEC base URL; `/services/collector/event` is added if missing |
| `allow_http` | bool | `false` | | Allow plain http to any host, for a private network |
| `token` | string | | `LOGWARD_SPLUNK_TOKEN` | The HEC token |
| `index` | string or null | token default | `LOGWARD_SPLUNK_INDEX` | Must be allowed for the token |
| `source` | string | `laravel` | `LOGWARD_SPLUNK_SOURCE` | |
| `sourcetype` | string | `_json` | `LOGWARD_SPLUNK_SOURCETYPE` | |
| `host` | string or null | server host name | `LOGWARD_SPLUNK_HOST` | |
| `indexed_fields` | list or comma separated string | none | `LOGWARD_SPLUNK_INDEXED_FIELDS` | Extra fields sent as indexed fields |
| `max_batch_bytes` | int, 1024 or more | `1000000` | | |
| `max_batch_records` | int, 1 or more | `1000` | | |

### loki

| Key | Type | Default | Env | Notes |
| --- | --- | --- | --- | --- |
| `url` | https URL (http for localhost) | | `LOGWARD_LOKI_URL` | Base URL; `/loki/api/v1/push` is added if missing |
| `allow_http` | bool | `false` | `LOGWARD_LOKI_ALLOW_HTTP` | Allow plain http to any host, for a private network |
| `labels` | map of label to value | `app` and `env` | | Fixed labels on every stream |
| `dynamic_labels` | list of `level`, `channel` | both | | Read from each record; an empty list turns them off |
| `structured_metadata` | list or comma separated string | none | `LOGWARD_LOKI_METADATA` | Extra fields sent as structured metadata (Loki 3) |
| `tenant` | string or null | none | `LOGWARD_LOKI_TENANT` | Sent as `X-Scope-OrgID` |
| `username`, `password` | string or null | none | `LOGWARD_LOKI_USERNAME`, `LOGWARD_LOKI_PASSWORD` | Basic auth, as Grafana Cloud uses |
| `token` | string or null | none | `LOGWARD_LOKI_TOKEN` | Bearer token; not together with `username` |
| `max_batch_bytes` | int, 1024 or more | `1000000` | | Counts the lines before JSON escaping |
| `max_batch_records` | int, 1 or more | `1000` | | |

Label names must be letters, digits and underscores, not starting with a digit. At least one label is needed.

### http

| Key | Type | Default | Env |
| --- | --- | --- | --- |
| `url` | https URL (http for localhost) | | `LOGWARD_HTTP_URL` |
| `allow_http` | bool | `false` | | Allow plain http to any host, for a private network |
| `format` | `ndjson`, `json` | `ndjson` | `LOGWARD_HTTP_FORMAT` |
| `headers` | map of name to value | `[]` | |
| `signing_secret` | string or null | none | `LOGWARD_HTTP_SIGNING_SECRET` |
| `max_batch_bytes` | int, 1024 or more | `1000000` | |
| `max_batch_records` | int, 1 or more | `1000` | |

## channels.{name}

| Key | Type | Default | Env | Notes |
| --- | --- | --- | --- | --- |
| `level` | PSR level | `debug` | `LOGWARD_LEVEL` | |
| `profile` | string | `standard` | `LOGWARD_PROFILE` | A key under `profiles` |
| `pii` | bool or null | `null` | | Overrides `pii.enabled`; null inherits |
| `destinations` | non empty list | | | Keys under `destinations` |
| `delivery` | `direct`, `queue`, `spool` | `direct` | `LOGWARD_DELIVERY` | Local files are always written directly |
| `queue.connection` | string or null | default connection | `LOGWARD_QUEUE_CONNECTION` | |
| `queue.queue` | string or null | connection default | `LOGWARD_QUEUE` | |
| `queue.tries` | int, 1 to 50 | `5` | | |
| `queue.backoff` | list or comma string of seconds | `5, 30, 120, 300` | | Last value repeats |
| `sampling` | map of level to number 0 to 1 | `[]` | | Unlisted levels are kept |
| `rate_limit` | int, 0 or more | `0` | `LOGWARD_RATE_LIMIT` | Records per second; `0` disables |
| `rate_limit_scope` | `process`, `shared` | `process` | `LOGWARD_RATE_LIMIT_SCOPE` | `shared` counts across all workers through the state store |
| `dedupe` | bool | `false` | `LOGWARD_DEDUPE` | |
| `buffer.batch_size` | int, 1 or more | `100` | `LOGWARD_BATCH_SIZE` | Records per batch |
| `buffer.batch_bytes` | int, 1 or more | `262144` | `LOGWARD_BATCH_BYTES` | Bytes per batch |
| `buffer.flush_interval` | number, 0 or more | `2` | `LOGWARD_FLUSH_INTERVAL` | Seconds; checked on the next record; `0` disables |
| `fallback.path` | path or `false` for the whole section | `storage/logs/logward-fallback-{destination}.log` | | `{destination}` gives one file per destination |
| `fallback.encrypt` | bool | `false` | `LOGWARD_FALLBACK_ENCRYPT` | Write failed batches encrypted to `<path>.enc`; needs `security.encryption` |
| `context` | map of scalars | `[]` | | Static fields added to every record |
| `include_host` | bool | `true` | | Adds the server host name |
| `processors` | list of class names | `[]` | | Invokable; run before profile and redaction |

## security

`security.encryption` and `security.integrity` each take:

| Key | Type | Default | Env (encryption / integrity) |
| --- | --- | --- | --- |
| `key_id` | 1 to 32 of letters, digits, `.`, `-`, `_` | `k1` / `i1` | `LOGWARD_ENCRYPTION_KEY_ID` / `LOGWARD_INTEGRITY_KEY_ID` |
| `key` | `base64:` or `hex:` of 32 bytes | none | `LOGWARD_ENCRYPTION_KEY` / `LOGWARD_INTEGRITY_KEY` |
| `previous_keys` | map of id to key, or `id:key,id:key` | none | `LOGWARD_ENCRYPTION_PREVIOUS_KEYS` / `LOGWARD_INTEGRITY_PREVIOUS_KEYS` |

## Top level

| Key | Type | Default | Env | Notes |
| --- | --- | --- | --- | --- |
| `allowed_hosts` | list or comma string | none | `LOGWARD_ALLOWED_HOSTS` | `*.example.com` matches subdomains |
| `state_store` | cache store name, `memory`, or null | default cache store | `LOGWARD_STATE_STORE` | Holds Azure tokens, circuit state and shared rate limit counters |
| `spool.path` | directory | `storage/logward/spool` | `LOGWARD_SPOOL_PATH` | |
| `spool.min_free_mb` | int, 0 or more | `512` | `LOGWARD_SPOOL_MIN_FREE_MB` | Below this, batches go to the fallback file |
| `spool.ship_batch_records` | int, 1 or more | `1000` | | Records per shipping cycle |
| `spool.encrypt` | bool | `false` | `LOGWARD_SPOOL_ENCRYPT` | Encrypt spool files at rest; needs `security.encryption` |
| `replay.schedule` | bool | `false` | `LOGWARD_REPLAY_SCHEDULE` | Run `logward:replay --all --delete-after` from Laravel's scheduler |
| `replay.every_minutes` | int, 1 to 59 | `5` | `LOGWARD_REPLAY_EVERY_MINUTES` | How often the scheduled replay runs |
| `correlation.enabled` | bool | `false` | `LOGWARD_CORRELATION` | Add request correlation fields to every record |
| `correlation.header` | HTTP header name | `X-Request-Id` | `LOGWARD_REQUEST_ID_HEADER` | Incoming request id header, echoed on the response |
| `correlation.trust_header` | bool | `true` | `LOGWARD_TRUST_REQUEST_ID` | Reuse a valid incoming request id instead of generating one |
| `correlation.response_header` | bool | `true` | | Send the request id back on the response |
| `correlation.route` | bool | `true` | | Add the route name, or method and URI pattern |
| `correlation.user` | `hash`, `id`, `false` | `hash` | `LOGWARD_CORRELATION_USER` | `hash` needs `APP_KEY`; `id` records the plain user id |
| `correlation.trace` | bool | `true` | | Add trace ids from OpenTelemetry or a `traceparent` header |
