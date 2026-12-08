<?php

declare(strict_types=1);

namespace Mercurius\Messenger;

/**
 * A channel that shows a message in a group to one person only (Slack `chat.postEphemeral`): a hint or a refusal
 * that the others should not see. Optional: without it the caller writes to the person privately or not at all.
 *
 * spec: brief/channels.md#возможности-мессенджера
 */
interface EphemeralMessenger extends Messenger
{
    /** Shows the text to the user in the chat; a failed result when the channel could not. */
    public function sendEphemeral(string $chatId, string $userId, string $text, ?string $threadId = null): SendResult;
}
