<?php
declare(strict_types=1);
namespace TonPay\Http;

use TonPay\Exception\TransportException;

final class CurlTransport implements TransportInterface
{
    public function send(string $method, string $url, array $headers, ?string $body, int $timeoutMs): Response
    {
        $curl = curl_init($url);
        if ($curl === false) throw new TransportException('Could not initialize HTTP transport.', 'network_error');
        $received = ''; $responseHeaders = []; $tooLarge = false; $headerBytes = 0;
        $lines = [];
        foreach ($headers as $key => $value) $lines[] = $key . ': ' . $value;
        try {
            curl_setopt_array($curl, [
                CURLOPT_CUSTOMREQUEST => $method,
                CURLOPT_HTTPHEADER => $lines,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_MAXREDIRS => 0,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_TIMEOUT_MS => $timeoutMs,
                CURLOPT_CONNECTTIMEOUT_MS => min($timeoutMs, 10000),
                CURLOPT_NOSIGNAL => true,
                CURLOPT_ENCODING => '',
                CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$received, &$tooLarge): int {
                    if (strlen($received) + strlen($chunk) > Response::MAX_BYTES) { $tooLarge = true; return 0; }
                    $received .= $chunk;
                    return strlen($chunk);
                },
                CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$responseHeaders, &$headerBytes, &$tooLarge): int {
                    $headerBytes += strlen($line);
                    if ($headerBytes > 65536) { $tooLarge = true; return 0; }
                    if (preg_match('/^HTTP\//i', $line)) $responseHeaders = [];
                    elseif (str_contains($line, ':')) {
                        [$name, $value] = explode(':', $line, 2);
                        $responseHeaders[strtolower(trim($name))] = trim($value);
                    }
                    return strlen($line);
                },
            ]);
            if ($body !== null) curl_setopt($curl, CURLOPT_POSTFIELDS, $body);
            $ok = curl_exec($curl);
            if ($tooLarge) throw new TransportException('Payment API response exceeds the size limit.', 'invalid_response');
            if ($ok === false) {
                $timeout = curl_errno($curl) === CURLE_OPERATION_TIMEDOUT;
                throw new TransportException($timeout ? 'Payment API request timed out.' : 'Could not complete the payment API request.', $timeout ? 'timeout' : 'network_error');
            }
            return new Response((int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE), $responseHeaders, $received);
        } finally {
            // Releasing the last handle reference also closes it on PHP 8.5+.
            unset($curl);
        }
    }
}
