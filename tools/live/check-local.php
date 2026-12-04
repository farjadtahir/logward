<?php

declare(strict_types=1);

/**
 * Sends records through Logward's Loki and Elasticsearch destinations to
 * real servers and reads them back. Run through run-local.sh, which starts
 * the servers in Docker. Exits with 1 if any check fails.
 *
 * Besides "records arrive intact", it records how each server treats a
 * partly invalid batch, which the README describes and the automated tests
 * can only simulate.
 */

require __DIR__.'/../../vendor/autoload.php';

use Logward\Destinations\ElasticsearchDestination;
use Logward\Destinations\LokiDestination;
use Logward\Exceptions\DestinationException;
use Logward\Formatters\JsonLinesFormatter;
use Logward\State\MemoryStore;
use Logward\Transport\HttpDependencies;
use Monolog\Level;
use Monolog\LogRecord;

const LOKI = 'http://localhost:3100';
const ELASTIC = 'http://localhost:9200';

$run = 'run'.bin2hex(random_bytes(6));
$failures = 0;
$formatter = new JsonLinesFormatter;
$http = new HttpDependencies(new MemoryStore);

echo "\nRun id: {$run}\n";

/**
 * A record line exactly as Logward's formatter writes it.
 *
 * @param  array<string, mixed>  $context
 * @param  array<string, mixed>  $extra
 */
function line(JsonLinesFormatter $formatter, string $message, Level $level = Level::Info, array $context = [], array $extra = [], string $time = 'now'): string
{
    return $formatter->format(new LogRecord(new DateTimeImmutable($time, new DateTimeZone('UTC')), 'production', $level, $message, $context, $extra));
}

function check(string $name, bool $passed, string $detail = ''): void
{
    global $failures;

    echo ($passed ? '  PASS  ' : '  FAIL  ').$name.($detail === '' ? '' : "\n          {$detail}")."\n";

    if (! $passed) {
        $failures++;
    }
}

function note(string $text): void
{
    echo "  NOTE  {$text}\n";
}

/**
 * @return array<mixed>
 */
function http(string $method, string $url, ?string $body = null): array
{
    $context = stream_context_create(['http' => [
        'method' => $method,
        'header' => "Content-Type: application/json\r\n",
        'content' => $body ?? '',
        'ignore_errors' => true,
        'timeout' => 10,
    ]]);

    $response = file_get_contents($url, false, $context);
    $decoded = is_string($response) ? json_decode($response, true) : null;

    return is_array($decoded) ? $decoded : [];
}

/**
 * Retries a read until it returns something, as both servers index asynchronously.
 *
 * @param  callable(): int  $count
 */
function eventually(callable $count, int $expected): int
{
    $seen = 0;

    for ($i = 0; $i < 15; $i++) {
        $seen = $count();

        if ($seen >= $expected) {
            return $seen;
        }

        usleep(700_000);
    }

    return $seen;
}

// ---------------------------------------------------------------- Loki

echo "\nLoki\n";

$loki = LokiDestination::fromConfig('loki', [
    'url' => LOKI,
    'labels' => ['app' => 'logward-live'],
    'structured_metadata' => ['request_id'],
    'retry' => ['attempts' => 1],
], $http);

$lokiCount = static function (string $query): int {
    $result = http('GET', LOKI.'/loki/api/v1/query_range?'.http_build_query([
        'query' => $query,
        'start' => (string) ((time() - 3600) * 1_000_000_000),
        'limit' => 100,
    ]));
    $count = 0;

    foreach ($result['data']['result'] ?? [] as $stream) {
        $count += count($stream['values'] ?? []);
    }

    return $count;
};

try {
    $loki->send([
        line($formatter, "first {$run}", extra: ['request_id' => $run]),
        line($formatter, "boom {$run}", Level::Error, ['order_id' => 42], ['request_id' => $run]),
        line($formatter, "second {$run}", extra: ['request_id' => $run]),
    ]);
    check('push accepted', true);
} catch (DestinationException $error) {
    check('push accepted', false, $error->getMessage());
}

$all = eventually(static fn (): int => $lokiCount("{app=\"logward-live\"} |= \"{$run}\""), 3);
check('3 records stored', $all === 3, "found {$all}");

