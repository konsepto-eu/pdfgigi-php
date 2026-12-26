<?php

declare(strict_types=1);

namespace PdfGigi;

use PdfGigi\Exception\SignatureException;

/** Checks the signature of the API's webhook calls. */
final class Webhook
{
    /** The header the API signs its webhook calls with. */
    public const SIGNATURE_HEADER = 'X-Webhook-Signature';

    /**
     * Checks X-Webhook-Signature (`t={unix seconds},v1={hex HMAC-SHA256}` of `{t}.{raw body}` with
     * the account's webhook secret) and returns the decoded JSON body. Pass the raw body exactly as
     * it arrived (file_get_contents('php://input')). Calls signed longer ago than $toleranceSeconds
     * are rejected (each attempt is signed when it is sent).
     *
     * @return array<string, mixed>
     *
     * @throws SignatureException
     */
    public static function verify(
        string $rawBody,
        ?string $signatureHeader,
        string $secret,
        int $toleranceSeconds = 300,
        ?int $now = null,
    ): array {
        if ($signatureHeader === null || $signatureHeader === '') {
            throw new SignatureException('The signature header is missing.');
        }
        $t = null;
        $v1 = [];
        foreach (explode(',', $signatureHeader) as $part) {
            $pair = explode('=', $part, 2);
            if (count($pair) !== 2) {
                continue;
            }
            $key = trim($pair[0]);
            $value = trim($pair[1]);
            if ($key === 't') {
                $t = $value;
            } elseif ($key === 'v1') {
                $v1[] = $value;
            }
        }
        if ($t === null || !ctype_digit($t) || $v1 === []) {
            throw new SignatureException('The signature header is malformed.');
        }
        if (abs(($now ?? time()) - (int) $t) > $toleranceSeconds) {
            throw new SignatureException('The signature is too old.');
        }
        $expected = hash_hmac('sha256', $t . '.' . $rawBody, $secret);
        $ok = false;
        foreach ($v1 as $given) {
            if (hash_equals($expected, $given)) {
                $ok = true;
            }
        }
        if (!$ok) {
            throw new SignatureException('The signature does not match.');
        }
        $data = json_decode($rawBody, true);
        if (!is_array($data)) {
            throw new SignatureException('The body is not a JSON object.');
        }

        return $data;
    }
}
