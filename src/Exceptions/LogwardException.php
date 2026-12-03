<?php

declare(strict_types=1);

namespace Logward\Exceptions;

use RuntimeException;

/**
 * Root of every error Logward raises.
 *
 * Having one base type lets host applications and Logward itself catch the
 * whole family with a single clause, while the subclasses keep the reason
 * precise enough to act on.
 */
class LogwardException extends RuntimeException {}
