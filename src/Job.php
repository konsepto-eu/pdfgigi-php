<?php

declare(strict_types=1);

namespace PdfGigi;

/** A render with a webhook, or a file still being made. */
final class Job
{
    /**
     * @param string $status "queued", "rendering", "done" or "failed".
     */
    public function __construct(
        public readonly string $id,
        public readonly string $status,
    ) {
    }
}
