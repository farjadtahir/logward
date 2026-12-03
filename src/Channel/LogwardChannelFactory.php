<?php

declare(strict_types=1);

namespace Logward\Channel;

use DateTimeZone;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use Logward\Config\ChannelSettings;
use Logward\Config\ConfigCompiler;
use Logward\Destinations\DestinationRegistry;
use Logward\Exceptions\ConfigurationException;
use Logward\Formatters\JsonLinesFormatter;
use Logward\Handlers\DestinationBuffer;
use Logward\Handlers\LogwardHandler;
use Logward\Processors\ContextProcessor;
use Logward\Processors\DetailProfileProcessor;
use Logward\Processors\ProcessorPipeline;
use Logward\Processors\RedactionProcessor;
use Logward\Redaction\Redactor;
use Logward\Security\DestinationSecurity;
use Logward\Support\FallbackWriter;
use Monolog\Logger;
use Monolog\LogRecord;
use WeakMap;

/**
 * Builds a Monolog logger for a logging.php channel that uses driver "logward".
 *
 * Laravel caches each channel after the first call, so everything here runs
 * once per channel per process. The factory also remembers the handlers it
 * created so the service provider can flush them all at the end of a
 * request, a queued job or an Octane tick.
 */
final class LogwardChannelFactory
{
    /** @var WeakMap<LogwardHandler, true> */
    private WeakMap $handlers;

    public function __construct(
        private readonly Container $app,
        private readonly DestinationRegistry $destinations,
    ) {
        $this->handlers = new WeakMap;
    }

    /**
     * @param  array<mixed>  $config  The channel entry from config/logging.php.
     *
     * @throws ConfigurationException
     */
    public function __invoke(array $config): Logger
    {
        $settings = $this->compiler()->compile($config);
        $fallback = new FallbackWriter($settings->fallbackPath);

        $buffers = [];

        foreach ($settings->destinations as $name => $destinationConfig) {
            $buffers[] = new DestinationBuffer(
                $this->destinations->make($name, $destinationConfig),
                $settings->buffer,
                $fallback,
                ($settings->security[$name] ?? new DestinationSecurity)->transformers(),
            );
        }

        $handler = new LogwardHandler($buffers, $fallback, $settings->level);
        $handler->setFormatter(new JsonLinesFormatter);
        $handler->pushProcessor($this->pipeline($settings));

        $this->handlers[$handler] = true;

        $name = $config['name'] ?? $settings->name;

        return new Logger(is_string($name) ? $name : $settings->name, [$handler], [], new DateTimeZone('UTC'));
    }

    /**
     * Flush every Logward channel created in this process. Never throws.
     */
    public function flushAll(): void
    {
        foreach ($this->handlers as $handler => $unused) {
            $handler->flush();
        }
    }

    /**
     * Order matters: static fields and custom processors first, so whatever
     * they add is still trimmed by the profile and cleaned by redaction,
     * which always runs last.
     */
    private function pipeline(ChannelSettings $settings): ProcessorPipeline
    {
        $processors = [];
        $fields = $settings->context;

        // Resolved per process, not in the config file, because a cached
        // config would otherwise bake in the host name of the build machine.
        if ($settings->includeHost && ! array_key_exists('host', $fields)) {
            $host = gethostname();
            $fields['host'] = $host === false ? null : $host;
        }

        if ($fields !== []) {
            $processors[] = new ContextProcessor($fields);
        }

        foreach ($settings->processors as $abstract) {
            $processors[] = $this->resolveProcessor($abstract, $settings->name);
        }

        $processors[] = new DetailProfileProcessor($settings->profile);

        if ($settings->redaction !== null) {
            $processors[] = new RedactionProcessor(new Redactor($settings->redaction));
        }

        return new ProcessorPipeline($processors);
    }

    /**
     * @return callable(LogRecord): LogRecord
     */
    private function resolveProcessor(string $abstract, string $channel): callable
    {
        $processor = $this->app->make($abstract);

        if (! is_callable($processor)) {
            throw ConfigurationException::invalidValue(
                "channels.{$channel}.processors",
                'a list of invokable processor classes',
                $processor,
            );
        }

        /** @var callable(LogRecord): LogRecord $processor */
        return $processor;
    }

    private function compiler(): ConfigCompiler
    {
        /** @var Repository $config */
        $config = $this->app->make('config');

        $logward = $config->get('logward', []);
        $appKey = $config->get('app.key');

        return new ConfigCompiler(
            is_array($logward) ? $logward : [],
            is_string($appKey) && $appKey !== '' ? $appKey : null,
            $this->defaultFallbackPath(),
        );
    }

    private function defaultFallbackPath(): ?string
    {
        return function_exists('storage_path') ? storage_path('logs/logward-fallback.log') : null;
    }
}
