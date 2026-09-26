<?php

declare(strict_types=1);

namespace Domain\Errors;

final class ResourceNotFoundException extends DomainException
{
    public function code(): string
    {
        return 'RESOURCE_NOT_FOUND';
    }

    public function httpStatus(): int
    {
        return 404;
    }
}
