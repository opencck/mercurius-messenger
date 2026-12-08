<?php

declare(strict_types=1);

namespace Mercurius\Messenger;

/**
 * A channel that shows whether the agent is working on a conversation. Optional: without it the typing sign
 * (`Messenger::typing`) is all there is.
 *
 * spec: brief/channels.md#поток-ответа-и-рендер
 * ref: references/hermes-agent/gateway/platforms/base.py@e96221fa:L2829-L2832 (send_typing, stop_typing) — the sign
 *      of work carries the thread of the conversation; here the state is a value, not a start and a stop
 */
interface SessionStatusMessenger extends Messenger
{
    /** Sets the state of the conversation. Best effort: false when it failed or the messenger turned it off. */
    public function setStatus(string $chatId, ?string $threadId, SessionStatus $status): bool;
}
