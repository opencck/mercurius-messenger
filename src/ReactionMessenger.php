<?php

declare(strict_types=1);

namespace Mercurius\Messenger;

/**
 * A channel where the bot puts an emoji reaction on a message (a sign that the message was taken or done).
 * Optional: a caller checks `instanceof`; without it the sign is simply not shown.
 *
 * spec: brief/channels.md#возможности-мессенджера
 * ref: references/hermes-agent/gateway/platforms/base.py@e96221fa:L3379-L3384 (on_processing_start,
 *      on_processing_complete) — a reaction as the sign of processing, opt-in, best effort
 */
interface ReactionMessenger extends Messenger
{
    /** Puts the reaction on the message. Best effort: false when it failed. */
    public function react(string $chatId, string $messageId, string $emoji): bool;

    /** Takes the reaction back. Best effort. */
    public function unreact(string $chatId, string $messageId, string $emoji): bool;
}
