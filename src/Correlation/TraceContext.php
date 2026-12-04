<?php

declare(strict_types=1);

namespace Logward\Correlation;

use Throwable;

/**
 * Finds the distributed trace a request belongs to.
 *
 * When the OpenTelemetry API is installed and a span is active, its trace
 * and span ids are used. Otherwise the W3C "traceparent" header sent by the
 * caller (a proxy, a gateway or another instrumented service) is read; its
 * span id belongs to the caller, so it is reported as "parent_span_id".
 * OpenTelemetry is optional, so it is reached only through runtime checks.
 */
final class TraceContext
{
    private const OPEN_TELEMETRY_SPAN = 'OpenTelemetry\API\Trace\Span';

    private const TRACEPARENT = '/^([0-9a-f]{2})-([0-9a-f]{32})-([0-9a-f]{16})-[0-9a-f]{2}(?:-.*)?$/';

    private const INVALID_TRACE_ID = '00000000000000000000000000000000';

    private const INVALID_SPAN_ID = '0000000000000000';

    /**
     * @return array<string, string>|null
     */
    public static function resolve(?string $traceparent): ?array
    {
        return self::fromOpenTelemetry() ?? self::fromTraceparent($traceparent);
    }

    /**
     * Trace and parent span ids from a W3C traceparent header, or null when
     * the header is missing or malformed.
     *
     * @return array{trace_id: string, parent_span_id: string}|null
     */
    public static function fromTraceparent(?string $header): ?array
    {
        if ($header === null || strlen($header) > 512) {
            return null;
        }

        if (preg_match(self::TRACEPARENT, strtolower(trim($header)), $match) !== 1) {
            return null;
        }

        // Version ff is reserved, and all zero ids mean "no trace".
        if ($match[1] === 'ff' || $match[2] === self::INVALID_TRACE_ID || $match[3] === self::INVALID_SPAN_ID) {
            return null;
        }

        return ['trace_id' => $match[2], 'parent_span_id' => $match[3]];
    }

    /**
     * Trace and span ids of the active OpenTelemetry span, or null when the
     * API is not installed or no valid span is active. Never throws.
     *
     * @return array{trace_id: string, span_id: string}|null
     */
    public static function fromOpenTelemetry(): ?array
    {
        $getCurrent = [self::OPEN_TELEMETRY_SPAN, 'getCurrent'];

        if (! class_exists(self::OPEN_TELEMETRY_SPAN) || ! is_callable($getCurrent)) {
            return null;
        }

        try {
            $span = $getCurrent();

            if (! is_object($span) || ! method_exists($span, 'getContext')) {
                return null;
            }

            $context = $span->getContext();

            if (! is_object($context)
                || ! method_exists($context, 'isValid')
                || ! method_exists($context, 'getTraceId')
                || ! method_exists($context, 'getSpanId')
                || $context->isValid() !== true) {
                return null;
            }

            $traceId = $context->getTraceId();
            $spanId = $context->getSpanId();
        } catch (Throwable) {
            return null;
        }

        if (! is_string($traceId) || ! is_string($spanId) || ! self::isHex($traceId, 32) || ! self::isHex($spanId, 16)) {
            return null;
        }

        return ['trace_id' => $traceId, 'span_id' => $spanId];
    }

    private static function isHex(string $value, int $length): bool
    {
        return strlen($value) === $length && ctype_xdigit($value);
    }
}
