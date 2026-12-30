<?php

declare(strict_types=1);

namespace PdfGigi;

use PdfGigi\Exception\ApiException;
use PdfGigi\Exception\ConnectionException;
use PdfGigi\Exception\PdfGigiException;
use PdfGigi\Exception\TimeoutException;

/**
 * The PDFGigi API. One instance per API key; keep the key on a server.
 */
final class PdfGigi
{
    /** Statuses a GET is tried again on: the request did not reach the API or it could not answer. */
    private const RETRY_GET_STATUSES = [502, 503, 504];

    private readonly string $baseUrl;
    private readonly Transport $transport;
    /** @var callable(float): void */
    private $sleep;

    /**
     * @param string $apiKey The API key.
     * @param string $baseUrl Default https://api.pdfgigi.com.
     * @param float $timeoutSeconds Seconds to wait for one answer (default 90; a render may take up to 60).
     * @param int $maxRetries Retries after a refused or failed attempt, where a retry is safe.
     * @param int $maxRetryAfterSeconds The longest Retry-After the client waits out by itself.
     * @param Transport|null $transport Default CurlTransport.
     * @param callable(float): void|null $sleep How to wait, for tests.
     */
    public function __construct(
        private readonly string $apiKey,
        string $baseUrl = Endpoints::DEFAULT_BASE_URL,
        private readonly float $timeoutSeconds = 90.0,
        private readonly int $maxRetries = 2,
        private readonly int $maxRetryAfterSeconds = 60,
        ?Transport $transport = null,
        ?callable $sleep = null,
    ) {
        if ($apiKey === '') {
            throw new PdfGigiException('An API key is required.');
        }
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->transport = $transport ?? new CurlTransport();
        $this->sleep = $sleep ?? static function (float $seconds): void {
            usleep((int) round($seconds * 1_000_000));
        };
    }

    // ---------- Render ----------

    /**
     * Makes a PDF and returns its bytes. Give exactly one of $template (with $data), $html or $url.
     *
     * @param array<string, mixed>|null $data
     * @param array<string, mixed>|null $options
     */
    public function render(
        ?string $template = null,
        ?array $data = null,
        ?string $html = null,
        ?string $url = null,
        ?array $options = null,
    ): RenderedFile {
        $body = self::renderBody($template, $data, $html, $url, $options);

        return self::file($this->send('render', json: $body));
    }

    /**
     * Makes a PDF and returns a signed link to it (`response: "url"`) instead of the bytes.
     *
     * @param array<string, mixed>|null $data
     * @param array<string, mixed>|null $options
     *
     * @return array<string, mixed>
     */
    public function renderToUrl(
        ?string $template = null,
        ?array $data = null,
        ?string $html = null,
        ?string $url = null,
        ?array $options = null,
    ): array {
        $options = $options ?? [];
        $options['response'] = 'url';

        return self::json($this->send('render', json: self::renderBody($template, $data, $html, $url, $options)));
    }

    /**
     * Answers at once with a job; the API POSTs the result to $webhook (see Webhook::verify).
     *
     * @param array<string, mixed>|null $data
     * @param array<string, mixed>|null $options
     */
    public function renderWithWebhook(
        string $webhook,
        ?string $template = null,
        ?array $data = null,
        ?string $html = null,
        ?string $url = null,
        ?array $options = null,
    ): Job {
        $options = $options ?? [];
        $options['webhook'] = $webhook;

        return self::job(self::json($this->send('render', json: self::renderBody($template, $data, $html, $url, $options))));
    }

    // ---------- Files ----------

    /**
     * One page of stored files, newest first.
     *
     * @return list<array<string, mixed>>
     */
    public function listFiles(?int $limit = null, ?string $before = null): array
    {
        return self::json($this->send('listFiles', query: ['limit' => $limit, 'before' => $before]))['files'];
    }

    /**
     * Every stored file, newest first, page after page.
     *
     * @return \Generator<int, array<string, mixed>>
     */
    public function iterateFiles(?int $limit = null, ?string $before = null): \Generator
    {
        return $this->paginate(fn (?int $l, ?string $b) => $this->listFiles($l, $b), $limit, $before);
    }

    /** A stored file; a Job while a webhook render is still queued or rendering. */
    public function getFile(string $id): RenderedFile|Job
    {
        $answer = $this->send('getFile', id: $id);
        if ($answer->status === 202) {
            return self::job(self::json($answer));
        }

        return self::file($answer);
    }

    /** Waits for a webhook render's file (polls getFile). A failed render throws file_not_found. */
    public function waitForFile(string $id, float $intervalSeconds = 2.0, float $timeoutSeconds = 300.0): RenderedFile
    {
        return $this->poll(function () use ($id): ?RenderedFile {
            $r = $this->getFile($id);

            return $r instanceof RenderedFile ? $r : null;
        }, $intervalSeconds, $timeoutSeconds);
    }

