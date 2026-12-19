# TonPay PHP Client

Small, service-based Composer library for TonPay invoices and signed webhooks. Independent of WordPress and WooCommerce. Requires **64-bit PHP 8.1+**, cURL, JSON and Hash extensions; no third-party runtime packages.

Composer name: `tonpayclick/client`. Namespace: `TonPay\`. License: MIT. This package has been prepared locally; it has **not been published to Packagist**.

## Install locally

From this directory, run `composer install`. This generates `vendor/autoload.php` for the examples. In another PHP application's `composer.json`, add a local path repository:

```json
{
  "repositories": [
    {
      "type": "path",
      "url": "D:/Projects/TonPayClick/TonPay-php",
      "options": { "versions": { "tonpayclick/client": "0.1.0" } }
    }
  ],
  "require": { "tonpayclick/client": "0.1.0" }
}
```

Then run `composer install` in that application. Publishing to Packagist would be a separate release step with a public VCS repository and a version tag; no credentials or remote repositories are configured by this package.

## Create an invoice

```php
<?php
require __DIR__ . '/vendor/autoload.php';

use TonPay\TonPayClient;

$client = new TonPayClient(apiKey: getenv('TONPAY_API_KEY'));

// Persist the request key and the unchanged input with your order BEFORE the first call.
$invoice = $client->createInvoice([
    'reference' => 'order-2026-001',
    'address' => getenv('PAYMENT_ADDRESS'),
    'asset' => 'TON',
    'amount' => '1000000000', // Exactly 1 TON, as an integer base-unit string.
    'return_url' => 'https://shop.example/payment-return',
    'ipn_callback_url' => 'https://shop.example/webhook.php',
], idempotencyKey: 'order-2026-001-payment');

// Redirect your customer to this URL using your framework.
echo $invoice['checkout_url'];
```

The API key selects testnet (`sk_test_…`) or mainnet (`sk_live_…`). Both networks use the same routes. Do not send a `network` field in invoice input. Local format checking is not proof of valid credentials, subscription or allowance; the server enforces those. There is no separate API-ID authentication parameter. Call `getMe()` to learn the gateway identity.

Keep private API keys and webhook signing secrets on the server. They are separate credentials. Never include them in browser code or log request headers/bodies. Disable exception argument capture in production (`zend.exception_ignore_args=On`), because PHP stack traces can otherwise include method arguments. Client debug output redacts its API key, but serialization and arbitrary application logging are not safe ways to store credentials.

The standalone library cannot infer your callback URL. Supply `ipn_callback_url` explicitly, or configure a gateway default. Both callback and return URLs must be public HTTPS according to the API contract. The WooCommerce plugin automatically generates its own callback separately; this library does not modify that plugin.

## Configuration and HTTP service

```php
$client = new TonPayClient(
    apiKey: getenv('TONPAY_API_KEY'),
    baseUrl: 'https://tonpay.click', // Default. Can use a separate development API origin.
    timeoutMs: 15000,
);

$invoice = $client->getInvoice('INVOICE_ID', timeoutMs: 5000);
```

Origins may not contain paths (other than `/`), credentials, queries or fragments. HTTP is accepted only for localhost/127.0.0.1/[::1] with explicit `allowInsecureLocalhost: true`, intended for tests. The built-in `CurlTransport` verifies TLS, never follows redirects, caps decoded responses at 1 MiB and headers at 64 KiB, and applies the timeout to the complete transfer. It does not retry automatically. A timeout does not prove that invoice creation failed; retry the identical input with its original saved idempotency key.

You may inject a `TonPay\Http\TransportInterface` implementation via the constructor's `transport` parameter. It returns `TonPay\Http\Response` and must preserve timeout, TLS, response-size and no-redirect/no-retry behavior. No framework-specific adapter is required.

## Methods

All methods return associative arrays with API `snake_case` fields unchanged. Optional `timeoutMs` overrides the constructor timeout.

| Method | HTTP endpoint |
| --- | --- |
| `createInvoice($input, $idempotencyKey, $timeoutMs = null)` | `POST /v1/invoices` |
| `getInvoice($invoiceId, $timeoutMs = null)` | `GET /v1/invoices/{id}` |
| `requestVerification($invoiceId, $timeoutMs = null)` | `POST /v1/invoices/{id}/verify` |
| `listInvoices($filters = [], $timeoutMs = null)` | `GET /v1/invoices` |
| `getMe($timeoutMs = null)` | `GET /v1/me` |
| `getTokens($timeoutMs = null)` | `GET /v1/tokens` |
| `sendTestWebhook($input = [], $timeoutMs = null)` | `POST /v1/webhooks/test` |
| `health($timeoutMs = null)` | `GET /v1/health`, without Authorization |

Invoice statuses are `pending`, `paid`, `expired`, `review`. Reads/verification requests may schedule a blockchain check and still return `pending`. Returning from checkout, submitting a wallet transaction or receiving HTTP 200 is not settlement proof.

Invoice input requires `reference`, `address`, `asset`, `amount`, `return_url`; `blockchain` (only `ton`) and `ipn_callback_url` are optional. Amounts must be positive integer strings, at most 10^24 base units; never pass floats. TON uses 9 decimals; USDT/TPC use 6. The idempotency key is 16–128 ASCII letters/digits/underscores/hyphens. Unknown input fields are rejected locally. The API remains authoritative for addresses, URL policy, token metadata, ownership and network availability.

```php
$result = $client->listInvoices([
    'page' => 1, 'limit' => 25, 'status' => 'pending',
    'network' => 'testnet', 'asset' => 'TON', 'reference' => 'order-2026-001',
    'created_from' => 1700000000000, // Inclusive UTC milliseconds.
]);

