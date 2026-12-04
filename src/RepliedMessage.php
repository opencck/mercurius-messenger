<?php

declare(strict_types=1);

namespace Mercurius\Messenger;

/**
 * The message an incoming one answers: its id, who wrote it and its text (or caption). Text and names come from the
 * outside world and are untrusted.
 *
 * spec: brief/channels.md#входящее-сообщение-без-сырых-полей
 */
final readonly class RepliedMessage
{
    public function __construct(
        public string $messageId,
        public ?string $authorId,
        public ?string $authorName,
        public ?string $text,
    ) {
    }
}
