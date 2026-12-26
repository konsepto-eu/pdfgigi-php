<?php

declare(strict_types=1);

namespace PdfGigi\Exception;

/** The API answered with an error (any status outside 2xx). Fields are the API's own. */
class ApiException extends PdfGigiException
{
    /**
     * @param int $status HTTP status, e.g. 422.
     * @param string|null $errorCode The API's error code, e.g. "invalid_data"; null when the answer carried no error body.
     * @param string $apiMessage The API's message.
     * @param string|null $path The request field the error is about, e.g. "options.format".
     * @param string|null $requestId The request ID (X-Request-Id): quote it to support.
     * @param int|null $retryAfter Seconds from Retry-After, when the API sent it.
     * @param array<string, string> $headers The answer's headers, names in lower case.
     */
    public function __construct(
        public readonly int $status,
        public readonly ?string $errorCode,
        public readonly string $apiMessage,
        public readonly ?string $path,
        public readonly ?string $requestId,
        public readonly ?int $retryAfter,
        public readonly array $headers = [],
    ) {
        parent::__construct($errorCode !== null ? "{$errorCode}: {$apiMessage}" : $apiMessage, $status);
    }
}
