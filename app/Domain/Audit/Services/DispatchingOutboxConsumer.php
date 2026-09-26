<?php

declare(strict_types=1);

namespace Domain\Audit\Services;

use Domain\Audit\Contracts\OutboxConsumer;
use Domain\Audit\Models\OutboxEvent;
use Domain\Rail\Services\RailSubmitConsumer;
use Illuminate\Support\Facades\Log;

final class DispatchingOutboxConsumer implements OutboxConsumer
{
    public function __construct(
        private readonly RailSubmitConsumer $railSubmit,
    ) {}

    public function name(): string
    {
        return 'dispatcher';
    }

    public function consume(OutboxEvent $event): void
    {
        match ($event->event_type) {
            'rail.submit' => $this->railSubmit->consume($event),
            default => Log::channel('stack')->info('outbox.event', [
                'consumer' => $this->name(),
                'event_id' => $event->event_id,
                'event_type' => $event->event_type,
            ]),
        };
    }
}
