<?php

declare(strict_types=1);

namespace PdfGigi\Tests;

use PdfGigi\Endpoints;
use PdfGigi\Exception\ApiException;
use PdfGigi\Exception\ConnectionException;
use PdfGigi\Exception\TimeoutException;
use PdfGigi\HttpResponse;
use PdfGigi\Job;
use PdfGigi\PdfGigi;
use PdfGigi\RenderedFile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ClientTest extends TestCase
{
    private const BASE = 'http://127.0.0.1:3420';

    private FakeTransport $t;

    /** @var list<float> */
    private array $sleeps = [];

    protected function setUp(): void
    {
        $this->t = new FakeTransport();
        $this->sleeps = [];
    }

    private function client(int $maxRetries = 2): PdfGigi
    {
        return new PdfGigi('pk_test', self::BASE, maxRetries: $maxRetries, transport: $this->t, sleep: function (float $s): void {
            $this->sleeps[] = $s;
        });
    }

    /** @return array<string, array{0: callable, 1: HttpResponse, 2: string, 3: ?array<string, mixed>}> */
    public static function operations(): array
    {
        $id = 'x_1';
        $ok = FakeTransport::json(200, ['id' => $id]);

        return [
            'render' => [fn (PdfGigi $c) => $c->render(template: 'invoice', data: ['n' => 1]), FakeTransport::pdf(), '/v1/render', ['template' => 'invoice', 'data' => ['n' => 1]]],
            'listFiles' => [fn (PdfGigi $c) => $c->listFiles(5, 'pdf_x'), FakeTransport::json(200, ['files' => []]), '/v1/files?limit=5&before=pdf_x', null],
            'getFile' => [fn (PdfGigi $c) => $c->getFile($id), FakeTransport::pdf(), "/v1/files/{$id}", null],
            'deleteFile' => [fn (PdfGigi $c) => $c->deleteFile($id), new HttpResponse(204, [], ''), "/v1/files/{$id}", null],
            'getAccount' => [fn (PdfGigi $c) => $c->getAccount(), FakeTransport::json(200, ['plan' => 'free']), '/v1/account', null],
            'listTemplates' => [fn (PdfGigi $c) => $c->listTemplates(), FakeTransport::json(200, ['templates' => []]), '/v1/templates', null],
            'createTemplate' => [fn (PdfGigi $c) => $c->createTemplate(url: 'https://example.com/a.pdf'), FakeTransport::json(202, ['id' => 'tpl_1', 'status' => 'converting']), '/v1/templates', null],
            'getTemplate' => [fn (PdfGigi $c) => $c->getTemplate($id), $ok, "/v1/templates/{$id}", null],
            'createShare' => [fn (PdfGigi $c) => $c->createShare('pdf_1', 'en', noDownload: true), FakeTransport::json(201, ['id' => $id]), '/v1/shares', ['fileId' => 'pdf_1', 'language' => 'en', 'noDownload' => true]],
            'listShares' => [fn (PdfGigi $c) => $c->listShares(), FakeTransport::json(200, ['shares' => []]), '/v1/shares', null],
            'getShare' => [fn (PdfGigi $c) => $c->getShare($id), $ok, "/v1/shares/{$id}", null],
            'revokeShare' => [fn (PdfGigi $c) => $c->revokeShare($id), $ok, "/v1/shares/{$id}", null],
            'replaceShareFile' => [fn (PdfGigi $c) => $c->replaceShareFile($id, 'pdf_2'), $ok, "/v1/shares/{$id}/file", ['fileId' => 'pdf_2']],
            'resendShare' => [fn (PdfGigi $c) => $c->resendShare($id, 'a@example.com'), $ok, "/v1/shares/{$id}/resend", ['sendTo' => 'a@example.com']],
            'createApproval' => [fn (PdfGigi $c) => $c->createApproval('pdf_1', 'de'), FakeTransport::json(201, ['id' => $id]), '/v1/approvals', ['fileId' => 'pdf_1', 'language' => 'de']],
            'listApprovals' => [fn (PdfGigi $c) => $c->listApprovals(2), FakeTransport::json(200, ['approvals' => []]), '/v1/approvals?limit=2', null],
            'getApproval' => [fn (PdfGigi $c) => $c->getApproval($id), $ok, "/v1/approvals/{$id}", null],
            'cancelApproval' => [fn (PdfGigi $c) => $c->cancelApproval($id), $ok, "/v1/approvals/{$id}", null],
            'downloadApprovalCopy' => [fn (PdfGigi $c) => $c->downloadApprovalCopy($id), FakeTransport::pdf(), "/v1/approvals/{$id}/copy", null],
            'resendApproval' => [fn (PdfGigi $c) => $c->resendApproval($id), $ok, "/v1/approvals/{$id}/resend", null],
            'createDocumentRequest' => [fn (PdfGigi $c) => $c->createDocumentRequest('Passport', dueDate: '2027-01-10'), FakeTransport::json(201, ['id' => $id]), '/v1/requests', ['title' => 'Passport', 'dueDate' => '2027-01-10']],
            'listDocumentRequests' => [fn (PdfGigi $c) => $c->listDocumentRequests(), FakeTransport::json(200, ['requests' => []]), '/v1/requests', null],
            'getDocumentRequest' => [fn (PdfGigi $c) => $c->getDocumentRequest($id), $ok, "/v1/requests/{$id}", null],
            'cancelDocumentRequest' => [fn (PdfGigi $c) => $c->cancelDocumentRequest($id), $ok, "/v1/requests/{$id}", null],
            'resendDocumentRequest' => [fn (PdfGigi $c) => $c->resendDocumentRequest($id), $ok, "/v1/requests/{$id}/resend", null],
        ];
    }

    public function testACaseForEveryEndpoint(): void
    {
        $ops = array_keys(self::operations());
        $all = array_keys(Endpoints::ALL);
        sort($ops);
        sort($all);
        self::assertSame($all, $ops);
    }

    /** @param ?array<string, mixed> $body */
    #[DataProvider('operations')]
    public function testRequestShape(callable $call, HttpResponse $reply, string $path, ?array $body): void
    {
        $this->t->replies = [$reply];
        $call($this->client());
        self::assertCount(1, $this->t->seen);
        $seen = $this->t->seen[0];
        self::assertSame(self::BASE . $path, $seen['url']);
        self::assertSame('Bearer pk_test', $seen['headers']['Authorization']);
        self::assertStringStartsWith('pdfgigi-php/', $seen['headers']['User-Agent']);
        if ($body !== null) {
            self::assertSame('application/json', $seen['headers']['Content-Type']);
            self::assertSame($body, json_decode((string) $seen['body'], true));
        }
    }

    public function testMethodsComeFromTheTable(): void
    {
        foreach (self::operations() as $name => [$call, $reply]) {
            $this->t->seen = [];
            $this->t->replies = [$reply];
            $call($this->client());
            self::assertSame(explode(' ', Endpoints::ALL[$name])[0], $this->t->seen[0]['method'], $name);
        }
    }

    public function testRenderReturnsBytesIdAndFilename(): void
    {
        $this->t->replies = [FakeTransport::pdf()];
        $f = $this->client()->render(html: '<h1>Hi</h1>', options: ['format' => 'Letter']);
        self::assertSame('%PDF-1.7 test', $f->data);
        self::assertSame(['pdf_abc123', 'invoiceé.pdf', 'application/pdf', 'req_pdf'], [$f->id, $f->filename, $f->contentType, $f->requestId]);
        self::assertSame('{"html":"<h1>Hi</h1>","options":{"format":"Letter"}}', $this->t->seen[0]['body']);
        $path = tempnam(sys_get_temp_dir(), 'pdfgigi');
        $f->save($path);
        self::assertSame('%PDF-1.7 test', file_get_contents($path));
        unlink($path);
    }

    public function testEmptyDataIsSentAsAnObject(): void
    {
        $this->t->replies = [FakeTransport::pdf()];
        $this->client()->render(template: 'invoice', data: []);
        self::assertSame('{"template":"invoice","data":{}}', $this->t->seen[0]['body']);
    }

    public function testRenderToUrlAndWebhook(): void
    {
        $this->t->replies = [FakeTransport::json(200, ['id' => 'pdf_1', 'url' => 'https://x'])];
        self::assertSame('https://x', $this->client()->renderToUrl(url: 'https://example.com', options: ['landscape' => true])['url']);
        self::assertSame(['url' => 'https://example.com', 'options' => ['landscape' => true, 'response' => 'url']], json_decode((string) $this->t->seen[0]['body'], true));

        $this->t->replies = [FakeTransport::json(202, ['id' => 'pdf_1', 'status' => 'queued'])];
        $job = $this->client()->renderWithWebhook('https://hooks.example.com/pdf', template: 'invoice', data: ['a' => 1]);
        self::assertEquals(new Job('pdf_1', 'queued'), $job);
        self::assertSame(['webhook' => 'https://hooks.example.com/pdf'], json_decode((string) $this->t->seen[1]['body'], true)['options']);
    }

    public function testJobsAndWaiting(): void
    {
        $this->t->replies = [FakeTransport::json(202, ['id' => 'pdf_1', 'status' => 'queued'])];
        self::assertEquals(new Job('pdf_1', 'queued'), $this->client()->getFile('pdf_1'));

        $this->t->replies = [FakeTransport::json(202, ['id' => 'pdf_1', 'status' => 'rendering']), FakeTransport::pdf()];
        self::assertInstanceOf(RenderedFile::class, $this->client()->waitForFile('pdf_1', 0.01));
        self::assertCount(3, $this->t->seen);

        $this->t->replies = [FakeTransport::json(200, ['status' => 'converting']), FakeTransport::json(200, ['status' => 'ready'])];
        self::assertSame('ready', $this->client()->waitForTemplate('tpl_1', 0.01)['status']);

        $this->t->replies = [FakeTransport::json(202, ['id' => 'pdf_1', 'status' => 'queued'])];
        $this->expectException(TimeoutException::class);
        $this->client()->waitForFile('pdf_1', 1.0, 0.0);
    }

    public function testMultipart(): void
    {
        $this->t->replies = [FakeTransport::json(202, ['id' => 'tpl_1', 'status' => 'converting'])];
        $this->client()->createTemplate(file: '%PDF-1.4 doc', filename: 'offer.pdf', name: 'Offer', language: 'de');
        $seen = $this->t->seen[0];
        self::assertStringStartsWith('multipart/form-data; boundary=', $seen['headers']['Content-Type']);
        self::assertStringContainsString('name="file"; filename="offer.pdf"', (string) $seen['body']);
        self::assertStringContainsString('%PDF-1.4 doc', (string) $seen['body']);
        self::assertStringContainsString("name=\"name\"\r\n\r\nOffer\r\n", (string) $seen['body']);
    }

    public function testPagination(): void
    {
        $this->t->replies = [
            FakeTransport::json(200, ['files' => [['id' => 'pdf_1'], ['id' => 'pdf_2']]]),
            FakeTransport::json(200, ['files' => [['id' => 'pdf_3']]]),
        ];
        $ids = [];
        foreach ($this->client()->iterateFiles(2) as $f) {
            $ids[] = $f['id'];
        }
        self::assertSame(['pdf_1', 'pdf_2', 'pdf_3'], $ids);
        self::assertSame([self::BASE . '/v1/files?limit=2', self::BASE . '/v1/files?limit=2&before=pdf_2'], array_column($this->t->seen, 'url'));

        $this->t->seen = [];
        $this->t->replies = [FakeTransport::json(200, ['requests' => [['id' => 'drq_1']]]), FakeTransport::json(200, ['requests' => []])];
        self::assertSame([['id' => 'drq_1']], iterator_to_array($this->client()->iterateDocumentRequests(1), false));
        self::assertCount(2, $this->t->seen);
    }

    public function testApiErrorFields(): void
    {
        $this->t->replies = [FakeTransport::json(422, ['error' => ['code' => 'invalid_data', 'message' => 'items is missing.', 'path' => 'data.items', 'requestId' => 'req_42']])];
        try {
            $this->client()->render(template: 'invoice', data: []);
            self::fail('no exception');
        } catch (ApiException $e) {
            self::assertSame([422, 'invalid_data', 'items is missing.', 'data.items', 'req_42'], [$e->status, $e->errorCode, $e->apiMessage, $e->path, $e->requestId]);
        }
        self::assertCount(1, $this->t->seen);
    }

    public function testErrorWithoutBody(): void
    {
        $this->t->replies = [new HttpResponse(502, ['x-request-id' => 'req_gw'], '<html>bad gateway</html>')];
        try {
            $this->client(0)->getAccount();
            self::fail('no exception');
        } catch (ApiException $e) {
            self::assertSame([502, null, 'req_gw'], [$e->status, $e->errorCode, $e->requestId]);
        }
    }

    public function testConnectionErrorsAreNotApiErrors(): void
    {
        $this->t->replies = [new TimeoutException('slow')];
        try {
            $this->client()->render(html: 'x');
            self::fail('no exception');
        } catch (ConnectionException $e) {
            self::assertInstanceOf(TimeoutException::class, $e);
        }
        self::assertCount(1, $this->t->seen, 'a POST is not sent again after a lost connection');

        $this->t->seen = [];
        $this->t->replies = [new ConnectionException('reset'), FakeTransport::json(200, ['plan' => 'free'])];
        self::assertSame('free', $this->client()->getAccount()['plan']);
        self::assertCount(2, $this->t->seen, 'a GET is');
    }

    public function testRetries(): void
    {
        $this->t->replies = [FakeTransport::error(503, 'x'), FakeTransport::json(200, ['plan' => 'free'])];
        self::assertSame('free', $this->client()->getAccount()['plan']);
        self::assertCount(2, $this->t->seen);

        $this->t->seen = [];
        $this->t->replies = [FakeTransport::error(429, 'too_many_renders', ['retry-after' => '3']), FakeTransport::pdf()];
        self::assertSame('pdf_abc123', $this->client()->render(html: 'x')->id);
        self::assertCount(2, $this->t->seen);
        self::assertContains(3.0, $this->sleeps);

        $this->t->seen = [];
        $this->t->replies = array_fill(0, 4, FakeTransport::error(429, 'too_many_renders', ['retry-after' => '0']));
        try {
            $this->client(2)->render(html: 'x');
            self::fail('no exception');
        } catch (ApiException $e) {
            self::assertSame('too_many_renders', $e->errorCode);
        }
        self::assertCount(3, $this->t->seen);
    }

    public function testNoRetries(): void
    {
        $cases = [
            [fn (PdfGigi $c) => $c->createTemplate(url: 'https://e.com/a.pdf'), FakeTransport::error(503, 'assistant_paused'), null],
            [fn (PdfGigi $c) => $c->resendShare('shr_1'), FakeTransport::error(429, 'mail_address_limit', ['retry-after' => '3600']), 3600],
            [fn (PdfGigi $c) => $c->getFile('pdf_x'), FakeTransport::error(404, 'file_not_found'), null],
        ];
        foreach ($cases as [$call, $reply, $retryAfter]) {
            $this->t->seen = [];
            $this->t->replies = [$reply];
            try {
                $call($this->client());
                self::fail('no exception');
            } catch (ApiException $e) {
                self::assertSame($retryAfter, $e->retryAfter);
            }
            self::assertCount(1, $this->t->seen);
        }
    }
}
