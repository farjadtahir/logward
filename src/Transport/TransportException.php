<?php

declare(strict_types=1);

namespace Logward\Transport;

use Logward\Exceptions\LogwardException;

/**
 * A request never got an HTTP response: DNS failure, refused connection,
 * TLS error or timeout. Always worth retrying.
 */
final class TransportException extends LogwardException {}
