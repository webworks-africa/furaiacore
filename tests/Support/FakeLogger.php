<?php

declare(strict_types=1);

namespace Tests\Support;

use Psr\Log\LoggerInterface;
use Stringable;

/**
 * Hand-written test double for the application logger.
 *
 * Records every log call in memory as a plain array and implements
 * the PSR-3 LoggerInterface. Tests inspect recordsFor($level) or
 * call hasRecorded(level, event, context) to assert on what was
 * logged.
 *
 * Fail-fast record limit
 * ----------------------
 * A test whose subject loops without terminating will call log() on
 * every iteration. Without a limit, the records array grows until
 * the PHP process exhausts memory, and the resulting error names the
 * logger rather than the loop that caused it. This class throws a
 * LogRecorderOverflowException after maxRecords entries, with the
 * last recorded event in the message. A test that overflows is a
 * test whose subject is spinning; the exception says so directly.
 *
 * The limit is a test-harness safeguard, not a fix for a spinning
 * subject. If a test overflows, fix the subject or the test's stop
 * condition, not the limit.
 */
final class FakeLogger implements LoggerInterface
{
    /** @var list<array{level: string, message: string, context: array<string, mixed>}> */
    public array $records = [];

    public function __construct(
        private readonly int $maxRecords = 1000,
    ) {}

    public function emergency(string|Stringable $message, array $context = []): void
    {
        $this->record('emergency', $message, $context);
    }

    public function alert(string|Stringable $message, array $context = []): void
    {
        $this->record('alert', $message, $context);
    }

    public function critical(string|Stringable $message, array $context = []): void
    {
        $this->record('critical', $message, $context);
    }

    public function error(string|Stringable $message, array $context = []): void
    {
        $this->record('error', $message, $context);
    }

    public function warning(string|Stringable $message, array $context = []): void
    {
        $this->record('warning', $message, $context);
    }

    public function notice(string|Stringable $message, array $context = []): void
    {
        $this->record('notice', $message, $context);
    }

    public function info(string|Stringable $message, array $context = []): void
    {
        $this->record('info', $message, $context);
    }

    public function debug(string|Stringable $message, array $context = []): void
    {
        $this->record('debug', $message, $context);
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function log(mixed $level, string|Stringable $message, array $context = []): void
    {
        $this->record((string) $level, $message, $context);
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function record(string $level, string|Stringable $message, array $context): void
    {
        if (count($this->records) >= $this->maxRecords) {
            $last = $this->records[count($this->records) - 1] ?? null;
            $lastEvent = $last === null ? '(none)' : $last['message'];

            throw new LogRecorderOverflowException(sprintf(
                'FakeLogger recorded more than %d events. The subject is likely spinning. '
                .'Last recorded event: %s',
                $this->maxRecords,
                $lastEvent,
            ));
        }

        $this->records[] = [
            'level' => $level,
            'message' => $message instanceof Stringable ? (string) $message : $message,
            'context' => $context,
        ];
    }

    /**
     * @return list<array{level: string, message: string, context: array<string, mixed>}>
     */
    public function recordsFor(string $level): array
    {
        return array_values(array_filter(
            $this->records,
            static fn (array $record): bool => $record['level'] === $level,
        ));
    }

    /**
     * @param  array<string, mixed>  $expectedContext
     */
    public function hasRecorded(string $level, string $event, array $expectedContext = []): bool
    {
        foreach ($this->recordsFor($level) as $record) {
            if ($record['message'] !== $event) {
                continue;
            }

            $matches = true;

            foreach ($expectedContext as $key => $value) {
                if (! array_key_exists($key, $record['context']) || $record['context'][$key] !== $value) {
                    $matches = false;

                    break;
                }
            }

            if ($matches) {
                return true;
            }
        }

        return false;
    }

    /**
     * Return the list of event names recorded at the given level, in
     * order. Useful for asserting a sequence.
     *
     * @return list<string>
     */
    public function eventsAt(string $level): array
    {
        return array_map(
            static fn (array $record): string => $record['message'],
            $this->recordsFor($level),
        );
    }
}
