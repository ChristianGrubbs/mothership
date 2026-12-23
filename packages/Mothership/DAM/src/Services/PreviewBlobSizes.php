<?php

namespace Mothership\DAM\Services;

use Closure;

/** S3 metadata for a single authorized preview. Never shared across requests or used by writers. */
final class PreviewBlobSizes
{
    /** @var array<string, int|null> */
    private array $sizes = [];

    /** @param Closure(): ?int $read */
    public function forPath(string $path, Closure $read): ?int
    {
        // Keep a failed lookup too. A missing length must not become a zero-byte file.
        if (! array_key_exists($path, $this->sizes)) {
            $this->sizes[$path] = $read();
        }

        return $this->sizes[$path];
    }
}
