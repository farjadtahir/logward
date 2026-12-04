<?php

declare(strict_types=1);

namespace Logward\Config;

use Logward\Correlation\CorrelationSettings;
use Logward\Exceptions\ConfigurationException;
use Logward\Redaction\Pattern;
use Logward\Redaction\PatternLibrary;
use Logward\Redaction\RedactionMode;
use Logward\Security\DestinationSecurity;
use Logward\Security\KeyRing;
use Logward\Support\ConfigReader;
use Logward\Support\Quietly;
use Monolog\Level;

/**
 * Turns config/logward.php plus one logging.php channel entry into ChannelSettings.
 *
 * All validation happens here, once per channel, and every problem is
 * reported as a ConfigurationException that names the exact config path.
 * Nothing in this class runs per log record.
 */
final class ConfigCompiler
{
    private const TOP_KEYS = ['profiles', 'pii', 'destinations', 'channels', 'security', 'allowed_hosts', 'state_store', 'spool', 'replay', 'correlation'];

    private const CHANNEL_KEYS = [
        'level', 'profile', 'pii', 'destinations', 'delivery', 'queue', 'sampling', 'rate_limit',
        'rate_limit_scope', 'dedupe', 'buffer', 'fallback', 'context', 'include_host', 'processors',
    ];

    private const PROFILE_KEYS = ['context', 'extra', 'trace', 'trace_frames', 'max_message_bytes'];

    private const PII_KEYS = ['enabled', 'mode', 'hash_key', 'replacement', 'key_match', 'max_depth', 'keys', 'allow', 'patterns', 'custom_patterns'];

    private const KEY_RING_KEYS = ['key_id', 'key', 'previous_keys'];

