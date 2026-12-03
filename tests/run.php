<?php
// php tests/run.php                                   offline checks
// XPAYZ_BASE=http://127.0.0.1:3291 XPAYZ_KEY=xpz_test_… php tests/run.php   also against a running XpayZ backend (never a live key)
declare(strict_types=1);
require __DIR__ . '/../autoload.php';

use XpayZ\ApiError;
use XpayZ\Client;
use XpayZ\SignatureError;
use XpayZ\Webhook;

$pass = 0;
$fail = 0;
function check(string $name, bool $ok): void
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . "\n";
}
function throws(callable $fn, callable $match): bool
{
    try {
        $fn();
    } catch (\Throwable $e) {
        return (bool) $match($e);
    }
    return false;
}
const KEY = 'xpz_test_0123456789abcdef.AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA';
function fake(array $responses, array &$calls): callable
{
    return static function ($method, $url, $headers, $body) use (&$responses, &$calls) {
        $calls[] = compact('method', 'url', 'headers', 'body');
        $next = array_shift($responses);
        if ($next instanceof \Throwable) {
            throw $next;
        }
        return ['status' => $next[0], 'body' => is_string($next[1]) ? $next[1] : json_encode($next[1])];
    };
}

// Construction
check('refuses a bad key', throws(function () { new Client('sk_live_x'); }, function ($e) { return $e instanceof \InvalidArgumentException; }));
check('refuses plain http to another host', throws(function () { new Client(KEY, 'http://api.example.com'); }, function ($e) { return $e instanceof \InvalidArgumentException; }));
check('refuses credentials in the address', throws(function () { new Client(KEY, 'https://u:p@api.example.com'); }, function ($e) { return $e instanceof \InvalidArgumentException; }));
check('allows http on this computer', (new Client(KEY, 'http://127.0.0.1:3291'))->mode() === 'sandbox');

// Request shape
$calls = [];
$x = new Client(KEY, 'https://api.example.com/', 15, 2, fake([[201, ['id' => 'cs_1', 'status' => 'open']]], $calls));
$s = $x->createCheckoutSession(['player_ref' => 'p1', 'asset' => 'USDT_TRON', 'method' => 'address', 'amount' => '10.00']);
check('create returns the session', $s['id'] === 'cs_1');
check('POST to the right URL with the key', $calls[0]['method'] === 'POST' && $calls[0]['url'] === 'https://api.example.com/v1/checkout/sessions' && $calls[0]['headers']['Authorization'] === 'Bearer ' . KEY);
check('random idempotency key when none given', (bool) preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $calls[0]['headers']['Idempotency-Key']));
check('JSON body with string amount', json_decode($calls[0]['body'], true)['amount'] === '10.00');

// Retries with the same key, then success
$calls = [];
$x = new Client(KEY, Client::DEFAULT_BASE, 15, 2, fake([new ApiError('network_error', 0, 'reset'), [503, ['code' => 'unavailable']], [201, ['id' => 'cs_2']]], $calls));
$x->createCheckoutSession(['player_ref' => 'p', 'asset' => 'USDT_BSC', 'method' => 'address'], 'order-42');
check('retries network trouble and 503', count($calls) === 3);
check('every retry reuses the idempotency key', count(array_unique(array_map(function ($c) { return $c['headers']['Idempotency-Key']; }, $calls))) === 1 && $calls[0]['headers']['Idempotency-Key'] === 'order-42');

// 4xx: no retry, error details kept
$calls = [];
$x = new Client(KEY, Client::DEFAULT_BASE, 15, 2, fake([[422, ['code' => 'below_minimum', 'detail' => 'At least 1.00', 'request_id' => 'req-9']]], $calls));
check('4xx becomes ApiError with code, detail, request id', throws(function () use ($x) { $x->createCheckoutSession(['player_ref' => 'p', 'asset' => 'USDT_BSC', 'method' => 'address', 'amount' => '0.1']); }, function ($e) {
    return $e instanceof ApiError && $e->errorCode === 'below_minimum' && $e->status === 422 && $e->detail === 'At least 1.00' && $e->requestId === 'req-9' && !$e->isTransient();
}));
check('4xx is not retried', count($calls) === 1);
$calls = [];
$x = new Client(KEY, Client::DEFAULT_BASE, 15, 1, fake([new ApiError('network_error', 0), new ApiError('network_error', 0)], $calls));
check('gives up after maxRetries', throws(function () use ($x) { $x->registry(); }, function ($e) { return $e instanceof ApiError && $e->errorCode === 'network_error'; }) && count($calls) === 2);
$calls = [];
$x = new Client(KEY, Client::DEFAULT_BASE, 15, 2, fake([[302, '']], $calls));
check('a redirect is an error', throws(function () use ($x) { $x->getPayment('x'); }, function ($e) { return $e instanceof ApiError && $e->errorCode === 'http_302'; }));

// Paths and paging
$calls = [];
$x = new Client(KEY, Client::DEFAULT_BASE, 15, 2, fake([[200, ['data' => [['id' => 'a'], ['id' => 'b']], 'next_cursor' => 'c2']], [200, ['data' => [['id' => 'c']], 'next_cursor' => null]], [200, ['id' => 'z']]], $calls));
$ids = [];
foreach ($x->allPayments('p 1') as $p) {
    $ids[] = $p['id'];
}
check('allPayments pages through next_cursor', $ids === ['a', 'b', 'c'] && strpos($calls[0]['url'], '?player_ref=p%201') !== false && strpos($calls[1]['url'], 'cursor=c2') !== false);
$x->getCheckoutSession('../admin');
check('ids are URL-encoded', substr($calls[2]['url'], -strlen('/v1/checkout/sessions/..%2Fadmin')) === '/v1/checkout/sessions/..%2Fadmin');

