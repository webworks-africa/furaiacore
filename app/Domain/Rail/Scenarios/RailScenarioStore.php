<?php

declare(strict_types=1);

namespace Domain\Rail\Scenarios;

final class RailScenarioStore
{
    /** @var array<string, RailScenario> */
    private array $scenarios = [];

    public function put(string $providerReference, RailScenario $scenario): void
    {
        $this->scenarios[$providerReference] = $scenario;
    }

    public function get(string $providerReference): ?RailScenario
    {
        return $this->scenarios[$providerReference] ?? null;
    }

    public function forget(string $providerReference): void
    {
        unset($this->scenarios[$providerReference]);
    }

    public function clear(): void
    {
        $this->scenarios = [];
    }
}