    public function deleteFile(string $id): void
    {
        $this->send('deleteFile', id: $id);
    }

    // ---------- Account and templates ----------

    /** @return array<string, mixed> */
    public function getAccount(): array
    {
        return self::json($this->send('getAccount'));
    }

    /** @return list<array<string, mixed>> */
    public function listTemplates(): array
    {
        return self::json($this->send('listTemplates'))['templates'];
    }

    /** @return array<string, mixed> */
    public function getTemplate(string $id): array
    {
        return self::json($this->send('getTemplate', id: $id));
    }

    /**
     * Uploads a document ($file bytes or an https $url) for Gigi to turn into a saved template.
     *
     * @return array<string, mixed>
     */
    public function createTemplate(
        ?string $file = null,
        string $filename = 'document',
        ?string $url = null,
        ?string $name = null,
        ?string $language = null,
        ?string $einvoiceCountry = null,
        ?string $webhook = null,
    ): array {
        $fields = self::clean(['url' => $url, 'name' => $name, 'language' => $language, 'einvoiceCountry' => $einvoiceCountry, 'webhook' => $webhook]);

        return self::json($this->send('createTemplate', multipart: [$fields, $file === null ? null : [$filename, $file]]));
    }

    /**
     * Waits until a conversion is "ready" or "failed".
     *
     * @return array<string, mixed>
     */
    public function waitForTemplate(string $id, float $intervalSeconds = 2.0, float $timeoutSeconds = 300.0): array
    {
        return $this->poll(function () use ($id): ?array {
            $t = $this->getTemplate($id);

            return ($t['status'] ?? null) === 'converting' ? null : $t;
        }, $intervalSeconds, $timeoutSeconds);
    }

    // ---------- PDF links (Send) ----------

    /** @return array<string, mixed> */
    public function createShare(
        string $fileId,
        string $language,
        ?string $endDate = null,
        ?bool $noDownload = null,
        ?string $sendTo = null,
        ?string $webhook = null,
        ?bool $verifyRecipient = null,
    ): array {
        $body = self::clean(['fileId' => $fileId, 'language' => $language, 'endDate' => $endDate, 'noDownload' => $noDownload, 'sendTo' => $sendTo, 'verifyRecipient' => $verifyRecipient, 'webhook' => $webhook]);

        return self::json($this->send('createShare', json: $body));
    }

    /** @return list<array<string, mixed>> */
    public function listShares(?int $limit = null, ?string $before = null): array
    {
        return self::json($this->send('listShares', query: ['limit' => $limit, 'before' => $before]))['shares'];
    }

    /** @return \Generator<int, array<string, mixed>> */
    public function iterateShares(?int $limit = null, ?string $before = null): \Generator
    {
        return $this->paginate(fn (?int $l, ?string $b) => $this->listShares($l, $b), $limit, $before);
    }

    /** @return array<string, mixed> */
    public function getShare(string $id): array
    {
        return self::json($this->send('getShare', id: $id));
    }

    /** @return array<string, mixed> */
    public function revokeShare(string $id): array
    {
        return self::json($this->send('revokeShare', id: $id));
    }

    /**
     * Puts another stored PDF behind the same link.
     *
     * @return array<string, mixed>
     */
    public function replaceShareFile(string $id, string $fileId): array
    {
        return self::json($this->send('replaceShareFile', id: $id, json: ['fileId' => $fileId]));
    }

    /**
     * E-mails the link again, or to $sendTo when it has no address yet.
     *
     * @return array<string, mixed>
     */
    public function resendShare(string $id, ?string $sendTo = null): array
    {
        return self::json($this->send('resendShare', id: $id, json: $sendTo === null ? null : ['sendTo' => $sendTo]));
    }

    // ---------- Approvals ----------

    /** @return array<string, mixed> */
    public function createApproval(string $fileId, string $language, ?string $sendTo = null, ?string $webhook = null): array
    {
        $body = self::clean(['fileId' => $fileId, 'language' => $language, 'sendTo' => $sendTo, 'webhook' => $webhook]);

        return self::json($this->send('createApproval', json: $body));
    }

    /** @return list<array<string, mixed>> */
    public function listApprovals(?int $limit = null, ?string $before = null): array
    {
        return self::json($this->send('listApprovals', query: ['limit' => $limit, 'before' => $before]))['approvals'];
    }

    /** @return \Generator<int, array<string, mixed>> */
    public function iterateApprovals(?int $limit = null, ?string $before = null): \Generator
    {
        return $this->paginate(fn (?int $l, ?string $b) => $this->listApprovals($l, $b), $limit, $before);
    }

