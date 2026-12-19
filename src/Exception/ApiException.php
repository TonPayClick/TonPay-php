<?php
declare(strict_types=1);
namespace TonPay\Exception;

final class ApiException extends TonPayException
{
    public function __construct(
        string $message,
        string $errorCode,
        public readonly int $statusCode,
        public readonly ?string $requestId = null,
        public readonly ?string $parameter = null,
        public readonly ?string $retryAfter = null,
    ) {
        parent::__construct($message, $errorCode);
    }
}
