# pdfgigi/pdfgigi

The official PHP client for the [PDFGigi](https://pdfgigi.com) API: make PDFs from a template and JSON, from HTML or from a web address, in one request.

- PHP 8.1 or later with the cURL extension; no other dependency. PSR-4 autoloading.
- Your API key belongs on your server; never print it into a page.

## Install

```bash
composer require pdfgigi/pdfgigi
```

## First PDF

```php
<?php
require 'vendor/autoload.php';

$pdfgigi = new PdfGigi\PdfGigi(getenv('PDFGIGI_API_KEY'));
$data = ['recipient' => 'Maja Horvat', 'course' => 'Advanced TypeScript', 'completed' => '2026-11-27', 'certificateId' => 'CRT-2026-0815',
    'locale' => 'en-GB', 'issuer' => ['name' => 'Example Academy'], 'signatures' => [['name' => 'A. Kranjc', 'role' => 'Head of Training']]];
$pdfgigi->render(template: 'certificate', data: $data)->save('certificate.pdf');
```

## Options

```php
$pdfgigi = new PdfGigi\PdfGigi(
    apiKey: $apiKey,
    baseUrl: 'https://api.pdfgigi.com', // the default
    timeoutSeconds: 90.0,               // per answer; a render may take up to 60
    maxRetries: 2,                      // see "Retries"
    maxRetryAfterSeconds: 60,
    transport: null,                    // your own PdfGigi\Transport, or cURL
);
```

## Operations

Lists take `$limit` (up to 100) and `$before` (the ID of the last item of the previous page); each list also has an `iterate…` method, a generator that walks every page. Objects come back as arrays with the API's field names.

### Render

```php
$file = $pdfgigi->render(template: 'invoice', data: $invoiceData);
$fromHtml = $pdfgigi->render(html: '<h1>Hello</h1>', options: ['format' => 'A4', 'footer' => '{page} / {pages}']);
$fromUrl = $pdfgigi->render(url: 'https://example.com', options: ['landscape' => true]);
$xml = $pdfgigi->render(template: 'invoice', data: $invoiceData, options: ['einvoice' => 'xrechnung']);

$file->data;     // the bytes, as a string
$file->id;       // the stored file's ID (X-Pdf-Id)
$file->filename; // from Content-Disposition
$file->save('invoice.pdf');

$link = $pdfgigi->renderToUrl(html: '<h1>Hello</h1>'); // ['id', 'url', 'expiresAt', 'pages', 'bytes', 'type']
$job = $pdfgigi->renderWithWebhook('https://example.com/pdfgigi-hook', template: 'invoice', data: $invoiceData);
$ready = $pdfgigi->waitForFile($job->id); // or wait for the webhook call
```

### Files

```php
$files = $pdfgigi->listFiles(limit: 20);
foreach ($pdfgigi->iterateFiles() as $f) {
    echo $f['id'], ' ', $f['filename'], "\n";
}
$fileOrJob = $pdfgigi->getFile('pdf_…'); // RenderedFile, or Job while a webhook render is running
$pdfgigi->deleteFile('pdf_…');
```

### Account and templates

```php
$account = $pdfgigi->getAccount();
$templates = $pdfgigi->listTemplates();
$template = $pdfgigi->getTemplate('invoice'); // fields and a sample
$started = $pdfgigi->createTemplate(file: file_get_contents('offer.pdf'), filename: 'offer.pdf', name: 'Offer');
$saved = $pdfgigi->waitForTemplate($started['id']); // status "ready" or "failed"
```

### PDF links (Send)

```php
$share = $pdfgigi->createShare('pdf_…', 'en', sendTo: 'client@example.com');
$pdfgigi->listShares();
$pdfgigi->getShare($share['id']);
$pdfgigi->replaceShareFile($share['id'], 'pdf_…');
$pdfgigi->resendShare($share['id']);
$pdfgigi->revokeShare($share['id']);
```

### Approvals

```php
$approval = $pdfgigi->createApproval('pdf_…', 'en', sendTo: 'client@example.com');
$pdfgigi->listApprovals();
$pdfgigi->getApproval($approval['id']);
$pdfgigi->resendApproval($approval['id']);
$pdfgigi->downloadApprovalCopy($approval['id'])->save('approved.pdf');
$pdfgigi->cancelApproval($approval['id']);
```

### Document requests

```php
$request = $pdfgigi->createDocumentRequest('Signed contract', language: 'en', sendTo: 'client@example.com');
$pdfgigi->listDocumentRequests();
$pdfgigi->getDocumentRequest($request['id']);
$pdfgigi->resendDocumentRequest($request['id']);
$pdfgigi->cancelDocumentRequest($request['id']);
```

While PDF links, approvals or document requests are switched off, their endpoints answer 403 `share_closed`, `approval_closed` or `request_closed`.

## Errors

```php
use PdfGigi\Exception\ApiException;
use PdfGigi\Exception\ConnectionException;
use PdfGigi\Exception\TimeoutException;

try {
    $pdfgigi->render(template: 'invoice', data: []);
} catch (ApiException $e) {
    // $e->status, $e->errorCode, $e->apiMessage, $e->path, $e->requestId, $e->retryAfter
} catch (TimeoutException $e) {
    // no answer in time (a ConnectionException too)
} catch (ConnectionException $e) {
    // no answer at all
}
```

Every exception extends `PdfGigi\Exception\PdfGigiException`. The codes and what they mean are listed at https://pdfgigi.com/en/api.

## Retries

The client tries again only where that is safe:

- a `GET` after a network error, a timeout, or a 502, 503 or 504 answer;
- any request after a 429 or 503 that carries `Retry-After` of at most `maxRetryAfterSeconds`: the API refused it before doing anything.

A `POST` or `DELETE` is never sent again after a lost connection, because it may have been processed. Pass `maxRetries: 0` to turn retries off.

## Webhooks

Webhook calls carry `X-Webhook-Signature: t={unix seconds},v1={hex HMAC-SHA256}` over `{t}.{raw body}`, made with your account's webhook secret. Check it with the raw body, before parsing:

```php
use PdfGigi\Exception\SignatureException;
use PdfGigi\Webhook;

try {
    $event = Webhook::verify(file_get_contents('php://input'), $_SERVER['HTTP_X_WEBHOOK_SIGNATURE'] ?? null, $webhookSecret);
    // $event['id'], $event['status'], $event['url'], ...
    http_response_code(200);
} catch (SignatureException $e) {
    http_response_code(400);
}
```

The comparison is constant-time (`hash_equals`). Calls signed more than 300 seconds ago are rejected; change that with `toleranceSeconds:`.

## Licence

MIT, see [LICENSE](LICENSE).