    /** @return array<string, mixed> */
    public function getApproval(string $id): array
    {
        return self::json($this->send('getApproval', id: $id));
    }

    /** @return array<string, mixed> */
    public function cancelApproval(string $id): array
    {
        return self::json($this->send('cancelApproval', id: $id));
    }

    /** The decided PDF with its record page. */
    public function downloadApprovalCopy(string $id): RenderedFile
    {
        return self::file($this->send('downloadApprovalCopy', id: $id));
    }

    /** @return array<string, mixed> */
    public function resendApproval(string $id): array
    {
        return self::json($this->send('resendApproval', id: $id));
    }

    // ---------- Document requests ----------

    /** @return array<string, mixed> */
    public function createDocumentRequest(
        string $title,
        ?string $note = null,
        ?string $dueDate = null,
        ?string $language = null,
        ?string $sendTo = null,
        ?string $webhook = null,
    ): array {
        $body = self::clean(['title' => $title, 'note' => $note, 'dueDate' => $dueDate, 'language' => $language, 'sendTo' => $sendTo, 'webhook' => $webhook]);

        return self::json($this->send('createDocumentRequest', json: $body));
    }

    /** @return list<array<string, mixed>> */
    public function listDocumentRequests(?int $limit = null, ?string $before = null): array
    {
        return self::json($this->send('listDocumentRequests', query: ['limit' => $limit, 'before' => $before]))['requests'];
    }

    /** @return \Generator<int, array<string, mixed>> */
    public function iterateDocumentRequests(?int $limit = null, ?string $before = null): \Generator
    {
        return $this->paginate(fn (?int $l, ?string $b) => $this->listDocumentRequests($l, $b), $limit, $before);
    }

    /** @return array<string, mixed> */
    public function getDocumentRequest(string $id): array
    {
        return self::json($this->send('getDocumentRequest', id: $id));
    }

    /** @return array<string, mixed> */
    public function cancelDocumentRequest(string $id): array
    {
        return self::json($this->send('cancelDocumentRequest', id: $id));
    }

    /** @return array<string, mixed> */
    public function resendDocumentRequest(string $id): array
    {
        return self::json($this->send('resendDocumentRequest', id: $id));
    }

    // ---------- Plumbing ----------

    /**
     * @param array<string, mixed>|null $data
     * @param array<string, mixed>|null $options
     *
     * @return array<string, mixed>
     */
    private static function renderBody(?string $template, ?array $data, ?string $html, ?string $url, ?array $options): array
    {
        $body = self::clean(['template' => $template, 'html' => $html, 'url' => $url]);
        // An empty PHP array would be sent as [], the API wants an object.
        if ($data !== null) {
            $body['data'] = $data === [] ? new \stdClass() : $data;
        }
        if ($options !== null) {
            $body['options'] = $options === [] ? new \stdClass() : $options;
        }

        return $body;
    }

    /**
     * @param array<string, mixed> $values
     *
     * @return array<string, mixed>
     */
    private static function clean(array $values): array
    {
        return array_filter($values, static fn ($v) => $v !== null);
    }

    /**
     * @param callable(?int, ?string): list<array<string, mixed>> $page
     *
     * @return \Generator<int, array<string, mixed>>
     */
    private function paginate(callable $page, ?int $limit, ?string $before): \Generator
    {
        while (true) {
            $items = $page($limit, $before);
            foreach ($items as $item) {
                yield $item;
            }
            if ($items === [] || count($items) < ($limit ?? 20)) {
                return;
            }
            $before = $items[count($items) - 1]['id'];
        }
    }

    /**
     * @template T
     *
     * @param callable(): (T|null) $check
     *
     * @return T
     */
    private function poll(callable $check, float $interval, float $timeout): mixed
    {
        $deadline = microtime(true) + $timeout;
        while (true) {
            $done = $check();
            if ($done !== null) {
                return $done;
            }
            if (microtime(true) + $interval > $deadline) {
                throw new TimeoutException('Still not done when the wait ran out.');
            }
            ($this->sleep)($interval);
        }
    }

    /** @return array<string, mixed> */
    private static function json(HttpResponse $answer): array
    {
        $data = json_decode($answer->body, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($data)) {
            throw new PdfGigiException('The API answered with something other than a JSON object.');
        }

        return $data;
    }

    /** @param array<string, mixed> $j */
    private static function job(array $j): Job
    {
        return new Job((string) $j['id'], (string) $j['status']);
    }

    private static function file(HttpResponse $answer): RenderedFile
    {
        return new RenderedFile(
            $answer->header('x-pdf-id'),
            self::filename($answer->header('content-disposition')),
            $answer->header('content-type') ?? 'application/pdf',
            $answer->body,
            $answer->header('x-request-id'),
        );
    }

