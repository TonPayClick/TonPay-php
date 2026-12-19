<?php
declare(strict_types=1);
namespace TonPay\Http;

final class Response
{
    public const MAX_BYTES = 1048576;
    /** @param array<string,string> $headers */
    public function __construct(public readonly int $status, public readonly array $headers, public readonly string $body) {}

    public function header(string $name): ?string
    {
        foreach ($this->headers as $key => $value) {
            if (strcasecmp($key, $name) === 0) return $value;
        }
        return null;
    }
}
