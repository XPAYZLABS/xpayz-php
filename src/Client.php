<?php

declare(strict_types=1);

namespace XpayZ;

/**
 * XpayZ API client. Server side only: the API key must never reach a browser.
 *
 *     $xpayz = new XpayZ\Client(getenv('XPAYZ_API_KEY'));
 *     $session = $xpayz->createCheckoutSession([
 *         'player_ref' => 'customer-42', 'asset' => 'USDT_TRON', 'method' => 'address',
 *         'amount' => '25.00', 'order_ref' => 'order-1001',
 *     ], 'order-1001');
 *
 * Amounts are decimal strings ("25.00"), never floats. Every call returns the decoded JSON as an array and throws
 * ApiError on failure. Writes take an idempotency key: the same key does the action once and repeats the first answer,
 * so a retry after a timeout never creates a second session or payout. Network trouble, 429 and 5xx are retried
 * (up to $maxRetries times) with the same key.
 */
class Client
{
    public const VERSION = '0.1.0';
    public const DEFAULT_BASE = 'https://xpayz-client-ui.vercel.app';

    /** @var string */
    private $apiKey;
    /** @var string */
    private $base;
    /** @var int */
    private $timeout;
    /** @var int */
    private $maxRetries;
    /** @var callable fn(string $method, string $url, array $headers, ?string $body, int $timeout): array{status:int, body:string} */
    private $transport;

    /**
     * @param string        $apiKey     Secret key from the console (Developers → API keys): xpz_test_… or xpz_live_….
     * @param string        $baseUrl    XpayZ API address; https only (plain http allowed on this computer for testing).
     * @param int           $timeout    Seconds per attempt.
     * @param int           $maxRetries Extra attempts after network trouble, 429 or 5xx.
     * @param callable|null $transport  Replace the HTTP layer (tests, proxies).
     */
    public function __construct(string $apiKey, string $baseUrl = self::DEFAULT_BASE, int $timeout = 15, int $maxRetries = 2, ?callable $transport = null)
    {
        if (!preg_match('/^xpz_(test|live)_[a-f\d]{16}\.[A-Za-z\d_-]{43}$/', $apiKey)) {
            throw new \InvalidArgumentException('XpayZ: the API key must be a secret key (xpz_test_… or xpz_live_…).');
        }
        $p = parse_url($baseUrl);
        $scheme = strtolower((string) ($p['scheme'] ?? ''));
        $host = (string) ($p['host'] ?? '');
        $local = in_array($host, ['localhost', '127.0.0.1', '[::1]', '::1'], true);
        if (!is_array($p) || $host === '' || isset($p['user']) || isset($p['pass']) || isset($p['query']) || isset($p['fragment'])
            || !($scheme === 'https' || ($scheme === 'http' && $local))) {
            throw new \InvalidArgumentException('XpayZ: baseUrl must be an https:// address.');
        }
        $this->apiKey = $apiKey;
        $this->base = rtrim($baseUrl, '/');
        $this->timeout = max(1, $timeout);
        $this->maxRetries = max(0, min($maxRetries, 5));
        $this->transport = $transport ?? [$this, 'curlSend'];
    }

    /** "sandbox" or "live", from the key. */
    public function mode(): string
    {
        return strpos($this->apiKey, 'xpz_live_') === 0 ? 'live' : 'sandbox';
    }

    // ---- Checkout sessions ----

    /** @param array $params player_ref, asset, method ("address"|"connected"), amount (optional), order_ref (optional) */
    public function createCheckoutSession(array $params, ?string $idempotencyKey = null): array
    {
        return $this->request('POST', '/v1/checkout/sessions', $params, $idempotencyKey);
    }

    public function getCheckoutSession(string $id): array
    {
        return $this->request('GET', '/v1/checkout/sessions/' . rawurlencode($id));
    }

    public function cancelCheckoutSession(string $id, ?string $idempotencyKey = null): array
    {
        return $this->request('POST', '/v1/checkout/sessions/' . rawurlencode($id) . '/cancel', new \stdClass(), $idempotencyKey);
    }

    // ---- Addresses and coins ----

    /** The customer's permanent deposit address on the asset's network (the same one every time). */
    public function createAddress(string $playerRef, string $asset, ?string $idempotencyKey = null): array
    {
        return $this->request('POST', '/v1/addresses', ['player_ref' => $playerRef, 'asset' => $asset], $idempotencyKey);
    }

    /** Coins and networks with your limits. "enabled" = you accept it and XpayZ has it switched on. */
    public function registry(): array
    {
        return $this->request('GET', '/v1/registry');
    }

    // ---- Payments ----

    public function getPayment(string $id): array
    {
        return $this->request('GET', '/v1/payments/' . rawurlencode($id));
    }

    /** Newest first, 50 per page. Pass next_cursor back as $cursor for the next page. */
    public function listPayments(?string $playerRef = null, ?string $cursor = null): array
    {
        return $this->request('GET', '/v1/payments' . self::query(['player_ref' => $playerRef, 'cursor' => $cursor]));
    }

