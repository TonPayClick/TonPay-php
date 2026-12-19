<?php
declare(strict_types=1);
spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'TonPay\\')) {
        $file = dirname(__DIR__) . '/src/' . str_replace('\\', '/', substr($class, 7)) . '.php';
        if (is_file($file)) require $file;
    }
});

function fixtureInvoice(array $overrides = []): array
{
    return array_replace([
        'invoice_id'=>'inv_1', 'gateway_id'=>'gw_1', 'key_id'=>'key_1', 'reference'=>'order-1', 'blockchain'=>'ton', 'network'=>'testnet',
        'address'=>'0:' . str_repeat('a',64), 'asset'=>'TON', 'amount'=>'1000000000', 'decimals'=>9, 'status'=>'pending',
        'receipt_id'=>null, 'paid_at_ms'=>null, 'return_url'=>'https://shop.example/return', 'transaction'=>null,
        'comment'=>'invoice-comment', 'created_at_ms'=>1700000000000, 'expires_at_ms'=>1700001800000, 'last_checked_at_ms'=>null,
        'checkout_url'=>'https://tonpay.click/checkout/inv_1',
    ], $overrides);
}
