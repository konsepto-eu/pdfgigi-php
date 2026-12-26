<?php

declare(strict_types=1);

namespace PdfGigi;

/** A PDF (or e-invoice XML) the API sent back. */
final class RenderedFile
{
    /**
     * @param string|null $id The stored file's ID (X-Pdf-Id): fetch it again or delete it with this.
     */
    public function __construct(
        public readonly ?string $id,
        public readonly ?string $filename,
        public readonly string $contentType,
        public readonly string $data,
        public readonly ?string $requestId,
    ) {
    }

    /** Writes the file's bytes to $path. */
    public function save(string $path): void
    {
        if (file_put_contents($path, $this->data) === false) {
            throw new \RuntimeException("Could not write {$path}.");
        }
    }
}
