<?php

declare(strict_types=1);

use Illuminate\Auth\GenericUser;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Routing\Route as RouteDefinition;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Logward\Channel\LogwardChannelFactory;
use Logward\LogwardServiceProvider;

/**
 * Sends the "secure" channel to a temp file with the given correlation
 * settings, then boots the provider again so its middleware and listeners
 * see them (they are only added when correlation is on at boot).
 *
 * @param  array<string, mixed>  $correlation
 * @param  array<string, mixed>  $channel
 * @return string The log file.
 */
function useCorrelation(array $correlation = ['enabled' => true], array $channel = []): string
{
    $path = logwardTempDir().'/secure.log';

    config()->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    config()->set('logward', logwardConfig($path, ['correlation' => $correlation, 'channels' => ['production' => $channel]]));
    config()->set('logging.channels.secure', ['driver' => 'logward', 'channel' => 'production', 'level' => 'info']);

    app()->register(LogwardServiceProvider::class, true);

    return $path;
}

/**
 * A route that writes one record to the "secure" channel.
 */
function loggingRoute(string $uri): RouteDefinition
{
    return Route::get($uri, static function (): string {
        Log::channel('secure')->info('handled');

        return 'ok';
    });
}

/**
 * The extra of every record written so far.
 *
 * @return list<array<string, mixed>>
 */
function correlationExtras(string $path): array
{
    app(LogwardChannelFactory::class)->flushAll();

    $lines = array_filter(explode("\n", (string) file_get_contents($path)));

    return array_values(array_map(
        static fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR)['extra'] ?? [],
        $lines,
    ));
}

it('adds the request id, route and trace to records and echoes the id', function (): void {
    $path = useCorrelation();
    loggingRoute('/orders/{order}')->name('orders.show');

    $this->get('/orders/5', ['X-Request-Id' => 'req-123', 'traceparent' => '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01'])
        ->assertOk()
        ->assertHeader('X-Request-Id', 'req-123');

    expect(correlationExtras($path)[0])->toMatchArray([
        'request_id' => 'req-123',
        'route' => 'orders.show',
        'trace_id' => '4bf92f3577b34da6a3ce929d0e0e4736',
        'parent_span_id' => '00f067aa0ba902b7',
    ]);
});

it('generates a request id when the incoming one is missing or invalid', function (): void {
    $path = useCorrelation();
    loggingRoute('/ping');

    $response = $this->get('/ping', ['X-Request-Id' => 'not valid!']);
    $requestId = $response->headers->get('X-Request-Id');

    expect($requestId)->toMatch('/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[0-9a-f]{4}-[0-9a-f]{12}$/')
        ->and(correlationExtras($path)[0])->toMatchArray(['request_id' => $requestId, 'route' => 'GET ping']);
});

it('ignores incoming request ids when the header is not trusted', function (): void {
    $path = useCorrelation(['enabled' => true, 'trust_header' => false, 'response_header' => false]);
    loggingRoute('/ping');

    $this->get('/ping', ['X-Request-Id' => 'req-123'])->assertHeaderMissing('X-Request-Id');

    expect(correlationExtras($path)[0]['request_id'])->not->toBe('req-123');
});

it('keeps a request id the application set first', function (): void {
    $path = useCorrelation();
    loggingRoute('/ping');
    Context::add('request_id', 'set-by-app');

    $this->get('/ping', ['X-Request-Id' => 'req-123'])->assertHeader('X-Request-Id', 'set-by-app');

    expect(correlationExtras($path)[0]['request_id'])->toBe('set-by-app');
});

it('records a keyed hash of the user from the session guard', function (): void {
    $path = useCorrelation();
    loggingRoute('/me');

    $this->actingAs(new GenericUser(['id' => 42]))->get('/me')->assertOk();

    $expected = substr(hash_hmac('sha256', 'logward-user:42', (string) config('app.key')), 0, 16);

    expect(correlationExtras($path)[0]['user_hash'])->toBe($expected)
        ->and(Context::get('user_hash'))->toBe($expected);
});

it('records users of request guards, which fire no Authenticated event', function (): void {
    $path = useCorrelation(['enabled' => true, 'user' => 'id']);
    Auth::viaRequest('test-token', static fn (): GenericUser => new GenericUser(['id' => 7]));
    config()->set('auth.guards.api', ['driver' => 'test-token']);
    loggingRoute('/api/me')->middleware(Authenticate::class.':api');

    $this->get('/api/me')->assertOk();

    expect(correlationExtras($path)[0]['user_id'])->toBe(7)
        ->and(Context::get('user_id'))->toBe(7);
});

it('keeps correlation fields in a profile that drops extra', function (): void {
    $path = useCorrelation(channel: ['profile' => 'minimal']);
    loggingRoute('/ping');

    $this->get('/ping', ['X-Request-Id' => 'req-1']);

    expect(correlationExtras($path)[0])->toBe(['request_id' => 'req-1', 'route' => 'GET ping']);
});

it('adds nothing when correlation is off', function (): void {
    $path = useCorrelation(['enabled' => false]);
    loggingRoute('/ping');

    $this->get('/ping', ['X-Request-Id' => 'req-1'])->assertHeaderMissing('X-Request-Id');

    expect(correlationExtras($path)[0])->toBe(['app' => 'testing']);
});
