<?php
declare(strict_types=1);
namespace TonPay\Http;

interface TransportInterface
{
    /**
     * Send exactly once, verify TLS, do not follow redirects or log credentials.
     * Enforce the supplied timeout and Response::MAX_BYTES while reading.
     * @param array<string,string> $headers
     */
    public function send(string $method, string $url, array $headers, ?string $body, int $timeoutMs): Response;
}
