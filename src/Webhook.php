<?php

declare(strict_types=1);

namespace XpayZ;

/**
 * Webhook signature checks.
 *
 * Header: `XpayZ-Signature: t=<unix time>,v1=<hex HMAC-SHA256 of "t.body">`. While a secret is being rotated XpayZ adds a
 * second v1 signed with the previous secret, so either may match.
 */
final class Webhook
{
    /** Deliveries more than 5 minutes old (or ahead) are refused, so a captured request cannot be replayed later. */
    public const TOLERANCE = 300;

    /**
     * Checks a delivery and returns the event as an array.
     *
     * @param string|string[] $secret  The endpoint's signing secret; during a rotation pass [new, old].
     * @param string|null     $header  The XpayZ-Signature header ($_SERVER['HTTP_XPAYZ_SIGNATURE']).
     * @param string          $rawBody The body exactly as received (file_get_contents('php://input')).
     * @throws SignatureError When the signature is missing, wrong or too old.
     */
    public static function verify($secret, ?string $header, string $rawBody, int $tolerance = self::TOLERANCE, ?int $now = null): array
    {
        $secrets = array_values(array_filter((array) $secret, static function ($s) {
            return is_string($s) && $s !== '';
        }));
        if (!$secrets) {
            throw new SignatureError('No webhook secret given.');
        }
        if ($header === null || $header === '') {
            throw new SignatureError('Missing XpayZ-Signature header.');
        }
        $time = null;
        $signatures = [];
        foreach (explode(',', $header) as $part) {
            $pair = explode('=', trim($part), 2);
            if (count($pair) !== 2) {
                continue;
            }
            if ($pair[0] === 't' && preg_match('/^\d{1,12}$/', $pair[1])) {
                $time = (int) $pair[1];
            } elseif ($pair[0] === 'v1' && preg_match('/^[0-9a-f]{64}$/', $pair[1])) {
                $signatures[] = $pair[1];
            }
        }
        if ($time === null || !$signatures) {
            throw new SignatureError('Malformed XpayZ-Signature header.');
        }
        $now = $now ?? time();
        if (abs($now - $time) > $tolerance) {
            throw new SignatureError('Webhook timestamp is outside the allowed window (possible replay).');
        }
        $ok = false;
        foreach ($secrets as $s) {
            $expected = hash_hmac('sha256', $time . '.' . $rawBody, $s);
            foreach ($signatures as $sig) {
                $ok = hash_equals($expected, $sig) || $ok;
            }
        }
        if (!$ok) {
            throw new SignatureError('Webhook signature does not match.');
        }
        $event = json_decode($rawBody, true);
        if (!is_array($event)) {
            throw new SignatureError('Webhook body is not JSON.');
        }
        return $event;
    }

    /** Builds an XpayZ-Signature header, for testing your own webhook handler. */
    public static function sign(string $secret, string $rawBody, ?int $time = null): string
    {
        $time = $time ?? time();
        return 't=' . $time . ',v1=' . hash_hmac('sha256', $time . '.' . $rawBody, $secret);
    }
}
