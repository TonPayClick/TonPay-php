<?php
declare(strict_types=1);
namespace TonPay\Exception;

class TonPayException extends \RuntimeException
{
    public function __construct(string $message, public readonly string $errorCode)
    {
        parent::__construct($message);
    }
}
