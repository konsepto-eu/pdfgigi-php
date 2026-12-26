<?php

// Integration run against a real API (never the live one with a real account):
//   PDFGIGI_BASE_URL=http://127.0.0.1:3420 PDFGIGI_API_KEY=... php tests/integration.php
// Needs `composer install` first. Deletes the files it makes.

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use PdfGigi\Exception\ApiException;
use PdfGigi\PdfGigi;
use PdfGigi\RenderedFile;

function check(bool $ok, string $what): void
{
    if (!$ok) {
        fwrite(STDERR, "FAILED: {$what}\n");
        exit(1);
    }
}

$client = new PdfGigi((string) getenv('PDFGIGI_API_KEY'), (string) getenv('PDFGIGI_BASE_URL'));

check(is_string($client->getAccount()['plan']), 'account');
$readyMade = array_values(array_filter($client->listTemplates(), fn ($t) => $t['kind'] === 'ready-made'))[0];
$detail = $client->getTemplate($readyMade['id']);

$fromTemplate = $client->render(template: $readyMade['id'], data: $detail['sample']['data'], options: ['filename' => 'sdk-php-template.pdf']);
check(str_starts_with($fromTemplate->data, '%PDF') && $fromTemplate->id !== null, 'template render');
$fromHtml = $client->render(html: '<h1>PDFGigi PHP client</h1>');
check(str_starts_with($fromHtml->data, '%PDF') && $fromHtml->id !== null, 'html render');

$listed = array_column($client->listFiles(10), 'id');
check(in_array($fromTemplate->id, $listed, true) && in_array($fromHtml->id, $listed, true), 'list');

$again = $client->getFile($fromTemplate->id);
check($again instanceof RenderedFile && str_starts_with($again->data, '%PDF'), 'download');
check($again->filename === 'sdk-php-template.pdf', 'filename');

$client->deleteFile($fromTemplate->id);
$client->deleteFile($fromHtml->id);
try {
    $client->getFile($fromHtml->id);
    check(false, 'deleted file still served');
} catch (ApiException $e) {
    check($e->status === 404 && $e->errorCode === 'file_not_found' && $e->requestId !== null, 'error mapping');
}

echo "php integration OK\n";