    private static function filename(?string $disposition): ?string
    {
        if ($disposition === null) {
            return null;
        }
        if (preg_match("/filename\\*=UTF-8''([^;]+)/i", $disposition, $m) === 1) {
            return rawurldecode(trim($m[1]));
        }
        if (preg_match('/filename="([^"]*)"/i', $disposition, $m) === 1) {
            return $m[1];
        }

        return null;
    }

    private static function retryAfter(HttpResponse $answer): ?int
    {
        $v = $answer->header('retry-after');
        if ($v === null) {
            return null;
        }
        $v = trim($v);
        if (ctype_digit($v)) {
            return (int) $v;
        }
        $at = strtotime($v);

        return $at === false ? null : max(0, $at - time());
    }

    private static function apiError(HttpResponse $answer): ApiException
    {
        $parsed = json_decode($answer->body, true);
        $e = is_array($parsed) && isset($parsed['error']) && is_array($parsed['error']) ? $parsed['error'] : [];
        $str = static fn ($v): ?string => is_string($v) ? $v : null;

        return new ApiException(
            $answer->status,
            $str($e['code'] ?? null),
            $str($e['message'] ?? null) ?? "HTTP {$answer->status}",
            $str($e['path'] ?? null),
            $str($e['requestId'] ?? null) ?? $answer->header('x-request-id'),
            self::retryAfter($answer),
            $answer->headers,
        );
    }

    /**
     * @param array<string, int|string|null> $query
     * @param array<string, mixed>|null $json
     * @param array{0: array<string, string>, 1: array{0: string, 1: string}|null}|null $multipart
     */
    private function send(string $op, ?string $id = null, array $query = [], ?array $json = null, ?array $multipart = null): HttpResponse
    {
        [$method, $path] = explode(' ', Endpoints::ALL[$op], 2);
        $url = $this->baseUrl . str_replace('{id}', rawurlencode($id ?? ''), $path);
        $query = self::clean($query);
        if ($query !== []) {
            $url .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }
        $headers = [
            'Authorization' => "Bearer {$this->apiKey}",
            'Accept' => 'application/json, application/pdf, application/xml',
            'User-Agent' => 'pdfgigi-php/' . Endpoints::VERSION,
        ];
        $body = null;
        if ($multipart !== null) {
            [$body, $contentType] = self::encodeMultipart($multipart[0], $multipart[1]);
            $headers['Content-Type'] = $contentType;
        } elseif ($json !== null) {
            $body = json_encode($json, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $headers['Content-Type'] = 'application/json';
        }

        for ($attempt = 0; ; $attempt++) {
            $canRetry = $attempt < $this->maxRetries;
            try {
                $answer = $this->transport->send($method, $url, $headers, $body, $this->timeoutSeconds);
            } catch (ConnectionException $e) {
                // Only a GET is sent again: a POST or DELETE may have been processed before the line broke.
                if ($method === 'GET' && $canRetry) {
                    ($this->sleep)(0.5 * 2 ** $attempt);
                    continue;
                }
                throw $e;
            }
            if ($answer->status < 400) {
                return $answer;
            }
            $error = self::apiError($answer);
            if ($canRetry) {
                $short = $error->retryAfter !== null && $error->retryAfter <= $this->maxRetryAfterSeconds;
                // 429 and 503 with Retry-After: the API refused before doing anything, any method may try again.
                if (($answer->status === 429 || $answer->status === 503) && $short) {
                    ($this->sleep)((float) $error->retryAfter);
                    continue;
                }
                if ($method === 'GET' && in_array($answer->status, self::RETRY_GET_STATUSES, true)) {
                    ($this->sleep)($short ? (float) $error->retryAfter : 0.5 * 2 ** $attempt);
                    continue;
                }
            }
            throw $error;
        }
    }

    /**
     * @param array<string, string> $fields
     * @param array{0: string, 1: string}|null $file
     *
     * @return array{0: string, 1: string}
     */
    private static function encodeMultipart(array $fields, ?array $file): array
    {
        $boundary = 'pdfgigi-' . bin2hex(random_bytes(16));
        $out = '';
        foreach ($fields as $name => $value) {
            $out .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"{$name}\"\r\n\r\n{$value}\r\n";
        }
        if ($file !== null) {
            $safe = str_replace(['"', "\r", "\n"], '', $file[0]);
            $out .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"file\"; filename=\"{$safe}\"\r\n"
                . "Content-Type: application/octet-stream\r\n\r\n" . $file[1] . "\r\n";
        }
        $out .= "--{$boundary}--\r\n";

        return [$out, "multipart/form-data; boundary={$boundary}"];
    }
}
