<?php

declare(strict_types=1);

namespace App\Http\Errors;

use Domain\Errors\DomainException;
use Illuminate\Http\JsonResponse;

final class ErrorResponder
{
    /**
     * @param  array<string, mixed>  $details
     */
    public static function respond(
        string $code,
        string $message,
        int $httpStatus,
        ?string $requestId = null,
        ?string $operationId = null,
        bool $retryable = false,
        array $details = [],
    ): JsonResponse {
        return new JsonResponse([
            'error' => [
                'code' => $code,
                'message' => $message,
                'request_id' => $requestId,
                'retryable' => $retryable,
                'operation_id' => $operationId,
                'details' => $details,
            ],
        ], $httpStatus);
    }

    public static function fromDomain(
        DomainException $exception,
        ?string $requestId = null,
        ?string $operationId = null,
    ): JsonResponse {
        return self::respond(
            code: $exception->code(),
            message: $exception->getMessage(),
            httpStatus: $exception->httpStatus(),
            requestId: $requestId,
            operationId: $operationId,
            retryable: $exception->retryable(),
            details: $exception->details(),
        );
    }
}
