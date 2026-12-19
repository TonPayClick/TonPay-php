<?php
declare(strict_types=1);
namespace TonPay;

use TonPay\Exception\ApiException;
use TonPay\Exception\TonPayException;
use TonPay\Exception\TransportException;
use TonPay\Http\CurlTransport;
use TonPay\Http\Response;
use TonPay\Http\TransportInterface;
use TonPay\Internal\Validation as V;

final class TonPayClient
{
    private readonly string $apiKey;
    private readonly TransportInterface $transport;
    public readonly string $network;
    public readonly string $baseUrl;

    public function __construct(
        string $apiKey,
        string $baseUrl = 'https://tonpay.click',
        private readonly int $timeoutMs = 15000,
        ?TransportInterface $transport = null,
        bool $allowInsecureLocalhost = false,
    ) {
        if (strlen($apiKey) > 8192 || !preg_match('/^sk_(test|live)_[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$/D', $apiKey, $matches)) {
            throw new \InvalidArgumentException('A complete sk_test_ or sk_live_ API key is required.');
        }
        $url = parse_url($baseUrl);
        $scheme = strtolower($url['scheme'] ?? ''); $host = strtolower($url['host'] ?? '');
        $local = $allowInsecureLocalhost && $scheme === 'http' && in_array($host, ['localhost', '127.0.0.1', '[::1]'], true);
        if ($url === false || $host === '' || ($scheme !== 'https' && !$local) || preg_match('/[\x00-\x20\x7f\\\\]/', $baseUrl)
            || isset($url['user']) || isset($url['pass']) || isset($url['query']) || isset($url['fragment']) || !in_array($url['path'] ?? '', ['', '/'], true)) {
            throw new \InvalidArgumentException('baseUrl must be an HTTPS origin without a path, query or credentials.');
        }
        self::timeout($timeoutMs);
        $this->apiKey = $apiKey;
        $this->network = $matches[1] === 'test' ? 'testnet' : 'mainnet';
        $this->baseUrl = $scheme . '://' . $host . (isset($url['port']) ? ':' . $url['port'] : '');
        $this->transport = $transport ?? new CurlTransport();
    }

    public function __debugInfo(): array { return ['network' => $this->network, 'baseUrl' => $this->baseUrl, 'apiKey' => '[redacted]']; }

    /** @param array<string,mixed> $input @return array<string,mixed> */
    public function createInvoice(array $input, string $idempotencyKey, ?int $timeoutMs = null): array
    {
        V::fields($input, ['reference', 'address', 'asset', 'amount', 'return_url', 'ipn_callback_url', 'blockchain']);
        if (!V::text($input['reference'] ?? null, 128) || !V::text($input['address'] ?? null, 128) || !V::invoiceAsset($input['asset'] ?? null)
            || !V::amount($input['amount'] ?? null) || !V::text($input['return_url'] ?? null)
            || (array_key_exists('ipn_callback_url', $input) && !V::text($input['ipn_callback_url']))
            || (array_key_exists('blockchain', $input) && $input['blockchain'] !== 'ton')) {
            throw new \InvalidArgumentException('Invalid invoice input; amounts must be base-unit integer strings.');
        }
        if (!preg_match('/^[A-Za-z0-9_-]{16,128}$/D', $idempotencyKey)) throw new \InvalidArgumentException('A stable 16–128 character idempotency key is required.');
        return $this->invoice($this->request('/v1/invoices', 'POST', $input, $timeoutMs, $idempotencyKey), true);
    }

    /** @return array<string,mixed> */
    public function getInvoice(string $invoiceId, ?int $timeoutMs = null): array
    {
        self::id($invoiceId);
        return $this->invoice($this->request('/v1/invoices/' . rawurlencode($invoiceId), timeoutMs: $timeoutMs));
    }

    /** @return array<string,mixed> */
    public function requestVerification(string $invoiceId, ?int $timeoutMs = null): array
    {
        self::id($invoiceId);
        return $this->invoice($this->request('/v1/invoices/' . rawurlencode($invoiceId) . '/verify', 'POST', timeoutMs: $timeoutMs));
    }

