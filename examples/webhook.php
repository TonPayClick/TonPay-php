<?php
declare(strict_types=1);
require dirname(__DIR__) . '/vendor/autoload.php';

use TonPay\WebhookVerifier;
use TonPay\Exception\WebhookException;

header('Content-Type: application/json');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { header('Allow: POST'); http_response_code(405); echo '{"accepted":false}'; exit; }
// The web server should also enforce a request body size limit.
$stream = fopen('php://input', 'rb');
if ($stream === false) { http_response_code(503); echo '{"accepted":false}'; exit; }
try { $raw = stream_get_contents($stream, WebhookVerifier::MAX_BYTES + 1); } finally { fclose($stream); }
if ($raw === false) { http_response_code(503); echo '{"accepted":false}'; exit; }
if (strlen($raw) > WebhookVerifier::MAX_BYTES) { http_response_code(413); echo '{"accepted":false}'; exit; }
$headers = [];
foreach (['Id', 'Key-Id', 'Event-Id', 'Timestamp', 'Secret-Version', 'Signature'] as $suffix) {
    $headers['X-Gateway-' . $suffix] = $_SERVER['HTTP_X_GATEWAY_' . strtoupper(str_replace('-', '_', $suffix))] ?? '';
}
// Trusted configuration: testnet and mainnet can share this endpoint.
$gateways = [];
foreach (['TEST' => 'testnet', 'LIVE' => 'mainnet'] as $prefix => $network) {
    $id = getenv($prefix . '_GATEWAY_ID');
    if ($id) $gateways[$id] = ['network' => $network, 'secret' => getenv($prefix . '_WEBHOOK_SECRET') ?: ''];
}
try {
    $hint = WebhookVerifier::readHeaders($headers); // UNTRUSTED lookup hint only.
    $gateway = $gateways[$hint['gatewayId']] ?? null;
    if ($gateway === null) throw new WebhookException('Unknown gateway.', 'scope_mismatch');
    $event = WebhookVerifier::verify($raw, $headers, $gateway['secret'], $hint['gatewayId'], $gateway['network']);
    if ($event['type'] === 'test.webhook') {
        echo '{"accepted":true}';
    } else {
        // Connect durable order validation, gateway/event-ID deduplication and fulfillment here.
        // Returning 503 deliberately requests delivery retry until that handler exists.
        http_response_code(503);
        echo '{"accepted":false,"reason":"payment_handler_not_connected"}';
    }
} catch (WebhookException $e) {
    http_response_code(400); echo '{"accepted":false}';
} catch (Throwable $e) {
    http_response_code(503); echo '{"accepted":false}';
}
