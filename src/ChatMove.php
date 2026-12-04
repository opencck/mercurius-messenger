<?php

declare(strict_types=1);

namespace Mercurius\Messenger;

/**
 * A chat that got a new id (a Telegram group upgraded to a supergroup): whatever was bound to the old id moves to
 * the new one.
 *
 * spec: brief/channels.md#входящее-сообщение-без-сырых-полей
 */
final readonly class ChatMove
{
    public function __construct(
        public string $from,
        public string $to,
    ) {
    }
}
