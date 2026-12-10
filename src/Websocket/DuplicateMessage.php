<?php

declare(strict_types=1);

namespace Mercurius\Messenger\Websocket;

/**
 * A message the client sent again with the same `client_id` in the same chat: it is not a new message, the client
 * already has (and is sent again) the receipt of the first one.
 *
 * spec: brief/client-app.md#досылка-и-квитанции
 */
final class DuplicateMessage
{
    public function __construct(
        public readonly string $chatId,
        public readonly string $ackId,
    ) {
    }
}
