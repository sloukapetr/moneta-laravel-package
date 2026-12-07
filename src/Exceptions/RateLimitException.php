<?php

namespace SloukaPetr\Moneta\Exceptions;

class RateLimitException extends ApiException
{
    public function __construct(
        string $message,
        int $statusCode = 0,
        ?string $errorCode = null,
        ?string $scope = null,
        array $parameters = [],
        array $payload = [],
        ?\Throwable $previous = null,
        public readonly ?int $retryAfterSeconds = null,
    ) {
        parent::__construct($message, $statusCode, $errorCode, $scope, $parameters, $payload, $previous);
    }
}
