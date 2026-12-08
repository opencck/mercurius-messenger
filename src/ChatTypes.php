<?php

declare(strict_types=1);

namespace Mercurius\Messenger;

/**
 * A channel that tells the kind of a chat by its id alone: a job, a mailing or a post of the agent goes to a place
 * without an incoming message, and the core still has to know whether other people read it. Only the adapter knows
 * how its messenger shapes ids; the core never guesses by the look of an id.
 *
 * spec: brief/channels.md#место-и-вид-чата — the kind of a chat comes from the adapter
 */
interface ChatTypes extends Messenger
{
    /** The kind of the chat, or null when the channel cannot tell. */
    public function kindOf(string $chatId): ?ChatType;
}