    /** @param array<string,mixed> $filters @return array<string,mixed> */
    public function listInvoices(array $filters = [], ?int $timeoutMs = null): array
    {
        V::fields($filters, ['page', 'limit', 'status', 'network', 'blockchain', 'asset', 'reference', 'created_from', 'created_to']);
        foreach ($filters as $key => $value) {
            $valid = match ($key) {
                'page', 'limit' => is_int($value) && $value >= 1 && $value <= ($key === 'limit' ? 100 : 10001),
                'created_from', 'created_to' => V::time($value),
                'status' => in_array($value, ['pending', 'paid', 'expired', 'review'], true),
                'network' => $value === $this->network,
                'blockchain' => $value === 'ton',
                'asset' => V::asset($value),
                'reference' => V::text($value, 128),
                default => false,
            };
            if (!$valid) throw new \InvalidArgumentException('Invalid invoice filter: ' . $key);
        }
        if ((($filters['page'] ?? 1)-1)*($filters['limit'] ?? 25) > 10000 || ($filters['created_from'] ?? 0) > ($filters['created_to'] ?? 9007199254740991)) {
            throw new \InvalidArgumentException('Invoice pagination or date range is out of bounds.');
        }
        $query = http_build_query($filters, '', '&', PHP_QUERY_RFC3986);
        $data = $this->request('/v1/invoices' . ($query === '' ? '' : '?' . $query), timeoutMs: $timeoutMs);
        if (!is_array($data['data'] ?? null) || !array_is_list($data['data']) || !is_array($data['pagination'] ?? null)
            || !is_int($data['pagination']['page'] ?? null) || !is_int($data['pagination']['limit'] ?? null) || !is_bool($data['pagination']['has_more'] ?? null)) self::invalid('invoice list');
        foreach ($data['data'] as $invoice) {
            if (!is_array($invoice)) self::invalid('invoice list');
            $this->invoice($invoice);
        }
        return $data;
    }

    /** @param array<string,mixed> $input @return array<string,mixed> */
    public function sendTestWebhook(array $input = [], ?int $timeoutMs = null): array
    {
        V::fields($input, ['invoice_id', 'ipn_callback_url']);
        if ((array_key_exists('invoice_id', $input) && !V::id($input['invoice_id']))
            || (array_key_exists('ipn_callback_url', $input) && !V::text($input['ipn_callback_url'])) || count($input) > 1) {
            throw new \InvalidArgumentException('Choose invoice_id, ipn_callback_url, or no test selector.');
        }
        $data = $this->request('/v1/webhooks/test', 'POST', $input, $timeoutMs);
        if (!is_bool($data['success'] ?? null) || ($data['event'] ?? '') !== 'test.webhook' || !V::id($data['event_id'] ?? null)
            || !array_key_exists('http_status', $data) || !($data['http_status'] === null || (is_int($data['http_status']) && $data['http_status'] >= 100 && $data['http_status'] <= 599))) self::invalid('webhook-test result');
        return $data;
    }

    /** @return array<string,mixed> */
    public function getMe(?int $timeoutMs = null): array
    {
        $data = $this->request('/v1/me', timeoutMs: $timeoutMs);
        if (!V::id($data['merchant_id'] ?? null) || !V::id($data['gateway_id'] ?? null) || ($data['blockchain'] ?? '') !== 'ton'
            || ($data['network'] ?? '') !== $this->network || !V::text($data['status'] ?? null) || !is_array($data['plan'] ?? null)
            || !array_key_exists('wallet', $data) || $data['wallet'] !== null) self::invalid('profile');
        return $data;
    }

