# Destinations

Setup guides for every built in destination. For every config key, see [configuration.md](configuration.md).

* [Choosing destinations](#choosing-destinations)
* [Azure Monitor Logs](#azure-monitor-logs)
* [Amazon CloudWatch Logs](#amazon-cloudwatch-logs)
* [Datadog](#datadog)
* [Elasticsearch and OpenSearch](#elasticsearch-and-opensearch)
* [Splunk](#splunk)
* [Grafana Loki](#grafana-loki)
* [Any HTTP endpoint](#any-http-endpoint)
* [Writing your own destination](#writing-your-own-destination)

## Choosing destinations

Add the destination to a channel in `config/logward.php`:

```php
'channels' => [
    'production' => [
        'destinations' => ['local', 'azure'],   // or 'cloudwatch', 'datadog', 'elasticsearch', 'splunk', 'loki', 'http'
        // ...
    ],
],
```

A channel can send to several destinations at once. Each has its own buffer, retries and circuit breaker, so one slow service never holds up the others.

## Azure Monitor Logs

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

The last three columns lift the [request correlation](../README.md#request-correlation) ids out of `Extra`, so you can filter and join on them. If Application Insights uses the same workspace, `TraceId` holds the same W3C trace id as its `OperationId` column, so a query can join your logs to `AppRequests` and `AppDependencies` on it. Leave the columns out if you do not use correlation.

Tokens are cached in your cache store and shared by all workers, and renewed five minutes before they expire. For Azure Government or Azure operated by 21Vianet, set `LOGWARD_AZURE_AUTHORITY_HOST` and `LOGWARD_AZURE_AUDIENCE` for that cloud.

Azure limits each call to 1 MB and each DCR to 12,000 requests and 2 GB per minute. Logward keeps every call under 1 MB and gzips it, and backs off when Azure asks it to.

## Amazon CloudWatch Logs

> Built to AWS's documented PutLogEvents API and covered by automated tests (the request signing is checked against Amazon's own signer), but not yet verified against a live AWS account. Please [report how it goes](https://github.com/farjadtahir/logward/issues/new?template=live_test_report.yml).

```dotenv
LOGWARD_CLOUDWATCH_REGION=eu-west-1
LOGWARD_CLOUDWATCH_GROUP=/laravel/shop
LOGWARD_CLOUDWATCH_STREAM={host}          # one stream per server; {date} is also available
```

**Credentials.** With `AWS_ACCESS_KEY_ID` and `AWS_SECRET_ACCESS_KEY` set (and `AWS_SESSION_TOKEN` for temporary keys), Logward uses them. Without them, it uses the AWS SDK for PHP's default credential chain, which covers EC2 instance roles, ECS task roles, EKS service accounts, profiles and SSO. That needs the SDK, which many Laravel apps on AWS already have for S3 or SQS:

```bash
composer require aws/aws-sdk-php
```

Credentials from a role are kept until five minutes before they expire, and fetched again at once if AWS reports them expired.

**Permissions.** The credentials need these actions on the log group:

```json
{
  "Version": "2012-10-17",
  "Statement": [{
    "Effect": "Allow",
    "Action": ["logs:PutLogEvents", "logs:CreateLogStream"],
    "Resource": "arn:aws:logs:eu-west-1:123456789012:log-group:/laravel/shop:*"
  }]
}
```

Add `logs:CreateLogGroup` if you set `LOGWARD_CLOUDWATCH_CREATE_GROUP=true`; otherwise create the group yourself, which also lets you set its retention.

Each record becomes one log event with the record as its message, so CloudWatch Logs Insights reads every field:

```
fields @timestamp, level, message, extra.request_id
| filter level = "error"
| sort @timestamp desc
```

How the API's rules are handled:

* Events are sorted by time and batches never span more than 24 hours, as PutLogEvents requires. Batches stay under its 1 MiB and 10,000 event limits.
* A missing log stream is created and the batch sent again; the log group too, when allowed.
* CloudWatch reports most errors as HTTP 400, so Logward reads the error type instead: throttling is retried later, expired credentials are fetched again once, an invalid request is refused, and bad or missing permissions keep the batch waiting until the config is fixed.
* Events CloudWatch skips as too old (beyond 14 days or the group's retention) or too new (more than 2 hours ahead) are reported as refused, and the rest of the batch is kept.

For AWS China or a VPC endpoint, set `endpoint` in the destination's config.

## Datadog

> Built to Datadog's documented API and covered by automated tests, but not yet verified against a live Datadog account. Please [report how it goes](https://github.com/farjadtahir/logward/issues/new?template=live_test_report.yml).

```dotenv
LOGWARD_DATADOG_API_KEY=...
LOGWARD_DATADOG_SITE=datadoghq.eu        # datadoghq.com, us3.datadoghq.com, us5.datadoghq.com, ap1.datadoghq.com...
LOGWARD_DATADOG_SERVICE=shop
LOGWARD_DATADOG_TAGS=env:production,team:payments
```

Records arrive with `ddsource`, `service`, `hostname` and `ddtags` set. Records with an OpenTelemetry trace id from [request correlation](../README.md#request-correlation) also get `dd.trace_id` and `dd.span_id`, in the format Datadog documents for OpenTelemetry ids (the low 64 bits as an unsigned decimal), so Datadog links them to their trace. A trace id taken from a `traceparent` header links to the trace; only a span from the OpenTelemetry API links to a span. Datadog reads Logward's `level` as the log status and `timestamp` as the log date by default, so no pipeline setup is needed. Requests stay within Datadog's limits of 5 MB and 1,000 logs, and are gzipped.

## Elasticsearch and OpenSearch

> Verified against Elasticsearch 9.3.2 on 4 December 2026 with [`tools/live/run-local.sh`](live-testing.md#loki-and-elasticsearch-on-your-machine): records, `@timestamp`, data streams and per document failures all behaved as described here. OpenSearch is not yet verified; please [report how it goes](https://github.com/farjadtahir/logward/issues/new?template=live_test_report.yml).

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

## Splunk

> Built to Splunk's documented HTTP Event Collector API and covered by automated tests, but not yet verified against a live Splunk instance. Please [report how it goes](https://github.com/farjadtahir/logward/issues/new?template=live_test_report.yml).

Create an HTTP Event Collector token in Splunk (Settings, Data inputs, HTTP Event Collector), with indexer acknowledgment turned off, then:

```dotenv
LOGWARD_SPLUNK_URL=https://splunk.example.com:8088
LOGWARD_SPLUNK_TOKEN=00000000-0000-0000-0000-000000000000
LOGWARD_SPLUNK_INDEX=main                # optional; must be allowed for the token
```

Each record becomes one event, with the record itself as the event and its own time. `host`, `source` (`laravel`) and `sourcetype` (`_json`) are set on every event, so Splunk extracts the JSON fields at search time:

```
index=main sourcetype=_json level=error | stats count by channel
```

To filter fast on request and trace ids, send them as indexed fields:

```dotenv
LOGWARD_SPLUNK_INDEXED_FIELDS=request_id,trace_id
```

```
index=main request_id::01938c2a-7f5e-7d41-9b3a-5c2e8f1a0b6d
```

When one event in a batch is refused for its content, HEC stores the events before it and reports its position. Logward sets only that event aside and sends the ones after it again, so one bad record does not cost the rest of the batch. Errors that concern every event, such as an index the token may not write to, refuse the batch as a whole.

**Certificates.** HEC on Splunk Enterprise often uses Splunk's own default certificate, which is not issued for your host name, so Logward's certificate check fails against it. Install a certificate for the HEC host name instead. If it is signed by your own certificate authority, point `ca_file` at that authority's certificate:

```dotenv
LOGWARD_SPLUNK_CA_FILE=/etc/ssl/certs/company-root-ca.pem
```

Indexer acknowledgment is not supported: with it on, HEC asks for a channel id that Logward does not send.

## Grafana Loki

> Verified against the `grafana/loki:latest` image on 4 December 2026 with [`tools/live/run-local.sh`](live-testing.md#loki-and-elasticsearch-on-your-machine): records, labels, `| json` and structured metadata all behaved as described here. Grafana Cloud is not yet verified; please [report how it goes](https://github.com/farjadtahir/logward/issues/new?template=live_test_report.yml).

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

## Any HTTP endpoint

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

## Writing your own destination

Register a driver in a service provider, then reference it in `destinations`:

```php
use Logward\Destinations\DestinationRegistry;

public function boot(DestinationRegistry $destinations): void
{
    $destinations->extend('kafka', fn (string $name, array $config) => new KafkaDestination($name, $config));
}
```

Your class implements `Logward\Contracts\Destination`, which has three methods: `name()`, `send(array $lines)` and `close()`. Throw `Logward\Exceptions\DestinationException` on failure and Logward will move the batch to the fallback file.
