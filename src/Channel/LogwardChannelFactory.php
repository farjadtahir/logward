<?php

declare(strict_types=1);

namespace Logward\Channel;

use DateTimeZone;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\Container\Container;
use Logward\Config\ChannelSettings;
use Logward\Config\DeliveryMode;
use Logward\Config\QueueSettings;
use Logward\Contracts\Destination;
use Logward\Contracts\StateStore;
use Logward\Correlation\CorrelationSettings;
use Logward\Correlation\RequestCorrelator;
use Logward\Delivery\DestinationResolver;
use Logward\Delivery\QueueDestination;
use Logward\Delivery\SpoolDestination;
use Logward\Destinations\DestinationRegistry;
use Logward\Exceptions\ConfigurationException;
use Logward\Formatters\JsonLinesFormatter;
use Logward\Handlers\DestinationBuffer;
use Logward\Handlers\LogwardHandler;
use Logward\Handlers\RecordGate;
use Logward\Processors\ContextProcessor;
use Logward\Processors\DetailProfileProcessor;
use Logward\Processors\ProcessorPipeline;
use Logward\Processors\RedactionProcessor;
use Logward\Processors\UserCorrelationProcessor;
use Logward\Redaction\Redactor;
use Logward\Security\DestinationSecurity;
use Logward\Security\LineEncrypter;
use Logward\Support\FallbackWriter;
use Logward\Testing\LogwardFake;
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

    /** Set by Logward::fake(): channels built from then on send to it. */
    private ?LogwardFake $fake = null;

    public function __construct(
        private readonly Container $app,
        private readonly DestinationRegistry $destinations,
        private readonly DestinationResolver $resolver,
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
        $settings = $this->resolver->compiler()->compile($config);
        $fallback = new FallbackWriter($settings->fallbackPath);

        $buffers = [];

        foreach ($settings->destinations as $name => $destinationConfig) {
            // A fake records plain lines: no delivery mode, encryption or hash chain.
            $buffers[] = $this->fake !== null
                ? new DestinationBuffer($this->fake->destination($settings->name, $name), $settings->buffer, $fallback)
                : new DestinationBuffer(
                    $this->destinationFor($settings, $name, $destinationConfig),
                    $settings->buffer,
                    $fallback,
                    ($settings->security[$name] ?? new DestinationSecurity)->transformers(),
                );
        }

        $handler = new LogwardHandler(
            $buffers,
            $fallback,
            $settings->level,
            gate: $settings->gate->isActive() ? $this->gate($settings) : null,
        );
        $handler->setFormatter(new JsonLinesFormatter);
        $handler->pushProcessor($this->pipeline($settings));

        $this->handlers[$handler] = true;

        $name = $config['name'] ?? $settings->name;

        return new Logger(is_string($name) ? $name : $settings->name, [$handler], [], new DateTimeZone('UTC'));
    }

    /**
     * Send channels built from now on to a fake instead of their real
     * destinations. Used by Logward::fake().
     */
    public function fake(LogwardFake $fake): void
    {
        $this->fake = $fake;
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
     * Order matters: static fields, correlation and custom processors first,
     * so whatever they add is still trimmed by the profile and cleaned by
     * redaction, which always runs last.
     *
     * @throws ConfigurationException When the correlation config is invalid.
     */
    private function pipeline(ChannelSettings $settings): ProcessorPipeline
    {
        $processors = [];
        $fields = $settings->context;
        $correlator = $this->app->make(RequestCorrelator::class);
        $correlation = $correlator->settings();
        $userField = $correlation->enabled ? $correlation->userField() : null;

        // Resolved per process, not in the config file, because a cached
        // config would otherwise bake in the host name of the build machine.
        if ($settings->includeHost && ! array_key_exists('host', $fields)) {
            $host = gethostname();
            $fields['host'] = $host === false ? null : $host;
        }

        if ($fields !== []) {
            $processors[] = new ContextProcessor($fields);
        }

        if ($userField !== null) {
            $processors[] = new UserCorrelationProcessor($correlator, $userField);
        }

        foreach ($settings->processors as $abstract) {
            $processors[] = $this->resolveProcessor($abstract, $settings->name);
        }

        $processors[] = new DetailProfileProcessor(
            $settings->profile,
            $correlation->enabled ? CorrelationSettings::FIELDS : [],
        );

        if ($settings->redaction !== null) {
            $processors[] = new RedactionProcessor(
                new Redactor($settings->redaction),
                $correlation->enabled ? CorrelationSettings::HEX_FIELDS : [],
            );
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

    private function gate(ChannelSettings $settings): RecordGate
    {
        if (! $settings->gate->sharedRateLimit || $settings->gate->rateLimit === 0) {
            return new RecordGate($settings->gate);
        }

        /** @var StateStore $store */
        $store = $this->app->make(StateStore::class);

        return new RecordGate($settings->gate, $store);
    }

    /**
     * The destination a buffer writes to. In queue and spool mode, network
     * destinations are replaced by a stand in that hands the batch on;
     * local files are always written directly.
     *
     * @param  array<string, mixed>  $config
     *
     * @throws ConfigurationException
     */
    private function destinationFor(ChannelSettings $settings, string $name, array $config): Destination
    {
        $local = ($config['driver'] ?? null) === 'file';

        if ($local || $settings->delivery === DeliveryMode::Direct) {
            return $this->destinations->make($name, $config);
        }

        // Fail at startup, not at the first send, if the destination itself is misconfigured.
        $this->destinations->make($name, $config)->close();

        if ($settings->delivery === DeliveryMode::Spool) {
            $spool = $this->resolver->spool();

            $encrypter = $spool->encrypt && $spool->encryptionKeys !== null ? new LineEncrypter($spool->encryptionKeys) : null;

            return new SpoolDestination($name, $spool->directory($settings->name, $name), $spool->minFreeBytes, $encrypter);
        }

        /** @var Dispatcher $bus */
        $bus = $this->app->make(Dispatcher::class);

        return new QueueDestination($name, $settings->name, $settings->queue ?? new QueueSettings, $bus);
    }
}
