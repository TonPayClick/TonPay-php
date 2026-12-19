<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

use TonPay\TonPayClient;
use TonPay\WebhookVerifier;
use TonPay\Http\TransportInterface;
use TonPay\Http\Response;
use TonPay\Exception\ApiException;
use TonPay\Exception\TransportException;
use TonPay\Exception\WebhookException;

error_reporting(E_ALL);
set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    if (!(error_reporting() & $severity)) return false;
    throw new ErrorException($message, 0, $severity, $file, $line);
});
$checks = 0;
function check(bool $condition, string $name): void { global $checks; $checks++; if (!$condition) throw new RuntimeException('FAILED: ' . $name); }
function throws(callable $fn, string $class, ?string $code = null): Throwable {
    try { $fn(); } catch (Throwable $e) { check($e instanceof $class, 'Expected ' . $class . ', got ' . get_class($e) . ': ' . $e->getMessage()); if ($code !== null) check($e->errorCode === $code, 'Error code ' . $code); return $e; }
    throw new RuntimeException('Expected exception: ' . $class);
}
final class FakeTransport implements TransportInterface {
    public array $calls = []; public ?Response $response = null; public ?Throwable $failure = null;
    public function send(string $method, string $url, array $headers, ?string $body, int $timeoutMs): Response {
        $this->calls[] = compact('method','url','headers','body','timeoutMs');
        if ($this->failure) throw $this->failure;
        return $this->response ?? jsonResponse(fixtureInvoice());
    }
}
function jsonResponse(array $data, int $status = 200, array $headers = []): Response { return new Response($status, $headers + ['Content-Type'=>'application/json; charset=utf-8'], json_encode((object)$data, JSON_THROW_ON_ERROR)); }
$key = 'sk_test_abc.def.ghi'; $live = 'sk_live_abc.def.ghi';
$fake = new FakeTransport(); $client = new TonPayClient($key, transport: $fake);
check($client->network === 'testnet' && (new TonPayClient($live))->network === 'mainnet', 'Credential networks');
check($client->baseUrl === 'https://tonpay.click', 'Default origin');
check(!str_contains(print_r($client, true), $key), 'Debug output redacts key');
foreach (['sk_invalid', "sk_test_abc.def.ghi\n",'sk_test_' . str_repeat('a',8193) . '.b.c'] as $bad) throws(fn()=>new TonPayClient($bad), InvalidArgumentException::class);
foreach (['http://example.com','https://user:pass@example.com','https://example.com/path','https://example.com?x','https://example.com#x','https://example.com\\evil','https://example.com/ ','ftp://example.com','http://localhost'] as $bad) throws(fn()=>new TonPayClient($key, $bad), InvalidArgumentException::class);
check((new TonPayClient($key,'https://EXAMPLE.com:8443/'))->baseUrl === 'https://example.com:8443','Normalize origin');
throws(fn()=>new TonPayClient($key, timeoutMs: 0), InvalidArgumentException::class);
$input = ['reference'=>'order-1','address'=>'0:' . str_repeat('a',64),'asset'=>'TON','amount'=>'1000000000','return_url'=>'https://shop.example/return','ipn_callback_url'=>'https://shop.example/ipn'];
$idem = 'order-1-payment-key';
check($client->createInvoice($input,$idem)['invoice_id'] === 'inv_1','Create invoice');
$call = $fake->calls[0];
check($call['method'] === 'POST' && $call['url'] === 'https://tonpay.click/v1/invoices', 'Create request');
check($call['headers']['Authorization'] === 'Bearer ' . $key && $call['headers']['Idempotency-Key'] === $idem, 'Request credentials and idempotency');
check(json_decode($call['body'],true) === $input && !str_contains($call['body'],'network'), 'Exact input and no network field');
$client->createInvoice($input,$idem, 2500); check(end($fake->calls)['timeoutMs'] === 2500,'Per-request timeout');
foreach ([1,1.0,'0','01','-1','1.5','1e9','1000000000000000000000001'] as $bad) throws(fn()=> $client->createInvoice(array_replace($input,['amount'=>$bad]),$idem), InvalidArgumentException::class);
$client->createInvoice(array_replace($input,['amount'=>'1000000000000000000000000']),$idem); check(true,'Maximum amount accepted');
throws(fn()=> $client->createInvoice($input,'short'), InvalidArgumentException::class);
throws(fn()=> $client->createInvoice($input+['network'=>'testnet'],$idem), InvalidArgumentException::class);
throws(fn()=> $client->createInvoice(array_replace($input,['reference'=>"bad\xff"]),$idem), InvalidArgumentException::class);
$custom = ['kind'=>'jetton','master_address'=>'0:' . str_repeat('b',64),'symbol'=>'CUSTOM','decimals'=>6];
$token = ['id'=>'jetton_custom','kind'=>'jetton','master_address'=>$custom['master_address'],'symbol'=>'CUSTOM','decimals'=>6];
$fake->response = jsonResponse(fixtureInvoice(['asset'=>'jetton_custom','decimals'=>6,'token'=>$token]));
check($client->createInvoice(array_replace($input,['asset'=>$custom]),$idem)['token'] === $token,'Custom Jetton round trip');
throws(fn()=> $client->createInvoice(array_replace($input,['asset'=>array_replace($custom,['decimals'=>31])]),$idem), InvalidArgumentException::class);
throws(fn()=> $client->createInvoice(array_replace($input,['asset'=>$custom+['unknown'=>1]]),$idem), InvalidArgumentException::class);
$fake->response = null;
$client->getInvoice('inv_1'); check(end($fake->calls)['method'] === 'GET','Get invoice');
$client->requestVerification('inv_1'); check(str_ends_with(end($fake->calls)['url'],'/inv_1/verify') && end($fake->calls)['method'] === 'POST','Verification scheduling');
throws(fn()=> $client->getInvoice('../secret'), InvalidArgumentException::class);
$fake->response = jsonResponse(['data'=>[fixtureInvoice()],'pagination'=>['page'=>1,'limit'=>25,'has_more'=>false]]);
$client->listInvoices(['reference'=>'hello world','created_from'=>0,'network'=>'testnet']);
check(str_contains(end($fake->calls)['url'],'reference=hello%20world'),'Filter encoding');
foreach ([['network'=>'mainnet'],['page'=>10001],['limit'=>101],['created_from'=>2,'created_to'=>1],['unknown'=>1],['status'=>'failed']] as $filters) throws(fn()=> $client->listInvoices($filters), InvalidArgumentException::class);
$fake->response = jsonResponse(['success'=>true,'event'=>'test.webhook','event_id'=>'evt_1','http_status'=>200]);
$client->sendTestWebhook(); check(end($fake->calls)['body'] === '{}','Empty webhook input serialized as object');
$client->sendTestWebhook(['ipn_callback_url'=>'https://shop.example/ipn']); check(true,'Explicit IPN test');
throws(fn()=> $client->sendTestWebhook(['invoice_id'=>'inv_1','ipn_callback_url'=>'https://shop.example/ipn']), InvalidArgumentException::class);
$fake->response = jsonResponse(['merchant_id'=>'merchant_1','gateway_id'=>'gw_1','blockchain'=>'ton','network'=>'testnet','status'=>'active','wallet'=>null,'plan'=>['active'=>true]]);
check($client->getMe()['gateway_id'] === 'gw_1','Profile');
$catalog = ['id'=>'TON','kind'=>'native','master_address'=>null,'symbol'=>'TON','decimals'=>9,'network'=>'testnet','blockchain'=>'ton'];
$fake->response = jsonResponse(['data'=>[$catalog]]); check($client->getTokens()['data'][0]['id'] === 'TON','Token catalog');
$fake->response = jsonResponse(['status'=>'ok']); $client->health(); check(!isset(end($fake->calls)['headers']['Authorization']),'Health sends no API key');
$fake->response = jsonResponse(['error'=>['code'=>'rate_limited','message'=>'Slow down.','param'=>'amount'],'request_id'=>'req_1'],429,['Retry-After'=>'30']);
$e = throws(fn()=> $client->getInvoice('inv_1'),ApiException::class,'rate_limited');
check($e->statusCode === 429 && $e->retryAfter === '30' && $e->requestId === 'req_1' && $e->parameter === 'amount','Typed API error details');
$fake->response = new Response(502,['X-Request-Id'=>'req_2'],'<html>proxy</html>');
$e = throws(fn()=> $client->getInvoice('inv_1'),ApiException::class,'http_error'); check($e->requestId === 'req_2','Request ID header fallback');
foreach ([new Response(200,['Content-Type'=>'application/json'],'[]'),new Response(200,['Content-Type'=>'text/html'],'{}'),new Response(200,['Content-Type'=>'application/json'],'{'),new Response(200,[],str_repeat('x',1048577)),jsonResponse(fixtureInvoice(['network'=>'mainnet'])),jsonResponse(fixtureInvoice(['amount'=>1000])),jsonResponse(fixtureInvoice(['transaction'=>['tx_hash'=>'x']]))] as $response) {
    $fake->response = $response; throws(fn()=> $client->getInvoice('inv_1'),TransportException::class,'invalid_response');
}
$fake->failure = new RuntimeException('sensitive adapter internals');
$count = count($fake->calls); $e = throws(fn()=> $client->getInvoice('inv_1'),TransportException::class,'network_error');
check(count($fake->calls) === $count+1 && !str_contains($e->getMessage(),'sensitive'),'No auto retries or adapter exception leakage');
$fake->failure = new TransportException('Timed out.','timeout'); throws(fn()=> $client->getInvoice('inv_1'),TransportException::class,'timeout'); $fake->failure = null;