// Webhooks
$body = json_encode(['id' => 'evt_1', 'type' => 'session.paid', 'state_version' => 3, 'data' => ['id' => 'cs_1']]);
$now = 1800000000;
$header = Webhook::sign('whsec_new', $body, $now);
check('webhook: valid', Webhook::verify('whsec_new', $header, $body, 300, $now)['type'] === 'session.paid');
$both = $header . ',' . explode(',', Webhook::sign('whsec_old', $body, $now))[1];
check('webhook: either secret during rotation', Webhook::verify(['whsec_old'], $both, $body, 300, $now)['id'] === 'evt_1' && Webhook::verify(['whsec_new', 'whsec_old'], $both, $body, 300, $now)['id'] === 'evt_1');
$sigErr = function ($e) { return $e instanceof SignatureError; };
check('webhook: wrong secret refused', throws(function () use ($header, $body, $now) { Webhook::verify('whsec_wrong', $header, $body, 300, $now); }, $sigErr));
check('webhook: changed body refused', throws(function () use ($header, $body, $now) { Webhook::verify('whsec_new', $header, str_replace('cs_1', 'cs_2', $body), 300, $now); }, $sigErr));
check('webhook: 301 s old refused (replay)', throws(function () use ($header, $body, $now) { Webhook::verify('whsec_new', $header, $body, 300, $now + 301); }, $sigErr));
check('webhook: missing or malformed header refused', throws(function () use ($body, $now) { Webhook::verify('whsec_new', null, $body, 300, $now); }, $sigErr) && throws(function () use ($body, $now) { Webhook::verify('whsec_new', 'v1=abc', $body, 300, $now); }, $sigErr));
// The shared vector lives in sdk/fixtures in the development repo and next to this file in the published package.
$vectorFile = is_file(__DIR__ . '/webhook-vector.json') ? __DIR__ . '/webhook-vector.json' : __DIR__ . '/../../fixtures/webhook-vector.json';
$v = json_decode((string) file_get_contents($vectorFile), true);
check('webhook: accepts a signature made by the XpayZ backend itself', Webhook::verify($v['secret'], $v['header'], $v['body'], 300, $v['time'])['data']['amount'] === '12.50');

// Against a running backend
$base = getenv('XPAYZ_BASE');
$key = getenv('XPAYZ_KEY');
if ($base && $key && strpos($key, 'xpz_live_') !== 0) {
    $x = new Client($key, $base);
    $coin = null;
    foreach ($x->registry()['data'] as $a) {
        if ($a['enabled']) {
            $coin = $a['id'];
            break;
        }
    }
    check('live: an accepted coin', $coin !== null);
    $player = 'sdk-php-' . bin2hex(random_bytes(4));
    $idem = bin2hex(random_bytes(16));
    $params = ['player_ref' => $player, 'asset' => $coin, 'method' => 'address', 'amount' => '25.00', 'order_ref' => 'php-order-1'];
    $s = $x->createCheckoutSession($params, $idem);
    check('live: session awaiting payment, with address and client token', $s['status'] === 'awaiting_payment' && $s['address'] && $s['client_token']);
    check('live: same idempotency key, same session', $x->createCheckoutSession($params, $idem)['id'] === $s['id']);
    check('live: same key, different details refused', throws(function () use ($x, $params, $idem) { $x->createCheckoutSession(['amount' => '26.00'] + $params, $idem); }, function ($e) { return $e instanceof ApiError && $e->status >= 400 && $e->status < 500; }));
    $read = $x->getCheckoutSession($s['id']);
    check('live: retrieve shows refs, not the client token', $read['id'] === $s['id'] && $read['order_ref'] === 'php-order-1' && $read['player_ref'] === $player && !isset($read['client_token']));
    check('live: cancel', $x->cancelCheckoutSession($s['id'])['status'] === 'cancelled');
    $a = $x->createAddress($player, $coin);
    check('live: permanent address per customer', $a['address'] === $s['address'] && $x->createAddress($player, $coin)['address'] === $a['address']);
    check('live: payments list', $x->listPayments($player)['data'] === []);
    check('live: service credit and exceptions', is_array($x->serviceCredit()['data']) && is_array($x->listPaymentExceptions()['data']));
    check('live: unknown session is 404', throws(function () use ($x) { $x->getCheckoutSession('00000000-0000-4000-8000-000000000000'); }, function ($e) { return $e instanceof ApiError && $e->status === 404; }));
    $hook = $x->createWebhookEndpoint('https://example.com/xpayz-php-test', ['session.paid']);
    check('live: webhook endpoint and secret rotation', $hook['id'] && $hook['secret'] && $x->rotateWebhookSecret($hook['id'])['secret'] !== $hook['secret']);
    $wrong = new Client(substr($key, 0, -1) . (substr($key, -1) === 'A' ? 'B' : 'A'), $base);
    check('live: wrong key is 401', throws(function () use ($wrong) { $wrong->registry(); }, function ($e) { return $e instanceof ApiError && $e->errorCode === 'unauthorized'; }));
} else {
    echo "SKIP live checks (set XPAYZ_BASE and XPAYZ_KEY to a sandbox or test backend)\n";
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
