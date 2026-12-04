<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Logward
|--------------------------------------------------------------------------
|
| Logward is used through a channel in config/logging.php:
|
|     'secure' => [
|         'driver' => 'logward',
|         'channel' => 'production',   // a key under "channels" below
|         'level' => env('LOG_LEVEL', 'debug'),
|     ],
|
| Everything below is compiled once when that channel is first used, so
| nothing in this file is read again per log record.
|
*/

return [

    /*
    |--------------------------------------------------------------------------
    | Detail profiles
    |--------------------------------------------------------------------------
    |
    | How much of each record is written. A channel picks one by name.
    |
    | context             keep the context array passed to the log call
    | extra               keep fields added by processors (app, env, host...)
    | trace               keep exception stack traces (frame arguments are never kept)
    | trace_frames        how many frames to keep when trace is on
    | max_message_bytes   message cap in bytes, 0 for no cap
    |
    */

    'profiles' => [
        'minimal' => [
            'context' => false,
            'extra' => false,
            'trace' => false,
            'max_message_bytes' => 1024,
        ],
        'standard' => [
            'context' => true,
            'extra' => true,
            'trace' => true,
            'trace_frames' => 15,
            'max_message_bytes' => 8192,
        ],
        'full' => [
            'context' => true,
            'extra' => true,
            'trace' => true,
            'trace_frames' => 50,
            'max_message_bytes' => 0,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | PII redaction
    |--------------------------------------------------------------------------
    |
    | When enabled, personal data is removed before any destination sees the
    | record. Each channel can override "enabled" with its own "pii" flag.
    |
    | mode         mask: replace with the replacement text
    |              hash: replace with a keyed hash, so one user's records still correlate
    |              remove: drop sensitive keys entirely (text matches are masked)
    | key_match    partial: "user_password" matches "password" (keys of 5+ characters)
    |              exact: only whole key names match
    | keys         key names whose values are always redacted. Case and
    |              separators are ignored, so creditCard matches credit_card.
    | allow        key names that are never redacted, even if they match above
    | patterns     built in text patterns: email, credit_card, ipv4, jwt,
    |              bearer_token, us_ssn
    | custom_patterns  name => PCRE pattern for your own identifiers
    |
    */

    'pii' => [
        'enabled' => env('LOGWARD_PII_ENABLED', true),
        'mode' => env('LOGWARD_PII_MODE', 'mask'),
        'hash_key' => env('LOGWARD_PII_HASH_KEY'),
        'replacement' => '[REDACTED]',
        'key_match' => 'partial',
        'max_depth' => 8,

        'keys' => [
            'password', 'password_confirmation', 'passwd', 'secret', 'token',
            'access_token', 'refresh_token', 'api_key', 'authorization', 'cookie',
            'set_cookie', 'session', 'credit_card', 'card_number', 'cvv', 'cvc',
            'iban', 'ssn', 'email', 'phone', 'date_of_birth', 'ip_address',
        ],

        'allow' => [
            // 'session_id',
        ],

        'patterns' => ['email', 'credit_card', 'jwt', 'bearer_token'],

        'custom_patterns' => [
            // 'order_reference' => '/\bORD\d{8}\b/',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Destinations
    |--------------------------------------------------------------------------
    |
    | Named places that records are sent to. Built in drivers: file,
    | azure_monitor, cloudwatch, datadog, elasticsearch (also as opensearch),
    | splunk, loki and http; more can be registered with
    | DestinationRegistry::extend().
    |
    | file driver:
    |   path            absolute path; with daily rotation the date is added before the extension
    |   rotation        daily or none
    |   retention_days  daily files to keep, 0 keeps all
    |   permission      file mode for new files
    |   locking         lock the file during each batch write
    |
    | Any destination:
    |   encrypt         encrypt every line with AES 256 GCM (needs security.encryption)
    |   hash_chain      add tamper evidence fields (needs security.integrity)
    |
    | Network destinations (azure_monitor, cloudwatch, datadog, elasticsearch,
    | splunk, loki, http) also accept:
    |   timeout             seconds per request (default 5)
    |   connect_timeout     seconds to connect (default 2)
    |   compress            gzip request bodies over 1 KB
    |   retry               attempts, base_delay_ms, max_delay_ms
    |   circuit             threshold (failed batches before pausing), cooldown (seconds)
    |   ca_file             CA bundle to trust, for a server with a private certificate authority
    |
    | Only destinations a channel uses are checked, so unused ones below can
    | stay unconfigured.
    |
    */

    'destinations' => [
        'local' => [
            'driver' => 'file',
            'path' => storage_path('logs/logward.log'),
            'rotation' => env('LOGWARD_FILE_ROTATION', 'daily'),
            'retention_days' => (int) env('LOGWARD_FILE_RETENTION_DAYS', 14),
            'permission' => 0640,
            'locking' => true,
            'encrypt' => env('LOGWARD_FILE_ENCRYPT', false),
            'hash_chain' => env('LOGWARD_FILE_HASH_CHAIN', false),
        ],

        // Azure Monitor Logs, through the Logs Ingestion API. See the README for the DCR setup.
        'azure' => [
            'driver' => 'azure_monitor',
            'endpoint' => env('LOGWARD_AZURE_ENDPOINT'),          // DCR logs ingestion endpoint or DCE URL
            'rule_id' => env('LOGWARD_AZURE_RULE_ID'),            // DCR immutable id, dcr-...
            'stream' => env('LOGWARD_AZURE_STREAM', 'Custom-LogwardLogs'),
            'auth' => env('LOGWARD_AZURE_AUTH', 'client_secret'), // client_secret or managed_identity
            'tenant_id' => env('LOGWARD_AZURE_TENANT_ID'),
            'client_id' => env('LOGWARD_AZURE_CLIENT_ID'),        // also picks a user assigned managed identity
            'client_secret' => env('LOGWARD_AZURE_CLIENT_SECRET'),
            'authority_host' => env('LOGWARD_AZURE_AUTHORITY_HOST', 'https://login.microsoftonline.com'),
            'audience' => env('LOGWARD_AZURE_AUDIENCE', 'https://monitor.azure.com'),
        ],

        // Amazon CloudWatch Logs, through PutLogEvents. Without key and secret,
        // credentials come from the AWS SDK's default chain (roles, profiles, SSO),
        // which needs aws/aws-sdk-php installed.
        'cloudwatch' => [
            'driver' => 'cloudwatch',
            'region' => env('LOGWARD_CLOUDWATCH_REGION', env('AWS_DEFAULT_REGION')),
            'group' => env('LOGWARD_CLOUDWATCH_GROUP'),                 // /laravel/shop
            'stream' => env('LOGWARD_CLOUDWATCH_STREAM', '{host}'),     // {host} and {date} are filled in
            'create_stream' => true,
            'create_group' => env('LOGWARD_CLOUDWATCH_CREATE_GROUP', false),
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'token' => env('AWS_SESSION_TOKEN'),
        ],

        // Datadog, through the HTTP logs intake (API v2).
        'datadog' => [
            'driver' => 'datadog',
            'api_key' => env('LOGWARD_DATADOG_API_KEY'),
            'site' => env('LOGWARD_DATADOG_SITE', 'datadoghq.com'),
            'service' => env('LOGWARD_DATADOG_SERVICE', env('APP_NAME')),
            'source' => 'laravel',
            'tags' => env('LOGWARD_DATADOG_TAGS'),                // "env:production,team:payments"
            'hostname' => env('LOGWARD_DATADOG_HOSTNAME'),        // defaults to the server host name
        ],

        // Elasticsearch or OpenSearch, through the bulk API.
        'elasticsearch' => [
            'driver' => 'elasticsearch',                                  // or opensearch
            'url' => env('LOGWARD_ELASTICSEARCH_URL'),                    // https://my-deployment.es.us-east-1.aws.elastic.cloud
            'allow_http' => env('LOGWARD_ELASTICSEARCH_ALLOW_HTTP', false),
            'index' => env('LOGWARD_ELASTICSEARCH_INDEX', 'logs-laravel-default'),
            'pipeline' => env('LOGWARD_ELASTICSEARCH_PIPELINE'),          // optional ingest pipeline
            'api_key' => env('LOGWARD_ELASTICSEARCH_API_KEY'),            // the encoded API key
            'username' => env('LOGWARD_ELASTICSEARCH_USERNAME'),          // or basic auth
            'password' => env('LOGWARD_ELASTICSEARCH_PASSWORD'),
        ],

        // Splunk, through the HTTP Event Collector.
        'splunk' => [
            'driver' => 'splunk',
            'url' => env('LOGWARD_SPLUNK_URL'),                     // https://splunk.example.com:8088
            'token' => env('LOGWARD_SPLUNK_TOKEN'),                 // the HEC token
            'index' => env('LOGWARD_SPLUNK_INDEX'),                 // null uses the token's default index
            'source' => env('LOGWARD_SPLUNK_SOURCE', 'laravel'),
            'sourcetype' => env('LOGWARD_SPLUNK_SOURCETYPE', '_json'),
            'host' => env('LOGWARD_SPLUNK_HOST'),                   // defaults to the server host name
            'indexed_fields' => env('LOGWARD_SPLUNK_INDEXED_FIELDS'), // "request_id,trace_id"
            'ca_file' => env('LOGWARD_SPLUNK_CA_FILE'),             // CA bundle for a private certificate
        ],

        // Grafana Loki, self hosted or Grafana Cloud, through the push API.
        'loki' => [
            'driver' => 'loki',
            'url' => env('LOGWARD_LOKI_URL'),                       // https://logs-prod-012.grafana.net or http://loki:3100
            'allow_http' => env('LOGWARD_LOKI_ALLOW_HTTP', false),  // plain http to a host on your private network
            'labels' => [
                'app' => env('APP_NAME', 'laravel'),
                'env' => env('APP_ENV', 'production'),
            ],
            'dynamic_labels' => ['level', 'channel'],
            'structured_metadata' => env('LOGWARD_LOKI_METADATA'),  // "request_id,trace_id,span_id" (Loki 3)
            'tenant' => env('LOGWARD_LOKI_TENANT'),                 // X-Scope-OrgID for multi tenant Loki
            'username' => env('LOGWARD_LOKI_USERNAME'),             // Grafana Cloud: the stack's user id
            'password' => env('LOGWARD_LOKI_PASSWORD'),             // Grafana Cloud: an access policy token
            'token' => env('LOGWARD_LOKI_TOKEN'),                   // or a bearer token, for a proxy in front of Loki
        ],

        // Any HTTP endpoint: a collector, SIEM or webhook.
        'http' => [
            'driver' => 'http',
            'url' => env('LOGWARD_HTTP_URL'),
            'format' => env('LOGWARD_HTTP_FORMAT', 'ndjson'),     // ndjson or json
            'headers' => [],
            'signing_secret' => env('LOGWARD_HTTP_SIGNING_SECRET'),
            'compress' => false,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Network safety and shared state
    |--------------------------------------------------------------------------
    |
    | allowed_hosts  When set, every network destination must point to one of
    |                these hosts. "*.example.com" matches subdomains. A list
    |                or a comma separated string.
    |
    | state_store    Cache store that holds Azure tokens and circuit breaker
    |                state, shared by all PHP workers. Null uses the default
    |                cache store; "memory" keeps it in each process only.
    |
    */

    'allowed_hosts' => env('LOGWARD_ALLOWED_HOSTS'),

    'state_store' => env('LOGWARD_STATE_STORE'),

    /*
    |--------------------------------------------------------------------------
    | Spool
    |--------------------------------------------------------------------------
    |
    | Used by channels with delivery "spool". Batches wait in this directory
    | until "php artisan logward:ship" sends them.
    |
    | min_free_mb         stop spooling (use the fallback file) below this much free disk
    | ship_batch_records  most records the shipper sends per request cycle
    | encrypt             encrypt spool files at rest (needs LOGWARD_ENCRYPTION_KEY)
    |
    */

    'spool' => [
        'path' => env('LOGWARD_SPOOL_PATH', storage_path('logward/spool')),
        'min_free_mb' => (int) env('LOGWARD_SPOOL_MIN_FREE_MB', 512),
        'ship_batch_records' => 1000,
        'encrypt' => env('LOGWARD_SPOOL_ENCRYPT', false),
    ],

    /*
    |--------------------------------------------------------------------------
    | Scheduled replay
    |--------------------------------------------------------------------------
    |
    | With schedule on, Laravel's scheduler runs
    | "logward:replay --all --delete-after" every every_minutes minutes, so
    | fallback files drain on their own once destinations recover. Needs the
    | scheduler running (php artisan schedule:work, or the usual cron entry).
    |
    */

    'replay' => [
        'schedule' => env('LOGWARD_REPLAY_SCHEDULE', false),
        'every_minutes' => (int) env('LOGWARD_REPLAY_EVERY_MINUTES', 5),
    ],

    /*
    |--------------------------------------------------------------------------
    | Request correlation
    |--------------------------------------------------------------------------
    |
    | When enabled, each request gets a request id, and these fields are put
    | in Laravel's Context: they appear in the "extra" of every record, on
    | every channel, and travel into queued jobs the request dispatches.
    |
    | header            incoming request id header, echoed on the response
    | trust_header      reuse a valid incoming id instead of generating one
    | response_header   send the request id back on the response
    | route             add the route name, or method and URI pattern
    | user              hash: keyed hash of the user id (needs APP_KEY)
    |                   id: the user id itself; false: leave users out
    | trace             add trace ids from OpenTelemetry or a traceparent header
    |
    */

    'correlation' => [
        'enabled' => env('LOGWARD_CORRELATION', false),
        'header' => env('LOGWARD_REQUEST_ID_HEADER', 'X-Request-Id'),
        'trust_header' => env('LOGWARD_TRUST_REQUEST_ID', true),
        'response_header' => true,
        'route' => true,
        'user' => env('LOGWARD_CORRELATION_USER', 'hash'),
        'trace' => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | Security keys
    |--------------------------------------------------------------------------
    |
    | Keys are 32 random bytes written as "base64:...". Create one with:
    |
    |     php artisan logward:key --type=encryption
    |     php artisan logward:key --type=integrity
    |
    | Encryption and integrity use separate keys, and neither falls back to
    | APP_KEY, so rotating APP_KEY can never make old logs unreadable.
    |
    | To rotate, give the new key a new key_id and move the old key into
    | previous_keys as "oldid:base64:...". Several entries are comma separated.
    | Old lines stay readable as long as their key is listed.
    |
    */

    'security' => [
        'encryption' => [
            'key_id' => env('LOGWARD_ENCRYPTION_KEY_ID', 'k1'),
            'key' => env('LOGWARD_ENCRYPTION_KEY'),
            'previous_keys' => env('LOGWARD_ENCRYPTION_PREVIOUS_KEYS'),
        ],
        'integrity' => [
            'key_id' => env('LOGWARD_INTEGRITY_KEY_ID', 'i1'),
            'key' => env('LOGWARD_INTEGRITY_KEY'),
            'previous_keys' => env('LOGWARD_INTEGRITY_PREVIOUS_KEYS'),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Channels
    |--------------------------------------------------------------------------
    |
    | A channel ties a profile, PII settings and destinations together.
    |
    | level         minimum level; the logging.php "level" wins when set
    | pii           true or false to override pii.enabled, null to inherit
    | buffer        batch_size and batch_bytes flush the buffer when reached;
    |               flush_interval (seconds) flushes on the next record once elapsed.
    |               Buffers are also flushed at the end of every request, job
    |               and Octane tick.
    | delivery      direct: send from the PHP process (default)
    |               queue: push batches to a Laravel queue (see "queue")
    |               spool: write batches to disk; run "php artisan logward:ship"
    |               Local file destinations are always written directly.
    | queue         connection, queue, tries and backoff (seconds) for queue delivery
    | sampling      share of records kept per level, e.g. ['debug' => 0.1]
    | rate_limit    most records per second (0 for no limit)
    | rate_limit_scope  process: counted in each PHP process (default)
    |               shared: counted across all workers through the state store
    | dedupe        fold runs of identical records into one plus a count
    | fallback      where failed batches are kept; "{destination}" gives each
    |               destination its own file; false to only use error_log.
    |               encrypt writes them encrypted to "<path>.enc" instead
    |               (needs LOGWARD_ENCRYPTION_KEY)
    | context       static fields added to every record's extra
    | include_host  add the server host name, resolved at runtime
    | processors    invokable classes run before profile trimming and redaction
    |
    */

    'channels' => [
        'production' => [
            'level' => env('LOGWARD_LEVEL', 'debug'),
            'profile' => env('LOGWARD_PROFILE', 'standard'),
            'pii' => null,
            'destinations' => ['local'],
            'buffer' => [
                'batch_size' => (int) env('LOGWARD_BATCH_SIZE', 100),
                'batch_bytes' => (int) env('LOGWARD_BATCH_BYTES', 262144),
                'flush_interval' => (float) env('LOGWARD_FLUSH_INTERVAL', 2),
            ],
            'delivery' => env('LOGWARD_DELIVERY', 'direct'),
            'queue' => [
                'connection' => env('LOGWARD_QUEUE_CONNECTION'),
                'queue' => env('LOGWARD_QUEUE'),
                'tries' => 5,
                'backoff' => [5, 30, 120, 300],
            ],
            'sampling' => [],
            'rate_limit' => (int) env('LOGWARD_RATE_LIMIT', 0),
            'rate_limit_scope' => env('LOGWARD_RATE_LIMIT_SCOPE', 'process'),
            'dedupe' => env('LOGWARD_DEDUPE', false),
            'fallback' => [
                'path' => storage_path('logs/logward-fallback-{destination}.log'),
                'encrypt' => env('LOGWARD_FALLBACK_ENCRYPT', false),
            ],
            'context' => [
                'app' => env('APP_NAME', 'laravel'),
                'env' => env('APP_ENV', 'production'),
            ],
            'include_host' => true,
            'processors' => [],
        ],
    ],

];