    /** PSR log levels in order of severity. */
    private const LEVELS = ['debug', 'info', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency'];

    /**
     * Partial key matching is limited to names at least this long, so short
     * keys such as "ip" do not catch unrelated keys such as "zip".
     */
    private const MIN_PARTIAL_KEY_LENGTH = 5;

    /** @var array<string, KeyRing|null> Key rings built so far, by config section. */
    private array $keyRings = [];

    /**
     * @param  array<mixed>  $config  The whole "logward" config array.
     * @param  string|null  $appKey  Laravel's APP_KEY, used as the hash key when none is configured.
     * @param  string|null  $defaultFallbackPath  Used when a channel does not set fallback.path.
     */
    public function __construct(
        private readonly array $config,
        private readonly ?string $appKey = null,
        private readonly ?string $defaultFallbackPath = null,
    ) {}

    /**
     * @param  array<mixed>  $loggingChannel  The channel entry from config/logging.php.
     *
     * @throws ConfigurationException
     */
    public function compile(array $loggingChannel): ChannelSettings
    {
        $channelName = $this->string($loggingChannel, 'channel', 'logging channel "channel"', 'default');
        $channels = $this->map($this->config, 'channels', 'channels');
        $channel = $channels[$channelName] ?? null;

        if (! is_array($channel)) {
            throw ConfigurationException::unknownChannel($channelName);
        }

        $path = "channels.{$channelName}";
        (new ConfigReader($this->config, 'logward'))->onlyKeys(self::TOP_KEYS);
        $reader = new ConfigReader($channel, $path);
        $reader->onlyKeys(self::CHANNEL_KEYS);
        $reader->section('buffer')->onlyKeys(['batch_size', 'batch_bytes', 'flush_interval']);
        $reader->section('queue')->onlyKeys(['connection', 'queue', 'tries', 'backoff']);

        if (is_array($channel['fallback'] ?? null)) {
            $reader->section('fallback')->onlyKeys(['path', 'encrypt']);
        }

        $destinations = $this->destinations($channel, $channelName, $path);
        $delivery = $this->delivery($reader);
        $fallbackPath = $this->fallbackPath($channel, $path);
        $fallbackEncrypt = $fallbackPath !== null
            && is_array($channel['fallback'] ?? null)
            && $reader->section('fallback')->bool('encrypt', false);

        return new ChannelSettings(
            name: $channelName,
            level: $this->level($loggingChannel['level'] ?? $channel['level'] ?? 'debug', "{$path}.level"),
            profile: $this->profile($this->string($channel, 'profile', "{$path}.profile", 'standard'), $channelName),
            redaction: $this->redaction($channel, $path),
            destinations: $destinations,
            buffer: $this->buffer($channel, $path),
            fallbackPath: $fallbackPath,
            context: $this->context($channel, $path),
            includeHost: $this->bool($channel, 'include_host', "{$path}.include_host", true),
            processors: $this->stringList($channel, 'processors', "{$path}.processors"),
            security: $this->security($destinations),
            delivery: $delivery,
            queue: $delivery === DeliveryMode::Queue ? $this->queue($reader->section('queue')) : null,
            gate: $this->gate($reader),
            fallbackEncrypt: $fallbackEncrypt,
            fallbackKeys: match (true) {
                $fallbackEncrypt => $this->requiredKeyRing('encryption', 'LOGWARD_ENCRYPTION_KEY', "{$path}.fallback.encrypt"),
                $fallbackPath !== null => $this->optionalKeyRing('encryption'),
                default => null,
            },
        );
    }

    /**
     * The shared spool settings, used by channels in spool mode and by "logward:ship".
     *
     * @throws ConfigurationException
     */
    public function spool(?string $defaultPath = null): SpoolSettings
    {
        $reader = (new ConfigReader($this->config, 'logward'))->section('spool');
        $reader->onlyKeys(['path', 'min_free_mb', 'ship_batch_records', 'encrypt']);
        $encrypt = $reader->bool('encrypt', false);

        return new SpoolSettings(
            path: $reader->nullableString('path') ?? $defaultPath ?? throw ConfigurationException::invalidValue('spool.path', 'a directory path', null),
            minFreeBytes: $reader->int('min_free_mb', 512, 0) * 1024 * 1024,
            shipBatchRecords: $reader->int('ship_batch_records', 1000, 1),
            encrypt: $encrypt,
            encryptionKeys: $encrypt
                ? $this->requiredKeyRing('encryption', 'LOGWARD_ENCRYPTION_KEY', 'spool.encrypt')
                : $this->optionalKeyRing('encryption'),
        );
    }

    /**
     * How often the scheduler should replay fallback files, in minutes, or
     * null when the scheduled replay is off.
     *
     * @throws ConfigurationException
     */
    public function replayEveryMinutes(): ?int
    {
        $reader = (new ConfigReader($this->config, 'logward'))->section('replay');
        $reader->onlyKeys(['schedule', 'every_minutes']);

        if (! $reader->bool('schedule', false)) {
            return null;
        }

        return $reader->int('every_minutes', 5, 1, 59);
    }

    /**
     * The app wide request correlation settings.
     *
     * @throws ConfigurationException
     */
    public function correlation(): CorrelationSettings
    {
        $reader = (new ConfigReader($this->config, 'logward'))->section('correlation');
        $reader->onlyKeys(['enabled', 'header', 'trust_header', 'response_header', 'route', 'user', 'trace']);

        if (! $reader->bool('enabled', false)) {
            return new CorrelationSettings;
        }

        $header = $reader->string('header', 'X-Request-Id');

        if (preg_match('/^[A-Za-z0-9\-]{1,64}$/', $header) !== 1) {
            throw ConfigurationException::invalidValue($reader->path('header'), 'an HTTP header name', $header);
        }

        $user = $reader->toArray()['user'] ?? 'hash';

        if ($user === false) {
            $user = null;
        } elseif ($user !== 'hash' && $user !== 'id') {
            throw ConfigurationException::invalidValue($reader->path('user'), 'hash, id or false', $user);
        }

        if ($user === 'hash' && $this->appKey === null) {
            throw new ConfigurationException(
                'Logward config "correlation.user" is "hash", which uses APP_KEY as its key, but APP_KEY is not set. Set APP_KEY, or set correlation.user to "id" or false.',
            );
        }

        return new CorrelationSettings(
            enabled: true,
            header: $header,
            trustHeader: $reader->bool('trust_header', true),
            responseHeader: $reader->bool('response_header', true),
            route: $reader->bool('route', true),
            user: $user,
            trace: $reader->bool('trace', true),
            userHashKey: $user === 'hash' ? $this->appKey : null,
        );
    }

    /**
     * Names of the channels defined under "channels".
     *
     * @return list<string>
     */
    public function channelNames(): array
    {
        return array_map('strval', array_keys($this->map($this->config, 'channels', 'channels')));
    }

    private function delivery(ConfigReader $reader): DeliveryMode
    {
        $value = $reader->string('delivery', DeliveryMode::Direct->value);

        return DeliveryMode::tryFrom($value)
            ?? throw ConfigurationException::invalidValue($reader->path('delivery'), 'direct, queue or spool', $value);
    }

    private function queue(ConfigReader $reader): QueueSettings
    {
        $raw = $reader->toArray()['backoff'] ?? [];
        $raw = is_string($raw) ? explode(',', $raw) : $raw;

        if (! is_array($raw)) {
            throw ConfigurationException::invalidValue($reader->path('backoff'), 'a list of whole seconds', $raw);
        }

        $backoff = [];

        foreach ($raw as $seconds) {
            $seconds = is_string($seconds) ? trim($seconds) : $seconds;

            if (is_string($seconds) && preg_match('/^\d+$/', $seconds) === 1) {
                $seconds = (int) $seconds;
            }

            if (! is_int($seconds) || $seconds < 0) {
                throw ConfigurationException::invalidValue($reader->path('backoff'), 'a list of whole seconds', $seconds);
            }

            $backoff[] = $seconds;
        }

        return new QueueSettings(
            connection: $reader->nullableString('connection'),
            queue: $reader->nullableString('queue'),
            tries: $reader->int('tries', 5, 1, 50),
            backoff: $backoff === [] ? [5, 30, 120, 300] : $backoff,
        );
    }

    private function gate(ConfigReader $reader): GateSettings
    {
        $sampling = [];

        foreach ($reader->section('sampling')->toArray() as $levelName => $rate) {
            $path = $reader->path("sampling.{$levelName}");

            if (is_string($rate) && is_numeric($rate)) {
                $rate = (float) $rate;
            }

            if ((! is_int($rate) && ! is_float($rate)) || $rate < 0 || $rate > 1) {
                throw ConfigurationException::invalidValue($path, 'a number from 0 to 1', $rate);
            }

            $sampling[$this->level($levelName, $path)->value] = (float) $rate;
        }

        $scope = $reader->string('rate_limit_scope', 'process');

        if (! in_array($scope, ['process', 'shared'], true)) {
            throw ConfigurationException::invalidValue($reader->path('rate_limit_scope'), 'process or shared', $scope);
        }

        return new GateSettings(
            sampling: $sampling,
            rateLimit: $reader->int('rate_limit', 0, 0),
            dedupe: $reader->bool('dedupe', false),
            sharedRateLimit: $scope === 'shared',
        );
    }

    /**
     * @param  array<string, array<string, mixed>>  $destinations
     * @return array<string, DestinationSecurity>
     */
    private function security(array $destinations): array
    {
        $security = [];

        foreach ($destinations as $name => $destination) {
            $security[$name] = $this->destinationSecurity($destination, $name);
        }

        return $security;
    }

    /**
     * Read a destination's "encrypt" and "hash_chain" flags and attach the
     * key rings they need. Keys are only parsed when some destination
     * asks for them, so a channel without security needs no keys at all.
     *
     * @param  array<string, mixed>  $destination
     *
     * @throws ConfigurationException
     */
    private function destinationSecurity(array $destination, string $name): DestinationSecurity
    {
        $path = "destinations.{$name}";
        $encrypt = $this->bool($destination, 'encrypt', "{$path}.encrypt", false);
        $chain = $this->bool($destination, 'hash_chain', "{$path}.hash_chain", false);

        return new DestinationSecurity(
            encryption: $encrypt ? $this->requiredKeyRing('encryption', 'LOGWARD_ENCRYPTION_KEY', "{$path}.encrypt") : null,
            integrity: $chain ? $this->requiredKeyRing('integrity', 'LOGWARD_INTEGRITY_KEY', "{$path}.hash_chain") : null,
        );
    }

    /**
     * Build (once) the key ring for security.encryption or security.integrity.
     *
     * The two use separate keys on purpose: encryption keys protect
     * confidentiality and may be shared with whoever reads the logs, while
     * the integrity key should stay with the system that writes them.
     *
     * @throws ConfigurationException
     */
    private function requiredKeyRing(string $section, string $envName, string $requestedBy): KeyRing
    {
        return $this->optionalKeyRing($section) ?? throw new ConfigurationException(sprintf(
            'Logward %s is on but no key is set. Run "php artisan logward:key --type=%s" and set %s.',
            $requestedBy,
            $section,
            $envName,
        ));
    }

    /**
     * The key ring for security.encryption or security.integrity, or null
     * when no key is set. Built once per compiler.
     *
     * @throws ConfigurationException When a key is set but invalid.
     */
    private function optionalKeyRing(string $section): ?KeyRing
    {
        if (! array_key_exists($section, $this->keyRings)) {
            $security = $this->map($this->config, 'security', 'security', []);
            $securityReader = new ConfigReader($security, 'security');
            $securityReader->onlyKeys(['encryption', 'integrity']);
            $securityReader->section($section)->onlyKeys(self::KEY_RING_KEYS);

            $this->keyRings[$section] = KeyRing::fromConfig(
                $this->map($security, $section, "security.{$section}", []),
                "security.{$section}",
            );
        }

        return $this->keyRings[$section];
    }

    /**
     * Resolve the level to Monolog's enum here, once, so the handler gets
     * an exact type and nothing converts level names per record.
     */
    private function level(mixed $value, string $path): Level
    {
        return match (is_string($value) ? strtolower($value) : null) {
            'debug' => Level::Debug,
            'info' => Level::Info,
            'notice' => Level::Notice,
            'warning' => Level::Warning,
            'error' => Level::Error,
            'critical' => Level::Critical,
            'alert' => Level::Alert,
            'emergency' => Level::Emergency,
            default => throw ConfigurationException::invalidValue($path, 'one of '.implode(', ', self::LEVELS), $value),
        };
    }

    private function profile(string $name, string $channelName): DetailProfile
    {
        $profiles = $this->map($this->config, 'profiles', 'profiles');
        $profile = $profiles[$name] ?? null;

        if (! is_array($profile)) {
            throw ConfigurationException::unknownProfile($name, $channelName);
        }

        $path = "profiles.{$name}";
        (new ConfigReader($profile, $path))->onlyKeys(self::PROFILE_KEYS);

        return new DetailProfile(
            name: $name,
            includeContext: $this->bool($profile, 'context', "{$path}.context", true),
            includeExtra: $this->bool($profile, 'extra', "{$path}.extra", true),
            includeTrace: $this->bool($profile, 'trace', "{$path}.trace", false),
            traceFrames: $this->int($profile, 'trace_frames', "{$path}.trace_frames", 20, 1),
            maxMessageBytes: $this->int($profile, 'max_message_bytes', "{$path}.max_message_bytes", 0, 0),
        );
    }

    /**
     * @param  array<mixed>  $channel
     */
    private function redaction(array $channel, string $channelPath): ?RedactionSettings
    {
        $pii = $this->map($this->config, 'pii', 'pii');
        (new ConfigReader($pii, 'pii'))->onlyKeys(self::PII_KEYS);
        $enabled = $this->bool($pii, 'enabled', 'pii.enabled', true);

        // A channel may switch PII off or on regardless of the global default.
        if (array_key_exists('pii', $channel) && $channel['pii'] !== null) {
            $enabled = $this->bool($channel, 'pii', "{$channelPath}.pii", $enabled);
        }

        if (! $enabled) {
            return null;
        }

        $modeValue = $this->string($pii, 'mode', 'pii.mode', RedactionMode::Mask->value);
        $mode = RedactionMode::tryFrom($modeValue)
            ?? throw ConfigurationException::invalidValue('pii.mode', 'one of mask, hash, remove', $modeValue);

        $keyMatch = $this->string($pii, 'key_match', 'pii.key_match', 'partial');

        if (! in_array($keyMatch, ['partial', 'exact'], true)) {
            throw ConfigurationException::invalidValue('pii.key_match', 'either partial or exact', $keyMatch);
        }

        $hashKey = $this->nullableString($pii, 'hash_key', 'pii.hash_key') ?? $this->appKey ?? '';

        if ($mode === RedactionMode::Hash && $hashKey === '') {
            throw new ConfigurationException(
                'Logward PII mode "hash" needs a secret. Set LOGWARD_PII_HASH_KEY or APP_KEY.',
            );
        }

        return new RedactionSettings(
            mode: $mode,
            keys: $this->normaliseKeys($this->stringList($pii, 'keys', 'pii.keys')),
            allow: $this->normaliseKeys($this->stringList($pii, 'allow', 'pii.allow')),
            patterns: $this->patterns($pii),
            partialKeyMatch: $keyMatch === 'partial',
            replacement: $this->string($pii, 'replacement', 'pii.replacement', '[REDACTED]'),
            hashKey: $hashKey,
            maxDepth: $this->int($pii, 'max_depth', 'pii.max_depth', 8, 1),
        );
    }

    /**
     * @param  array<mixed>  $pii
     * @return list<Pattern>
     */
    private function patterns(array $pii): array
    {
        $patterns = [];

        foreach ($this->stringList($pii, 'patterns', 'pii.patterns') as $name) {
            if (! PatternLibrary::has($name)) {
                throw ConfigurationException::invalidValue(
                    'pii.patterns',
                    'a list of built in pattern names ('.implode(', ', PatternLibrary::names()).')',
                    $name,
                );
            }

            $patterns[] = PatternLibrary::make($name);
        }

        foreach ($this->map($pii, 'custom_patterns', 'pii.custom_patterns', []) as $name => $regex) {
            $path = "pii.custom_patterns.{$name}";

            if (! is_string($regex) || ! $this->isValidRegex($regex)) {
                throw ConfigurationException::invalidValue($path, 'a valid PCRE pattern with delimiters', $regex);
            }

            $patterns[] = new Pattern((string) $name, $regex);
        }

        return $patterns;
    }

    /**
     * @param  array<mixed>  $channel
     * @return array<string, array<string, mixed>>
     */
    private function destinations(array $channel, string $channelName, string $path): array
    {
        $names = $this->stringList($channel, 'destinations', "{$path}.destinations");

        if ($names === []) {
            throw ConfigurationException::invalidValue("{$path}.destinations", 'a non empty list of destination names', []);
        }

        $defined = $this->map($this->config, 'destinations', 'destinations');
        $resolved = [];

        foreach ($names as $name) {
            $destination = $defined[$name] ?? null;

            if (! is_array($destination)) {
                throw ConfigurationException::unknownDestination($name, $channelName);
            }

            /** @var array<string, mixed> $destination */
            $resolved[$name] = $destination;
        }

        return $resolved;
    }

    /**
     * @param  array<mixed>  $channel
     */
    private function buffer(array $channel, string $channelPath): BufferSettings
    {
        $buffer = $this->map($channel, 'buffer', "{$channelPath}.buffer", []);
        $path = "{$channelPath}.buffer";

        $interval = $buffer['flush_interval'] ?? 2.0;

        if ((! is_int($interval) && ! is_float($interval)) || $interval < 0) {
            throw ConfigurationException::invalidValue("{$path}.flush_interval", 'a number of seconds, 0 or more', $interval);
        }

        return new BufferSettings(
            maxRecords: $this->int($buffer, 'batch_size', "{$path}.batch_size", 100, 1),
            maxBytes: $this->int($buffer, 'batch_bytes', "{$path}.batch_bytes", 262_144, 1),
            flushIntervalSeconds: (float) $interval,
        );
    }

    /**
     * @param  array<mixed>  $channel
     */
    private function fallbackPath(array $channel, string $channelPath): ?string
    {
        $fallback = $channel['fallback'] ?? [];

        // false switches the fallback file off; failures then only reach error_log.
        if ($fallback === false) {
            return null;
        }

        if (! is_array($fallback)) {
            throw ConfigurationException::invalidValue("{$channelPath}.fallback", 'an array or false', $fallback);
        }

        return $this->nullableString($fallback, 'path', "{$channelPath}.fallback.path") ?? $this->defaultFallbackPath;
    }

    /**
     * @param  array<mixed>  $channel
     * @return array<string, scalar|null>
     */
    private function context(array $channel, string $channelPath): array
    {
        $context = [];

        foreach ($this->map($channel, 'context', "{$channelPath}.context", []) as $key => $value) {
            if (! is_scalar($value) && $value !== null) {
                throw ConfigurationException::invalidValue("{$channelPath}.context.{$key}", 'a scalar or null', $value);
            }

            $context[(string) $key] = $value;
        }

        return $context;
    }

    /**
     * Normalise keys the same way the Redactor normalises record keys, so
     * "creditCard", "credit_card" and "Credit-Card" all match one entry.
     *
     * @param  list<string>  $keys
     * @return list<string>
     */
    private function normaliseKeys(array $keys): array
    {
        $normalised = [];

        foreach ($keys as $key) {
            $key = self::normaliseKey($key);

            if ($key !== '') {
                $normalised[$key] = $key;
            }
        }

        return array_values($normalised);
    }

    public static function normaliseKey(string $key): string
    {
        return strtolower(preg_replace('/[^A-Za-z0-9]+/', '', $key) ?? $key);
    }

    public static function minPartialKeyLength(): int
    {
        return self::MIN_PARTIAL_KEY_LENGTH;
    }

    private function isValidRegex(string $regex): bool
    {
        [$result] = Quietly::run(static fn (): int|false => preg_match($regex, ''));

        return $result !== false;
    }

    /**
     * @param  array<mixed>  $source
     * @param  array<mixed>|null  $default  Null means the key is required.
     * @return array<mixed>
     */
    private function map(array $source, string $key, string $path, ?array $default = null): array
    {
        $value = $source[$key] ?? $default;

        if (! is_array($value)) {
            throw ConfigurationException::invalidValue($path, 'an array', $value);
        }

        return $value;
    }

    /**
     * @param  array<mixed>  $source
     */
    private function string(array $source, string $key, string $path, string $default): string
    {
        $value = $source[$key] ?? $default;

        if (! is_string($value) || $value === '') {
            throw ConfigurationException::invalidValue($path, 'a non empty string', $value);
        }

        return $value;
    }

    /**
     * @param  array<mixed>  $source
     */
    private function nullableString(array $source, string $key, string $path): ?string
    {
        $value = $source[$key] ?? null;

        if ($value === null || $value === '') {
            return null;
        }

        if (! is_string($value)) {
            throw ConfigurationException::invalidValue($path, 'a string or null', $value);
        }

        return $value;
    }

    /**
     * @param  array<mixed>  $source
     */
    private function bool(array $source, string $key, string $path, bool $default): bool
    {
        $value = $source[$key] ?? $default;

        if (! is_bool($value)) {
            throw ConfigurationException::invalidValue($path, 'true or false', $value);
        }

        return $value;
    }

    /**
     * @param  array<mixed>  $source
     */
    private function int(array $source, string $key, string $path, int $default, int $min): int
    {
        $value = $source[$key] ?? $default;

        if (! is_int($value) || $value < $min) {
            throw ConfigurationException::invalidValue($path, "an integer of at least {$min}", $value);
        }

        return $value;
    }

    /**
     * @param  array<mixed>  $source
     * @return list<string>
     */
    private function stringList(array $source, string $key, string $path): array
    {
        $value = $source[$key] ?? [];

        if (! is_array($value)) {
            throw ConfigurationException::invalidValue($path, 'a list of strings', $value);
        }

        $list = [];

        foreach ($value as $item) {
            if (! is_string($item) || $item === '') {
                throw ConfigurationException::invalidValue($path, 'a list of non empty strings', $item);
            }

            $list[] = $item;
        }

        return $list;
    }
}