    /** Every payment, page by page: foreach ($xpayz->allPayments() as $payment) … */
    public function allPayments(?string $playerRef = null): \Generator
    {
        $cursor = null;
        do {
            $page = $this->listPayments($playerRef, $cursor);
            foreach ($page['data'] as $payment) {
                yield $payment;
            }
            $cursor = $page['next_cursor'] ?? null;
        } while ($cursor !== null);
    }

    /** Transfers XpayZ saw but could not match to a payment (wrong coin, unknown address, …). */
    public function listPaymentExceptions(?string $cursor = null): array
    {
        return $this->request('GET', '/v1/payment-exceptions' . self::query(['cursor' => $cursor]));
    }

    public function serviceCredit(): array
    {
        return $this->request('GET', '/v1/service-credit');
    }

    // ---- Webhooks and controls ----

    /** Returns the signing secret once. Store it; XpayZ cannot show it again. */
    public function createWebhookEndpoint(string $url, array $events, ?string $idempotencyKey = null): array
    {
        return $this->request('POST', '/v1/webhook-endpoints', ['url' => $url, 'events' => array_values($events)], $idempotencyKey);
    }

    /** New secret now; the old one keeps signing too for 24 hours. */
    public function rotateWebhookSecret(string $id, ?string $idempotencyKey = null): array
    {
        return $this->request('POST', '/v1/webhook-endpoints/' . rawurlencode($id) . '/rotate-secret', new \stdClass(), $idempotencyKey);
    }

    /** Stops new payments and outgoing transfers at once. Only the Owner (in the console) turns it off. */
    public function emergencyStop(?string $idempotencyKey = null): array
    {
        return $this->request('POST', '/v1/controls/emergency-stop', new \stdClass(), $idempotencyKey);
    }

    // ---- Payouts ----

    /** @param array $params asset, destination, amount, merchant_ref, customer_ref (optional). Follows your approval rules. */
    public function createPayout(array $params, ?string $idempotencyKey = null): array
    {
        return $this->request('POST', '/v1/payouts', $params, $idempotencyKey);
    }

    public function getPayout(string $id): array
    {
        return $this->request('GET', '/v1/payouts/' . rawurlencode($id));
    }

    /** Up to 1000 rows. $preview = true checks the rows and creates nothing. */
    public function createPayoutBatch(array $rows, bool $preview = false, ?string $idempotencyKey = null): array
    {
        return $this->request('POST', '/v1/payout-batches', ['rows' => array_values($rows), 'preview' => $preview], $idempotencyKey);
    }

    // ---- HTTP ----

    private static function query(array $q): string
    {
        $q = array_filter($q, static function ($v) {
            return $v !== null;
        });
        return $q ? '?' . http_build_query($q, '', '&', PHP_QUERY_RFC3986) : '';
    }

    /** @param array|object|null $body */
    private function request(string $method, string $path, $body = null, ?string $idempotencyKey = null): array
    {
        $headers = [
            'Authorization' => 'Bearer ' . $this->apiKey,
            'Accept' => 'application/json',
            'User-Agent' => 'xpayz-php/' . self::VERSION,
        ];
        $payload = null;
        if ($method === 'POST') {
            $headers['Content-Type'] = 'application/json';
            $headers['Idempotency-Key'] = $idempotencyKey ?? self::uuid();
            $payload = json_encode($body ?? new \stdClass(), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        }
        for ($attempt = 0; ; $attempt++) {
            try {
                $response = call_user_func($this->transport, $method, $this->base . $path, $headers, $payload, $this->timeout);
                $status = (int) $response['status'];
                $data = json_decode((string) $response['body'], true);
                if ($status >= 200 && $status < 300) {
                    if (!is_array($data)) {
                        throw new ApiError('invalid_response', $status);
                    }
                    return $data;
                }
                $error = new ApiError(
                    is_array($data) && is_string($data['code'] ?? null) ? $data['code'] : 'http_' . $status,
                    $status,
                    is_array($data) && is_string($data['detail'] ?? null) ? $data['detail'] : null,
                    is_array($data) && is_string($data['request_id'] ?? null) ? $data['request_id'] : null
                );
            } catch (ApiError $e) {
                if ($e->status !== 0) {
                    throw $e;
                }
                $error = $e;
            }
            if (!$error->isTransient() || $attempt >= $this->maxRetries) {
                throw $error;
            }
            usleep((int) (min(250 * (2 ** $attempt), 2000) * 1000 + random_int(0, 100000)));
        }
    }

    /** Default transport: cURL, TLS verified, redirects never followed (the key must not go to another address). */
    public function curlSend(string $method, string $url, array $headers, ?string $body, int $timeout): array
    {
        $ch = curl_init($url);
        $lines = [];
        foreach ($headers as $k => $v) {
            $lines[] = $k . ': ' . $v;
        }
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT => min(10, $timeout),
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $out = curl_exec($ch);
        if ($out === false) {
            $message = curl_error($ch);
            curl_close($ch);
            throw new ApiError('network_error', 0, $message);
        }
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return ['status' => $status, 'body' => (string) $out];
    }

    private static function uuid(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }
}
