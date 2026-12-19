<?php
declare(strict_types=1);
namespace TonPay;

use TonPay\Exception\WebhookException;
use TonPay\Internal\Validation as V;

final class WebhookVerifier
{
    public const MAX_BYTES = 65536;

    /** Untrusted routing hints only. @param array<string,string|list<string>> $headers @return array<string,mixed> */
    public static function readHeaders(array $headers): array
    {
        $normalized = [];
        foreach ($headers as $name => $value) {
            $name = strtolower((string)$name);
            if (!str_starts_with($name, 'x-gateway-')) continue;
            if (array_key_exists($name, $normalized)) self::fail('invalid_headers', 'Duplicate webhook header.');
            if (is_array($value)) { if (count($value) !== 1) self::fail('invalid_headers', 'Duplicate webhook header.'); $value = reset($value); }
            if (!is_string($value)) self::fail('invalid_headers', 'Invalid webhook header.');
            $normalized[$name] = $value;
        }
        $meta = [];
        foreach (['gatewayId'=>'Id','keyId'=>'Key-Id','eventId'=>'Event-Id','timestamp'=>'Timestamp','secretVersion'=>'Secret-Version','signature'=>'Signature'] as $key => $suffix) {
            $meta[$key] = $normalized[strtolower('X-Gateway-' . $suffix)] ?? null;
        }
        if (!V::id($meta['gatewayId']) || !V::id($meta['keyId']) || !V::id($meta['eventId'])
            || !preg_match('/^[0-9]{10}$/D', $meta['timestamp'] ?? '') || !preg_match('/^[1-9][0-9]{0,9}$/D', $meta['secretVersion'] ?? '')
            || !preg_match('/^v1=[a-f0-9]{64}$/D', $meta['signature'] ?? '')) self::fail('invalid_headers', 'Webhook signature headers are missing or invalid.');
        $meta['timestamp'] = (int)$meta['timestamp']; $meta['secretVersion'] = (int)$meta['secretVersion'];
        return $meta;
    }

    /** @param array<string,string|list<string>> $headers @return array<string,mixed> */
    public static function verify(string $rawBody, array $headers, string $signingSecret, ?string $expectedGatewayId = null, ?string $expectedNetwork = null, int $toleranceSeconds = 300): array
    {
        if (!preg_match('/^whsec_[a-f0-9]{64}$/D', $signingSecret)) throw new \InvalidArgumentException('A complete whsec_ signing secret is required.');
        if (($expectedGatewayId !== null && !V::id($expectedGatewayId)) || ($expectedNetwork !== null && !V::network($expectedNetwork)) || $toleranceSeconds < 0 || $toleranceSeconds > 300) {
            throw new \InvalidArgumentException('Invalid webhook verification options.');
        }
        if (strlen($rawBody) > self::MAX_BYTES) self::fail('body_too_large', 'Webhook body exceeds 65536 bytes.');
        $meta = self::readHeaders($headers);
        if (abs(microtime(true) - $meta['timestamp']) > $toleranceSeconds) self::fail('timestamp_out_of_range', 'Webhook timestamp is outside the accepted window.');
        $message = implode("\n", ['v1', $meta['keyId'], $meta['eventId'], (string)$meta['timestamp'], $rawBody]);
        if (!hash_equals('v1=' . hash_hmac('sha256', $message, $signingSecret), $meta['signature'])) self::fail('invalid_signature', 'Webhook signature verification failed.');
        try {
            $object = json_decode($rawBody, false, 64, JSON_THROW_ON_ERROR);
            $event = $object instanceof \stdClass ? json_decode($rawBody, true, 64, JSON_THROW_ON_ERROR) : null;
        } catch (\JsonException $e) { self::fail('invalid_payload', 'Verified webhook body is not valid UTF-8 JSON.'); }
        if (!is_array($event)) self::fail('invalid_payload', 'Webhook must contain a JSON object.');
        foreach (['event_id'=>'eventId', 'key_id'=>'keyId', 'gateway_id'=>'gatewayId', 'secret_version'=>'secretVersion'] as $body => $header) {
            if (($event[$body] ?? null) !== $meta[$header]) self::fail('identity_mismatch', 'Signed webhook identities do not match their headers.');
        }
        if (($expectedGatewayId !== null && $event['gateway_id'] !== $expectedGatewayId) || ($expectedNetwork !== null && ($event['network'] ?? null) !== $expectedNetwork)) {
            self::fail('scope_mismatch', 'Webhook does not belong to the configured gateway or network.');
        }
        if (($event['blockchain'] ?? '') !== 'ton' || !V::network($event['network'] ?? null)) self::fail('invalid_payload', 'Unsupported blockchain or network.');
        if (($event['type'] ?? '') === 'test.webhook') {
            if (($event['test'] ?? null) !== true || !V::time($event['created_at_ms'] ?? null)) self::fail('invalid_payload', 'Invalid test webhook payload.');
        } else {
            $statuses = ['payment.confirmed'=>'paid', 'payment.expired'=>'expired', 'payment.review'=>'review'];
            if (!is_string($event['type'] ?? null) || !isset($statuses[$event['type']])) self::fail('unsupported_event', 'Unsupported webhook event type.');
            if (array_key_exists('test', $event) || !V::payment($event) || ($event['status'] ?? '') !== $statuses[$event['type']]
                || !is_int($event['version'] ?? null) || $event['version'] < 1) self::fail('invalid_payload', 'Invalid payment webhook payload.');
        }
        return $event;
    }

    private static function fail(string $code, string $message): never { throw new WebhookException($message, $code); }
}
