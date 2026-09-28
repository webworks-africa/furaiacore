<?php

declare(strict_types=1);

namespace Tests\Support;

use RuntimeException;

/**
 * Thrown by FakeLogger when a test's subject logs more events than
 * the configured limit.
 *
 * A test whose subject loops without terminating will call log() on
 * every iteration; the FakeLogger's record limit turns that into a
 * specific failure naming the last recorded event, rather than an
 * out-of-memory crash that names the logger. If this exception fires,
 * the subject is spinning; fix the subject or the test's stop
 * condition, not the limit.
 */
final class LogRecorderOverflowException extends RuntimeException {}