$errors = $lokiCount("{app=\"logward-live\", level=\"error\"} |= \"{$run}\" | json | context_order_id=\"42\"");
check('level label and | json fields work', $errors === 1, "found {$errors} error record(s) with context.order_id 42");

$byMetadata = $lokiCount("{app=\"logward-live\"} | request_id=\"{$run}\"");
check('structured metadata filter works', $byMetadata === 3, "found {$byMetadata}");

// A push with one entry older than Loki's limit (one week by default) and one valid entry.
$old = line($formatter, "too old {$run}", time: '-30 days');
$valid = line($formatter, "valid next to old {$run}");

try {
    $loki->send([$old, $valid]);
    note('Loki accepted a push containing a 30 day old entry; it may be configured to allow old entries.');
} catch (DestinationException $error) {
    $kept = eventually(static fn (): int => $lokiCount("{app=\"logward-live\"} |= \"valid next to old {$run}\""), 1);
    note("Loki refused the push ({$error->getMessage()}).");
    note($kept === 1
        ? 'It still stored the valid entry: the README known limit (replay can store it twice) is confirmed.'
        : 'It did not store the valid entry: the whole push was refused, so the README known limit can be removed.');
}

// ---------------------------------------------------------------- Elasticsearch

echo "\nElasticsearch\n";

$stream = 'logs-logward-live';
$elastic = ElasticsearchDestination::fromConfig('elasticsearch', [
    'url' => ELASTIC,
    'index' => $stream,
    'retry' => ['attempts' => 1],
], $http);

try {
    $elastic->send([
        line($formatter, "first {$run}"),
        line($formatter, "boom {$run}", Level::Error, ['order_id' => 42]),
        line($formatter, "second {$run}"),
    ]);
    check('bulk accepted', true);
} catch (DestinationException $error) {
    check('bulk accepted', false, $error->getMessage());
}

$search = static function (string $index, string $text): array {
    http('POST', ELASTIC."/{$index}/_refresh");

    return http('POST', ELASTIC."/{$index}/_search", (string) json_encode([
        'size' => 50,
        'query' => ['match_phrase' => ['message' => $text]],
    ]));
};

$hits = eventually(static fn (): int => count($search($stream, $run)['hits']['hits'] ?? []), 3);
check('3 records stored', $hits === 3, "found {$hits}");

$documents = array_column($search($stream, $run)['hits']['hits'] ?? [], '_source');
$withTimestamp = count(array_filter($documents, static fn (array $doc): bool => isset($doc['@timestamp']) && ! isset($doc['timestamp'])));
check('timestamp stored as @timestamp', $withTimestamp === count($documents) && $documents !== [], "{$withTimestamp} of ".count($documents));

$dataStream = http('GET', ELASTIC."/_data_stream/{$stream}");
check('index became a data stream', ($dataStream['data_streams'][0]['name'] ?? null) === $stream);

// A plain index with default dynamic mapping, where a type conflict is refused per document.
$index = 'logward-live-'.$run;

try {
    $elastic2 = ElasticsearchDestination::fromConfig('elasticsearch', ['url' => ELASTIC, 'index' => $index, 'retry' => ['attempts' => 1]], $http);
    $elastic2->send([line($formatter, "string user {$run}", context: ['user' => 'jane'])]);

    $conflict = line($formatter, "object user {$run}", context: ['user' => ['id' => 1]]);
    $fine = line($formatter, "fine {$run}", context: ['order_id' => 7]);
    $elastic2->send([$conflict, $fine]);

    check('mapping conflict reported', false, 'the conflicting document was accepted; Elasticsearch did not refuse it');
} catch (DestinationException $error) {
    $failed = $error->failedLines();
    check('mapping conflict reported for that document only', $failed === [$conflict], 'failed lines: '.count($failed ?? []).'; '.$error->getMessage());
    check('mapping conflict counted as refused, not retryable', $error->isRejected() && ! $error->isRetryable());

    $stored = eventually(static fn (): int => count($search($index, "fine {$run}")['hits']['hits'] ?? []), 1);
    check('the valid document in the same batch was stored', $stored === 1, "found {$stored}");
}

http('DELETE', ELASTIC."/{$index}");

echo "\n".($failures === 0 ? 'All checks passed.' : "{$failures} check(s) failed.")."\n";

exit($failures === 0 ? 0 : 1);
