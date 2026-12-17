<?php

declare(strict_types=1);

namespace Mercurius\Messenger;

/**
 * A channel that gives a file onto the disk as a stream, up to the limit of its server: a file of gigabytes never sits
 * in memory whole. A channel without it gives a file as a string (Messenger::download).
 */
interface FileDownloads
{
    /** Writes the file into $path (the caller removes it); false — it is gone, bigger than $maxBytes or did not come. */
    public function downloadTo(string $fileId, string $path, int $maxBytes): bool;
}