// Match the Node client's byte-exact signing contract.
$secret = 'whsec_' . str_repeat('a',64);
$event = fixtureInvoice(['status'=>'paid','receipt_id'=>'receipt:ton/testnet:1','paid_at_ms'=>1700000000000,'transaction'=>['tx_hash'=>'tx_1','from_address'=>null,'to_address'=>$input['address'],'metadata'=>['lt'=>'1','message_hash'=>'msg_1','masterchain_block'=>null]]])
    + ['event_id'=>'evt_1','secret_version'=>1,'type'=>'payment.confirmed','version'=>1];
$headers = ['X-Gateway-Id'=>'gw_1','X-Gateway-Key-Id'=>'key_1','X-Gateway-Event-Id'=>'evt_1','X-Gateway-Timestamp'=>(string)time(),'X-Gateway-Secret-Version'=>'1'];
function sign(array $event, array $headers, string $secret): array {
    $raw = json_encode($event,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
    $headers['X-Gateway-Signature'] = 'v1=' . hash_hmac('sha256',implode("\n",['v1',$headers['X-Gateway-Key-Id'],$headers['X-Gateway-Event-Id'],$headers['X-Gateway-Timestamp'],$raw]),$secret);
    return [$raw,$headers];
}
[$raw,$signed] = sign($event,$headers,$secret);
check(WebhookVerifier::verify($raw,$signed,$secret,'gw_1','testnet')['event_id'] === 'evt_1','Payment webhook');
check($client->verifyWebhook($raw,$signed,$secret,'gw_1')['network'] === 'testnet','Client scopes webhook network');
$lower = array_change_key_case($signed,CASE_LOWER); $lower = array_map(fn($v)=>[$v],$lower);
check(WebhookVerifier::verify($raw,$lower,$secret)['event_id'] === 'evt_1','Case insensitive and PSR-style headers');
check(WebhookVerifier::readHeaders($signed)['gatewayId'] === 'gw_1','Untrusted routing hints');
throws(fn()=> WebhookVerifier::verify($raw . ' ',$signed,$secret),WebhookException::class,'invalid_signature');
throws(fn()=> WebhookVerifier::verify($raw,$signed,'whsec_' . str_repeat('b',64)),WebhookException::class,'invalid_signature');
throws(fn()=> WebhookVerifier::verify($raw,$signed,$secret,'gw_other'),WebhookException::class,'scope_mismatch');
throws(fn()=> (new TonPayClient($live))->verifyWebhook($raw,$signed,$secret),WebhookException::class,'scope_mismatch');
throws(fn()=> WebhookVerifier::verify(str_repeat('x',65537),$signed,$secret),WebhookException::class,'body_too_large');
throws(fn()=> WebhookVerifier::verify($raw,$signed,'bad'),InvalidArgumentException::class);
throws(fn()=> WebhookVerifier::verify($raw,$signed,$secret,toleranceSeconds:301),InvalidArgumentException::class);
$duplicate = $signed; $duplicate['x-gateway-id'] = 'gw_1'; throws(fn()=> WebhookVerifier::verify($raw,$duplicate,$secret),WebhookException::class,'invalid_headers');
$duplicate = $signed; $duplicate['X-Gateway-Id'] = ['gw_1','gw_1']; throws(fn()=> WebhookVerifier::verify($raw,$duplicate,$secret),WebhookException::class,'invalid_headers');
[$r,$h] = sign($event,array_replace($headers,['X-Gateway-Timestamp'=>(string)(time()-301)]),$secret); throws(fn()=> WebhookVerifier::verify($r,$h,$secret),WebhookException::class,'timestamp_out_of_range');
[$r,$h] = sign($event,array_replace($headers,['X-Gateway-Timestamp'=>(string)(time()+301)]),$secret); throws(fn()=> WebhookVerifier::verify($r,$h,$secret),WebhookException::class,'timestamp_out_of_range');
foreach ([['secret_version'=>2],['event_id'=>'different'],['key_id'=>'different'],['gateway_id'=>'different']] as $change) {
    [$r,$h] = sign(array_replace($event,$change),$headers,$secret); throws(fn()=> WebhookVerifier::verify($r,$h,$secret),WebhookException::class,'identity_mismatch');
}
foreach ([['amount'=>1],['status'=>'expired'],['version'=>0],['test'=>false],['transaction'=>[]],['token'=>null]] as $change) {
    [$r,$h] = sign(array_replace($event,$change),$headers,$secret); throws(fn()=> WebhookVerifier::verify($r,$h,$secret),WebhookException::class,'invalid_payload');
}
[$r,$h] = sign(array_replace($event,['type'=>'payment.completed']),$headers,$secret); throws(fn()=> WebhookVerifier::verify($r,$h,$secret),WebhookException::class,'unsupported_event');
$test = ['event_id'=>'evt_1','gateway_id'=>'gw_1','key_id'=>'key_1','secret_version'=>1,'network'=>'testnet','blockchain'=>'ton','type'=>'test.webhook','test'=>true,'created_at_ms'=>1700000000000];
[$r,$h] = sign($test,$headers,$secret); check(WebhookVerifier::verify($r,$h,$secret)['type'] === 'test.webhook','Test webhook');
$customEvent = array_replace($event,['asset'=>'jetton_custom','decimals'=>6,'token'=>$token]);
[$r,$h] = sign($customEvent,$headers,$secret); check(WebhookVerifier::verify($r,$h,$secret)['token']['master_address'] === $custom['master_address'],'Custom Jetton webhook');

// Actual cURL transport against a temporary local PHP HTTP server (no live payment calls).
$socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if (!$socket) throw new RuntimeException('Cannot allocate local test port.');
$address = stream_socket_get_name($socket,false); fclose($socket);
$log = tempnam(sys_get_temp_dir(),'tonpay-http-');
$process = proc_open([PHP_BINARY,'-S',$address,__DIR__ . '/router.php'],[0=>['pipe','r'],1=>['file',$log,'a'],2=>['file',$log,'a']],$pipes,__DIR__,null,['bypass_shell'=>true]);
if (!is_resource($process)) throw new RuntimeException('Cannot start local test HTTP server.');
try {
    fclose($pipes[0]); $ready = false;
    for ($i=0;$i<100;$i++) { $probe = @stream_socket_client('tcp://' . $address,$errno,$errstr,0.05); if ($probe) { fclose($probe); $ready = true; break; } usleep(20000); }
    check($ready,'HTTP fixture starts');
    $http = new TonPayClient($key,'http://' . $address,allowInsecureLocalhost:true);
    $received = $http->createInvoice($input,$idem);
    check($received['observed']['body'] === $input && $received['observed']['idempotency_key'] === $idem && $received['observed']['authorization'] === 'Bearer ' . $key,'Real cURL JSON and headers');
    check($http->health()['authorization'] === null,'Real cURL unauthenticated health');
    $e = throws(fn()=> $http->getInvoice('redirect'),ApiException::class,'http_error'); check($e->statusCode === 302,'cURL never follows redirects');
    throws(fn()=> $http->getInvoice('large'),TransportException::class,'invalid_response');
    throws(fn()=> $http->getInvoice('html'),TransportException::class,'invalid_response');
    $e = throws(fn()=> $http->getInvoice('rate'),ApiException::class,'rate_limited'); check($e->retryAfter === '30','Real Retry-After header');
    throws(fn()=> $http->getInvoice('slow',50),TransportException::class,'timeout');
} finally {
    proc_terminate($process); proc_close($process); if (is_file($log)) unlink($log);
}
echo "$checks checks passed (including real local HTTP transport).\n";
