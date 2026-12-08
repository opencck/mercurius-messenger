<?php

declare(strict_types=1);

namespace Mercurius\Messenger;

/**
 * Several channels behind one: a chat, a press or a file goes to the channel whose prefix its id starts with
 * (`ws:` — the WebSocket channel), everything else to the default channel. The application keeps one channel object
 * and gets a second channel without changes in its code. It offers every optional interface: a chat whose channel
 * lacks one gets the failure that interface promises (null, false or a failed result).
 */
final class RoutingMessenger implements
    Messenger,
    ForumMessenger,
    PollMessenger,
    ContactMessenger,
    LocationMessenger,
    RightsMessenger,
    FileUploads,
    AnswerStreamMessenger,
    ReactionMessenger,
    EphemeralMessenger,
    SessionStatusMessenger,
    ChatTypes,
    ChatCapabilities
{
    /** @param array<string, Messenger> $byPrefix id prefix => channel */
    public function __construct(
        private readonly Messenger $default,
        private readonly array $byPrefix,
    ) {
    }

    private function of(string $id): Messenger
    {
        foreach ($this->byPrefix as $prefix => $channel) {
            if ($prefix !== '' && str_starts_with($id, $prefix)) {
                return $channel;
            }
        }
        return $this->default;
    }

    public function name(): string
    {
        return $this->default->name();
    }

    public function send(OutgoingMessage $message): SendResult
    {
        return $this->of($message->chatId)->send($message);
    }

    public function edit(string $chatId, string $messageId, string $text, ParseMode $parseMode = ParseMode::Plain, array $buttons = []): SendResult
    {
        return $this->of($chatId)->edit($chatId, $messageId, $text, $parseMode, $buttons);
    }

    public function answerCallback(string $callbackId, ?string $text = null, bool $alert = false): void
    {
        $this->of($callbackId)->answerCallback($callbackId, $text, $alert);
    }

    public function delete(string $chatId, string $messageId): bool
    {
        return $this->of($chatId)->delete($chatId, $messageId);
    }

    public function leave(string $chatId): bool
    {
        return $this->of($chatId)->leave($chatId);
    }

    public function createTopic(string $chatId, string $name): ?string
    {
        $channel = $this->of($chatId);
        return $channel instanceof ForumMessenger ? $channel->createTopic($chatId, $name) : null;
    }

    public function editTopic(string $chatId, string $threadId, string $name): bool
    {
        $channel = $this->of($chatId);
        return $channel instanceof ForumMessenger && $channel->editTopic($chatId, $threadId, $name);
    }

    public function closeTopic(string $chatId, string $threadId): bool
    {
        $channel = $this->of($chatId);
        return $channel instanceof ForumMessenger && $channel->closeTopic($chatId, $threadId);
    }

    public function reopenTopic(string $chatId, string $threadId): bool
    {
        $channel = $this->of($chatId);
        return $channel instanceof ForumMessenger && $channel->reopenTopic($chatId, $threadId);
    }

    public function deleteTopic(string $chatId, string $threadId): bool
    {
        $channel = $this->of($chatId);
        return $channel instanceof ForumMessenger && $channel->deleteTopic($chatId, $threadId);
    }

    public function rights(string $chatId): ?BotRights
    {
        $channel = $this->of($chatId);
        return $channel instanceof RightsMessenger ? $channel->rights($chatId) : null;
    }

    public function sendFile(string $chatId, string $fileName, string $content, ?string $caption = null, ?string $threadId = null): SendResult
    {
        return $this->of($chatId)->sendFile($chatId, $fileName, $content, $caption, $threadId);
    }

    public function sendMedia(string $chatId, MediaKind $kind, string $fileName, string $content, ?string $caption = null, ?string $threadId = null): SendResult
    {
        return $this->of($chatId)->sendMedia($chatId, $kind, $fileName, $content, $caption, $threadId);
    }

    /** A channel without uploads from the disk gets the file read into memory, within its own limit. */
    public function sendMediaFrom(string $chatId, MediaKind $kind, string $fileName, string $path, ?string $caption = null, ?string $threadId = null): SendResult
    {
        $channel = $this->of($chatId);
        if ($channel instanceof FileUploads) {
            return $channel->sendMediaFrom($chatId, $kind, $fileName, $path, $caption, $threadId);
        }
        $content = @\file_get_contents($path);
        return $content === false
            ? SendResult::failed(SendErrorKind::NotFound, 'the file to upload is not readable')
            : $channel->sendMedia($chatId, $kind, $fileName, $content, $caption, $threadId);
    }

    /** The limit of the default channel: the one files of the agent go through. */
    public function uploadLimit(): int
    {
        $channel = $this->of('');
        return $channel instanceof FileUploads ? $channel->uploadLimit() : self::IN_MEMORY_MAX;
    }

    /** a file a channel without uploads from the disk takes as a string */
    public const IN_MEMORY_MAX = 20_000_000;

    public function sendLocation(string $chatId, float $latitude, float $longitude, ?string $threadId = null): SendResult
    {
        $channel = $this->of($chatId);
        return $channel instanceof LocationMessenger ? $channel->sendLocation($chatId, $latitude, $longitude, $threadId) : self::unsupported();
    }

    public function download(string $fileId, int $maxBytes): ?string
    {
        return $this->of($fileId)->download($fileId, $maxBytes);
    }

    public function sendContact(string $chatId, string $phone, string $firstName, ?string $lastName = null, ?string $threadId = null): SendResult
    {
        $channel = $this->of($chatId);
        return $channel instanceof ContactMessenger ? $channel->sendContact($chatId, $phone, $firstName, $lastName, $threadId) : self::unsupported();
    }

    public function sendPoll(string $chatId, string $question, array $options, bool $anonymous = true, bool $multiple = false, ?string $threadId = null): SendResult
    {
        $channel = $this->of($chatId);
        return $channel instanceof PollMessenger ? $channel->sendPoll($chatId, $question, $options, $anonymous, $multiple, $threadId) : self::unsupported();
    }

    public function typing(string $chatId): void
    {
        $this->of($chatId)->typing($chatId);
    }

    public function startStream(string $chatId, ?string $threadId, string $text): ?string
    {
        $channel = $this->of($chatId);
        return $channel instanceof AnswerStreamMessenger ? $channel->startStream($chatId, $threadId, $text) : null;
    }

    public function appendStream(string $chatId, string $streamId, string $delta): bool
    {
        $channel = $this->of($chatId);
        return $channel instanceof AnswerStreamMessenger && $channel->appendStream($chatId, $streamId, $delta);
    }

    public function streamStep(string $chatId, string $streamId, string $stepId, string $title, StepState $state): bool
    {
        $channel = $this->of($chatId);
        return $channel instanceof AnswerStreamMessenger && $channel->streamStep($chatId, $streamId, $stepId, $title, $state);
    }

    public function stopStream(string $chatId, string $streamId, ?string $finalText = null, ?string $feedback = null): bool
    {
        $channel = $this->of($chatId);
        return $channel instanceof AnswerStreamMessenger && $channel->stopStream($chatId, $streamId, $finalText, $feedback);
    }

    public function react(string $chatId, string $messageId, string $emoji): bool
    {
        $channel = $this->of($chatId);
        return $channel instanceof ReactionMessenger && $channel->react($chatId, $messageId, $emoji);
    }

    public function unreact(string $chatId, string $messageId, string $emoji): bool
    {
        $channel = $this->of($chatId);
        return $channel instanceof ReactionMessenger && $channel->unreact($chatId, $messageId, $emoji);
    }

    public function sendEphemeral(string $chatId, string $userId, string $text, ?string $threadId = null): SendResult
    {
        $channel = $this->of($chatId);
        return $channel instanceof EphemeralMessenger ? $channel->sendEphemeral($chatId, $userId, $text, $threadId) : self::unsupported();
    }

    public function setStatus(string $chatId, ?string $threadId, SessionStatus $status): bool
    {
        $channel = $this->of($chatId);
        return $channel instanceof SessionStatusMessenger && $channel->setStatus($chatId, $threadId, $status);
    }

    private static function unsupported(): SendResult
    {
        return SendResult::failed(SendErrorKind::Unknown, 'the channel of this chat does not support it');
    }

    /** What the default channel can do: callers that ask without a chat get the main channel's limits. */
    public function capabilities(): Capabilities
    {
        return $this->default->capabilities();
    }

    /**
     * What the channel of this chat can do: a WebSocket chat gets the limits of the WebSocket channel, not of the
     * default one.
     *
     * spec: brief/channels.md#возможности-канала
     */
    public function capabilitiesOf(string $chatId): Capabilities
    {
        return $this->of($chatId)->capabilities();
    }

    public function kindOf(string $chatId): ?ChatType
    {
        $channel = $this->of($chatId);
        return $channel instanceof ChatTypes ? $channel->kindOf($chatId) : null;
    }
}
