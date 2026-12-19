<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
header('Content-Type: application/json');
switch ($path) {
    case '/v1/health': echo json_encode(['status'=>'ok', 'authorization'=>$_SERVER['HTTP_AUTHORIZATION'] ?? null]); break;
    case '/v1/invoices/redirect': header('Location: /v1/health', true, 302); echo '{}'; break;
    case '/v1/invoices/large': echo str_repeat('x', 1048577); break;
    case '/v1/invoices/slow': usleep(300000); echo json_encode(fixtureInvoice()); break;
    case '/v1/invoices/html': header('Content-Type: text/html'); echo '<html>proxy</html>'; break;
    case '/v1/invoices/rate': http_response_code(429); header('Retry-After: 30'); echo json_encode(['error'=>['code'=>'rate_limited','message'=>'Slow down.']]); break;
    default:
        $body = json_decode(file_get_contents('php://input'),true);
        echo json_encode(fixtureInvoice(['observed'=>['method'=>$_SERVER['REQUEST_METHOD'],'authorization'=>$_SERVER['HTTP_AUTHORIZATION'] ?? null,'idempotency_key'=>$_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? null,'body'=>$body]]));
}