    /** Enabled catalog tokens for this credential's network. @return array<string,mixed> */
    public function getTokens(?int $timeoutMs = null): array
    {
        $data = $this->request('/v1/tokens', timeoutMs: $timeoutMs);
        if (!is_array($data['data'] ?? null) || !array_is_list($data['data'])) self::invalid('token catalog');
        foreach ($data['data'] as $token) {
            if (!is_array($token) || !V::asset($token['id'] ?? null) || ($token['network'] ?? '') !== $this->network || ($token['blockchain'] ?? '') !== 'ton'
                || !V::token(['token' => $token, 'asset' => $token['id'] ?? null, 'decimals' => $token['decimals'] ?? null])) self::invalid('token catalog');
        }
        return $data;
    }

    /** @return array<string,mixed> */
    public function health(?int $timeoutMs = null): array
    {
        $data = $this->request('/v1/health', timeoutMs: $timeoutMs, authenticated: false);
        if (($data['status'] ?? '') !== 'ok') self::invalid('health result');
        return $data;
    }

    /** @param array<string,string|list<string>> $headers @return array<string,mixed> */
    public function verifyWebhook(string $rawBody, array $headers, string $signingSecret, ?string $expectedGatewayId = null, int $toleranceSeconds = 300): array
    {
        return WebhookVerifier::verify($rawBody, $headers, $signingSecret, $expectedGatewayId, $this->network, $toleranceSeconds);
    }

    private function request(string $path, string $method = 'GET', ?array $body = null, ?int $timeoutMs = null, ?string $idempotencyKey = null, bool $authenticated = true): array
    {
        $timeoutMs ??= $this->timeoutMs; self::timeout($timeoutMs);
        $headers = ['Accept' => 'application/json'];
        if ($authenticated) $headers['Authorization'] = 'Bearer ' . $this->apiKey;
        if ($body !== null) $headers['Content-Type'] = 'application/json';
        if ($idempotencyKey !== null) $headers['Idempotency-Key'] = $idempotencyKey;
        try { $encoded = $body === null ? null : json_encode((object)$body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES); }
        catch (\JsonException $e) { throw new \InvalidArgumentException('Input must be valid UTF-8 JSON.'); }
        try { $response = $this->transport->send($method, $this->baseUrl . $path, $headers, $encoded, $timeoutMs); }
        catch (TonPayException $e) { throw $e; }
        catch (\Throwable $e) { throw new TransportException('Could not complete the payment API request.', 'network_error'); }
        if (strlen($response->body) > Response::MAX_BYTES) self::invalid('response size');
        $data = null;
        try {
            $object = json_decode($response->body, false, 64, JSON_THROW_ON_ERROR);
            if ($object instanceof \stdClass) $data = json_decode($response->body, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) { /* Classified below by HTTP status. */ }
        if ($response->status < 200 || $response->status >= 300) {
            $error = is_array($data['error'] ?? null) ? $data['error'] : [];
            throw new ApiException(
                V::text($error['message'] ?? null, 2048) ? $error['message'] : 'Payment API returned HTTP ' . $response->status . '.',
                V::text($error['code'] ?? null, 128) ? $error['code'] : 'http_error',
                $response->status,
                V::text($data['request_id'] ?? null, 256) ? $data['request_id'] : $response->header('X-Request-Id'),
                is_string($error['param'] ?? null) ? $error['param'] : null,
                $response->header('Retry-After'),
            );
        }
        if (!is_array($data) || !preg_match('/\bapplication\/json\b/i', $response->header('Content-Type') ?? '')) self::invalid('JSON response');
        return $data;
    }

    private function invoice(array $data, bool $created = false): array
    {
        if (!V::invoice($data) || ($data['network'] ?? '') !== $this->network || ($created && !V::text($data['checkout_url'] ?? null))) self::invalid('invoice');
        return $data;
    }
    private static function invalid(string $kind): never { throw new TransportException('Payment API returned an invalid ' . $kind . '.', 'invalid_response'); }
    private static function id(string $id): void { if (!V::id($id)) throw new \InvalidArgumentException('Invalid invoice ID.'); }
    private static function timeout(int $ms): void { if ($ms < 1 || $ms > 2147483647) throw new \InvalidArgumentException('timeoutMs must be between 1 and 2147483647.'); }
}