$test = $client->sendTestWebhook(); // Uses the gateway's default callback.
$test = $client->sendTestWebhook(['invoice_id' => 'INVOICE_ID']);
$test = $client->sendTestWebhook(['ipn_callback_url' => 'https://shop.example/webhook.php']);
```

Choose at most one webhook-test selector. `success: true` means the receiver returned HTTP 2xx, not proof it verified the signature. Test calls never fulfill orders. Pagination allows at most 100 results per page and offset 10,000. Filters also support `blockchain` and `created_to`; network must match the credential.

## Custom Jettons

Catalog assets include TON (alias GRAM), mainnet USDT and testnet TPC. Use `getTokens()` for the enabled catalog for the current network. Or supply:

```php
'asset' => [
    'kind' => 'jetton',
    'master_address' => 'YOUR_JETTON_MASTER_ADDRESS',
    'symbol' => 'MYTOKEN',
    'decimals' => 6,
],
'amount' => '1000000', // One token with six decimals.
```

The server validates the master and decimals and saves an immutable token snapshot. Custom invoice responses and webhooks return a contract-derived string `asset` and `token` metadata. Identify Jettons by **network + master address**, not symbol. Decimals must be integers 0–30. Recipient `address` is your ordinary TON wallet address. Each invoice accepts one asset; conversion rates and multi-asset checkout selection belong to the application, not this client.

## Verify signed webhooks

Use the untouched raw request bytes. Do not JSON-decode/re-encode before verification. Header input is a case-insensitive associative map of strings or one-element string arrays (PSR-style). `getallheaders()` or a framework's header map can be passed directly; raw `$_SERVER` keys must first be mapped to HTTP header names as in the example.

```php
use TonPay\WebhookVerifier;

$hint = WebhookVerifier::readHeaders($headers); // UNTRUSTED lookup hint.
$gateway = $trustedGateways[$hint['gatewayId']]; // Your trusted server-side configuration.

$event = WebhookVerifier::verify(
    rawBody: $rawBody,
    headers: $headers,
    signingSecret: $gateway['secret'],
    expectedGatewayId: $hint['gatewayId'],
    expectedNetwork: $gateway['network'],
);
```

For a single-network client, `$client->verifyWebhook($rawBody, $headers, $secret, expectedGatewayId: 'GATEWAY_ID')` automatically checks the client's network. The standalone verifier needs no API key. Both network gateways can share one callback if the application selects the corresponding trusted secret before verification. Never retrieve a secret from a request-supplied URL.

The verifier enforces HMAC-SHA256 over `v1`, key ID, event ID, timestamp and the exact raw body joined by newlines. It uses the entire `whsec_…` string as the HMAC key (do not strip its prefix or hex-decode it), checks signed body/header identities and expected scope, validates payload fields, and enforces 64 KiB body size and a 300-second timestamp window in either direction. `toleranceSeconds` may tighten that window to 0–300, never disable verification. Your web server should reject duplicate HTTP signature headers and cap body size before buffering; PHP server APIs can merge duplicates before your application sees them.

Supported events: `payment.confirmed`, `payment.expired`, `payment.review`, `test.webhook`. No `payment.completed` or `payment.failed` event is accepted. Before fulfillment, match invoice/order, gateway, network, recipient, asset contract and amount against your saved quote. Persist/deduplicate **gateway ID + event ID** and apply fulfillment durably before replying 2xx. Never fulfill test events or regress a paid order. Use invoice API reconciliation for missed callbacks. Rotation changes the active signing secret; update trusted configuration immediately. Retries retain event identity even after rotation; secret version is not a deduplication key.

The library verifies messages; it does not persist events, start an HTTP server, fulfill orders or activate subscriptions.

## Errors

```php
use TonPay\Exception\ApiException;
use TonPay\Exception\TransportException;

try {
    $invoice = $client->getInvoice('INVOICE_ID');
} catch (ApiException $e) {
    // $e->errorCode, $e->statusCode, $e->requestId, $e->parameter, $e->retryAfter
} catch (TransportException $e) {
    // $e->errorCode: network_error, timeout, invalid_response
}
```

API, transport and webhook errors extend `TonPay\Exception\TonPayException`. Invalid local arguments throw `InvalidArgumentException` (or PHP `TypeError` for incompatible parameter types). `WebhookException` distinguishes signature/header/timestamp/scope/payload failures. The `errorCode` string is separate from PHP Exception's numeric `getCode()`. Non-JSON HTTP errors use `http_error`. `retryAfter` preserves the header as a string and does not trigger retries.

## Examples and checks

Configure variables listed in `examples/.env.example` in your server environment; PHP does not load `.env` files automatically. Run `php examples/create-invoice.php` to create one invoice. Serve `examples/webhook.php` through your HTTPS web server to try signed test events. The sample receiver acknowledges test events and deliberately returns 503 for real payment events until you connect durable application handling. No secrets or payment bodies are logged.

Run:

```sh
composer install
composer check
```

Tests cover invoice validation, network isolation, exact amounts, custom Jettons, all client methods, typed errors, idempotency, webhook verification and malformed inputs. They also launch a temporary loopback PHP HTTP server to exercise actual cURL requests, redirects, response limits, non-JSON responses, rate limits and timeouts. They do not contact the live payment API or submit blockchain payments. Local tests require process execution and loopback networking.

Create a distributable archive with `composer archive --format=zip --dir=dist`. Generated vendor files, lockfiles, archives and local environment files are excluded. This does not publish to Packagist.
