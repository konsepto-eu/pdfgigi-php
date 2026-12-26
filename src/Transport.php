<?php

declare(strict_types=1);

namespace PdfGigi;

/** Sends one HTTP request. CurlTransport is the default; tests and frameworks may give their own. */
interface Transport
{
    /**
     * @param array<string, string> $headers
     *
     * @throws Exception\ConnectionException when no answer came (Exception\TimeoutException when it came too late)
     */
    public function send(string $method, string $url, array $headers, ?string $body, float $timeoutSeconds): HttpResponse;
}
