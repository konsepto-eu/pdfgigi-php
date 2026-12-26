<?php

declare(strict_types=1);

namespace PdfGigi\Tests;

use PdfGigi\Exception\SignatureException;
use PdfGigi\Webhook;
use PHPUnit\Framework\TestCase;

final class WebhookTest extends TestCase
{
    private const SECRET = 'whsec_test';
    private const BODY = '{"id":"pdf_1","status":"done"}';
    private const T = 1800000000;

    private static function sign(string $secret, string $body, int $t = self::T): string
    {
        return "t={$t},v1=" . hash_hmac('sha256', "{$t}.{$body}", $secret);
    }

    public function testValid(): void
    {
        self::assertSame(['id' => 'pdf_1', 'status' => 'done'], Webhook::verify(self::BODY, self::sign(self::SECRET, self::BODY), self::SECRET, now: self::T));
    }

    public function testTampered(): void
    {
        $this->expectException(SignatureException::class);
        Webhook::verify(str_replace('done', 'failed', self::BODY), self::sign(self::SECRET, self::BODY), self::SECRET, now: self::T);
    }

    public function testWrongSecret(): void
    {
        $this->expectException(SignatureException::class);
        Webhook::verify(self::BODY, self::sign('other', self::BODY), self::SECRET, now: self::T);
    }

    public function testOldAndMalformed(): void
    {
        $old = self::sign(self::SECRET, self::BODY, self::T - 301);
        self::assertSame('done', Webhook::verify(self::BODY, $old, self::SECRET, 600, self::T)['status']);
        foreach ([[$old, 'too old'], ['v1=abc', 'malformed'], [null, 'missing']] as [$header, $words]) {
            try {
                Webhook::verify(self::BODY, $header, self::SECRET, now: self::T);
                self::fail('no exception');
            } catch (SignatureException $e) {
                self::assertStringContainsString($words, $e->getMessage());
            }
        }
    }
}
