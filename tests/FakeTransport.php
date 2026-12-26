<?php

declare(strict_types=1);

namespace PdfGigi\Tests;

use PdfGigi\Exception\ConnectionException;
use PdfGigi\HttpResponse;
use PdfGigi\Transport;

/** Records every request and answers from a queue (an HttpResponse, or an exception to throw). */
final class FakeTransport implements Transport
{
    /** @var list<array{method: string, url: string, headers: array<string, string>, body: ?string}> */
    public array $seen = [];

    /** @var list<HttpResponse|ConnectionException> */
    public array $replies = [];

    public function send(string $method, string $url, array $headers, ?string $body, float $timeoutSeconds): HttpResponse
    {
        $this->seen[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body];
        $reply = array_shift($this->replies) ?? self::json(200, new \stdClass());
        if ($reply instanceof ConnectionException) {
            throw $reply;
        }

        return $reply;
    }

    /** @param array<string, string> $headers */
    public static function json(int $status, mixed $body, array $headers = []): HttpResponse
    {
        return new HttpResponse($status, ['content-type' => 'application/json', 'x-request-id' => 'req_test'] + $headers, json_encode($body, JSON_THROW_ON_ERROR));
    }

    public static function pdf(): HttpResponse
    {
        return new HttpResponse(200, [
            'content-type' => 'application/pdf',
            'content-disposition' => "attachment; filename=\"invoice_.pdf\"; filename*=UTF-8''invoice%C3%A9.pdf",
            'x-pdf-id' => 'pdf_abc123',
            'x-request-id' => 'req_pdf',
        ], '%PDF-1.7 test');
    }

    /** @param array<string, string> $headers */
    public static function error(int $status, string $code, array $headers = []): HttpResponse
    {
        return self::json($status, ['error' => ['code' => $code, 'message' => 'm', 'path' => null, 'requestId' => 'r']], $headers);
    }
}
