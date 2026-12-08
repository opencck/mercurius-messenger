<?php

declare(strict_types=1);

namespace Mercurius\Messenger;

/**
 * A channel with a native stream of the answer (Slack `chat.startStream`): text is appended to one message as it
 * comes, without editing it again and again. Optional: a channel without it is streamed by edits of one message
 * (`Messenger::edit`), and a channel without edits gets only the final text.
 *
 * spec: brief/channels.md#поток-ответа-и-рендер — one stream of the answer, three implementations
 * ref: references/hermes-agent/gateway/platforms/base.py@e96221fa:L1934-L1953 (supports_draft_streaming, send_draft)
 *      — a native draft as a separate transport of streaming with the edit as the fallback
 */
interface AnswerStreamMessenger extends Messenger
{
    /** Starts a stream with its first text; its id, or null when the channel could not start it (fall back to edits). */
    public function startStream(string $chatId, ?string $threadId, string $text): ?string;

    /** Appends text to the stream. False when it failed: the caller ends the stream and sends the rest anew. */
    public function appendStream(string $chatId, string $streamId, string $delta): bool;

    /**
     * Shows a step of the run in the stream (a tool call), by its id: a step shown again changes its state. False when
     * the channel could not: the caller goes on without steps.
     */
    public function streamStep(string $chatId, string $streamId, string $stepId, string $title, StepState $state): bool;

    /**
     * Ends the stream, with its final text when given. Best effort.
     *
     * @param string|null $feedback the data of the buttons of feedback under the answer (`<feedback>:up`, `<feedback>:down`);
     *                              null — none
     */
    public function stopStream(string $chatId, string $streamId, ?string $finalText = null, ?string $feedback = null): bool;
}
