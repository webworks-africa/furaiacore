<?php

declare(strict_types=1);

namespace Domain\Rail\Contracts;

use Domain\Rail\DTO\CapabilityManifest;
use Domain\Rail\DTO\InquiryResult;
use Domain\Rail\DTO\Instruction;
use Domain\Rail\DTO\ProviderEvent;
use Domain\Rail\DTO\RawCallback;
use Domain\Rail\DTO\SubmissionResult;

interface RailAdapter
{
    public function providerId(): string;

    public function capability(): CapabilityManifest;

    public function submit(Instruction $command): SubmissionResult;

    public function query(string $providerReference): InquiryResult;

    public function verifyAndNormalize(RawCallback $callback): ProviderEvent;
}
