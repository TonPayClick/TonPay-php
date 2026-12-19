<?php
declare(strict_types=1);
require dirname(__DIR__) . '/vendor/autoload.php';

use TonPay\TonPayClient;

function required(string $name): string {
    $value = getenv($name);
    if ($value === false || $value === '') throw new RuntimeException('Set ' . $name . ' in the server environment.');
    return $value;
}

$client = new TonPayClient(apiKey: required('TONPAY_API_KEY'), baseUrl: getenv('TONPAY_BASE_URL') ?: 'https://tonpay.click');
// Persist the request key and unchanged input with your order before the first call.
$invoice = $client->createInvoice([
    'reference' => required('ORDER_REFERENCE'),
    'address' => required('PAYMENT_ADDRESS'),
    'asset' => 'TON',
    'amount' => '1000000000', // 1 TON, exactly, in base units.
    'return_url' => required('RETURN_URL'),
    'ipn_callback_url' => required('IPN_CALLBACK_URL'),
], idempotencyKey: required('PAYMENT_REQUEST_KEY'));

echo json_encode(['invoice_id' => $invoice['invoice_id'], 'checkout_url' => $invoice['checkout_url']], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . PHP_EOL;
