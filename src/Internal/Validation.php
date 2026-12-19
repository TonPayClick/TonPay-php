<?php
declare(strict_types=1);
namespace TonPay\Internal;

/** @internal */
final class Validation
{
    public static function text(mixed $v, int $max = 2048): bool { return is_string($v) && $v !== '' && strlen($v) <= $max; }
    public static function id(mixed $v): bool { return is_string($v) && preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $v) === 1; }
    public static function time(mixed $v): bool { return is_int($v) && $v >= 0 && $v <= 9007199254740991; }
    public static function network(mixed $v): bool { return in_array($v, ['mainnet', 'testnet'], true); }
    public static function asset(mixed $v): bool { return is_string($v) && preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$/D', $v) === 1; }
    public static function amount(mixed $v): bool
    {
        return is_string($v) && preg_match('/^[1-9][0-9]{0,24}$/D', $v) === 1 && (strlen($v) < 25 || strcmp($v, '1000000000000000000000000') <= 0);
    }
    public static function fields(array $value, array $allowed): void
    {
        if (array_diff(array_keys($value), $allowed)) throw new \InvalidArgumentException('Unsupported input fields.');
    }
    public static function invoiceAsset(mixed $v): bool
    {
        if (self::asset($v)) return true;
        if (!is_array($v) || array_diff(array_keys($v), ['kind', 'master_address', 'symbol', 'decimals'])) return false;
        return ($v['kind'] ?? '') === 'jetton' && is_string($v['master_address'] ?? null) && preg_match('/^(?:-?\d+:[a-f0-9]{64}|[A-Za-z0-9_+\/-]{48})$/iD', $v['master_address']) === 1
            && is_string($v['symbol'] ?? null) && preg_match('/^[A-Za-z0-9][A-Za-z0-9 ._-]{0,31}$/D', $v['symbol']) === 1
            && is_int($v['decimals'] ?? null) && $v['decimals'] >= 0 && $v['decimals'] <= 30;
    }
    public static function token(array $v): bool
    {
        if (!array_key_exists('token', $v)) return (($v['asset'] ?? '') === 'TON' && ($v['decimals'] ?? null) === 9) || (($v['asset'] ?? '') === 'USDT' && ($v['decimals'] ?? null) === 6);
        $t = $v['token'];
        if (!is_array($t) || ($t['id'] ?? null) !== ($v['asset'] ?? null) || !self::text($t['symbol'] ?? null, 32) || !is_int($t['decimals'] ?? null) || $t['decimals'] < 0 || $t['decimals'] > 30 || $t['decimals'] !== ($v['decimals'] ?? null)) return false;
        if ($v['asset'] === 'TON') return ($t['kind'] ?? '') === 'native' && array_key_exists('master_address', $t) && $t['master_address'] === null && $t['decimals'] === 9;
        return ($t['kind'] ?? '') === 'jetton' && is_string($t['master_address'] ?? null) && preg_match('/^-?\d+:[a-f0-9]{64}$/iD', $t['master_address']) === 1;
    }
    public static function transaction(mixed $v): bool
    {
        if ($v === null) return true;
        return is_array($v) && self::text($v['tx_hash'] ?? null) && array_key_exists('from_address', $v) && ($v['from_address'] === null || self::text($v['from_address']))
            && self::text($v['to_address'] ?? null) && is_array($v['metadata'] ?? null) && self::text($v['metadata']['lt'] ?? null)
            && self::text($v['metadata']['message_hash'] ?? null) && array_key_exists('masterchain_block', $v['metadata']) && ($v['metadata']['masterchain_block'] === null || self::time($v['metadata']['masterchain_block']));
    }
    public static function payment(array $v): bool
    {
        return self::id($v['invoice_id'] ?? null) && self::id($v['gateway_id'] ?? null) && self::id($v['key_id'] ?? null)
            && self::text($v['reference'] ?? null, 128) && ($v['blockchain'] ?? '') === 'ton' && self::network($v['network'] ?? null)
            && self::text($v['address'] ?? null, 128) && self::asset($v['asset'] ?? null) && self::amount($v['amount'] ?? null) && self::token($v)
            && in_array($v['status'] ?? '', ['pending', 'paid', 'expired', 'review'], true)
            && array_key_exists('receipt_id', $v) && ($v['receipt_id'] === null || (is_string($v['receipt_id']) && preg_match('/^[A-Za-z0-9_:+\/=-]{1,256}$/D', $v['receipt_id']) === 1))
            && array_key_exists('paid_at_ms', $v) && ($v['paid_at_ms'] === null || self::time($v['paid_at_ms']))
            && self::text($v['return_url'] ?? null) && array_key_exists('transaction', $v) && self::transaction($v['transaction']);
    }
    public static function invoice(array $v): bool
    {
        return self::payment($v) && self::text($v['comment'] ?? null) && self::time($v['created_at_ms'] ?? null) && self::time($v['expires_at_ms'] ?? null)
            && array_key_exists('last_checked_at_ms', $v) && ($v['last_checked_at_ms'] === null || self::time($v['last_checked_at_ms']))
            && (!array_key_exists('verification_pending', $v) || is_bool($v['verification_pending']))
            && (!array_key_exists('verification_needs_attention', $v) || is_bool($v['verification_needs_attention']));
    }
}
