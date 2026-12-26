<?php

declare(strict_types=1);

namespace PdfGigi;

/** An answer read whole. */
final class HttpResponse
{
    /**
     * @param array<string, string> $headers Names in lower case.
     */
    public function __construct(
        public readonly int $status,
        public readonly array $headers,
        public readonly string $body,
    ) {
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }
}
