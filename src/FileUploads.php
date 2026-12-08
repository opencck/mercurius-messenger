<?php

declare(strict_types=1);

namespace Mercurius\Messenger;

/**
 * A channel that uploads a file from the disk as a stream, up to the limit of its server: a video of hundreds of
 * megabytes never sits in memory whole. A channel without it takes a file as a string (Messenger::sendMedia).
 */
interface FileUploads
{
    /** Uploads the file at $path; the caller removes it afterwards. */
    public function sendMediaFrom(string $chatId, MediaKind $kind, string $fileName, string $path, ?string $caption = null, ?string $threadId = null): SendResult;

    /** The largest file the server takes from a bot, bytes. */
    public function uploadLimit(): int;
}
