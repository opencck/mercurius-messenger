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
    FileDownloads,
    AnswerStreamMessenger,
    StepDetailMessenger,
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
        foreach ($this->byPrefix as $prefix => $messenger) {
            if ($prefix !== '' && str_starts_with($id, $prefix)) {
                return $messenger;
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
        $messenger = $this->of($chatId);
        return $messenger instanceof ForumMessenger ? $messenger->createTopic($chatId, $name) : null;
    }

    public function editTopic(string $chatId, string $threadId, string $name): bool
    {
        $messenger = $this->of($chatId);
        return $messenger instanceof ForumMessenger && $messenger->editTopic($chatId, $threadId, $name);
    }

    public function closeTopic(string $chatId, string $threadId): bool
    {
        $messenger = $this->of($chatId);
        return $messenger instanceof ForumMessenger && $messenger->closeTopic($chatId, $threadId);
    }

    public function reopenTopic(string $chatId, string $threadId): bool
    {
        $messenger = $this->of($chatId);
        return $messenger instanceof ForumMessenger && $messenger->reopenTopic($chatId, $threadId);
    }

    public function deleteTopic(string $chatId, string $threadId): bool
    {
        $messenger = $this->of($chatId);
        return $messenger instanceof ForumMessenger && $messenger->deleteTopic($chatId, $threadId);
    }

    public function rights(string $chatId): ?BotRights
    {
        $messenger = $this->of($chatId);
        return $messenger instanceof RightsMessenger ? $messenger->rights($chatId) : null;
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
        $messenger = $this->of($chatId);
        if ($messenger instanceof FileUploads) {
            return $messenger->sendMediaFrom($chatId, $kind, $fileName, $path, $caption, $threadId);
        }
        $content = @\file_get_contents($path);
        return $content === false
            ? SendResult::failed(SendErrorKind::NotFound, 'the file to upload is not readable')
            : $messenger->sendMedia($chatId, $kind, $fileName, $content, $caption, $threadId);
    }

    /** The limit of the default channel: the one files of the agent go through. */
    public function uploadLimit(): int
    {
        $messenger = $this->of('');
        return $messenger instanceof FileUploads ? $messenger->uploadLimit() : self::IN_MEMORY_MAX;
    }

    /** a file a channel without uploads from the disk takes as a string */
    public const IN_MEMORY_MAX = 20_000_000;

    public function sendLocation(string $chatId, float $latitude, float $longitude, ?string $threadId = null): SendResult
    {
        $messenger = $this->of($chatId);
        return $messenger instanceof LocationMessenger ? $messenger->sendLocation($chatId, $latitude, $longitude, $threadId) : self::unsupported();
    }

    public function download(string $fileId, int $maxBytes): ?string
    {
        return $this->of($fileId)->download($fileId, $maxBytes);
    }

    /** A channel that gives files only as strings writes what it gives within its own limit. */
    public function downloadTo(string $fileId, string $path, int $maxBytes): bool
    {
        $messenger = $this->of($fileId);
        if ($messenger instanceof FileDownloads) {
            return $messenger->downloadTo($fileId, $path, $maxBytes);
        }
        $bytes = $messenger->download($fileId, \min($maxBytes, self::IN_MEMORY_MAX));
        return $bytes !== null && @\file_put_contents($path, $bytes) !== false;
    }

    public function sendContact(string $chatId, string $phone, string $firstName, ?string $lastName = null, ?string $threadId = null): SendResult
    {
        $messenger = $this->of($chatId);
        return $messenger instanceof ContactMessenger ? $messenger->sendContact($chatId, $phone, $firstName, $lastName, $threadId) : self::unsupported();
    }

    public function sendPoll(string $chatId, string $question, array $options, bool $anonymous = true, bool $multiple = false, ?string $threadId = null): SendResult
    {
        $messenger = $this->of($chatId);
        return $messenger instanceof PollMessenger ? $messenger->sendPoll($chatId, $question, $options, $anonymous, $multiple, $threadId) : self::unsupported();
    }

    public function typing(string $chatId): void
    {
        $this->of($chatId)->typing($chatId);
    }

    public function startStream(string $chatId, ?string $threadId, string $text): ?string
    {
        $messenger = $this->of($chatId);
        return $messenger instanceof AnswerStreamMessenger ? $messenger->startStream($chatId, $threadId, $text) : null;
    }

    public function appendStream(string $chatId, string $streamId, string $delta): bool
    {
        $messenger = $this->of($chatId);
        return $messenger instanceof AnswerStreamMessenger && $messenger->appendStream($chatId, $streamId, $delta);
    }

    public function streamStep(string $chatId, string $streamId, string $stepId, string $title, StepState $state): bool
    {
        $messenger = $this->of($chatId);
        return $messenger instanceof AnswerStreamMessenger && $messenger->streamStep($chatId, $streamId, $stepId, $title, $state);
    }

    public function streamStepInfo(string $chatId, string $streamId, string $stepId, string $title, StepState $state, StepInfo $info): bool
    {
        $messenger = $this->of($chatId);
        return $messenger instanceof StepDetailMessenger
            ? $messenger->streamStepInfo($chatId, $streamId, $stepId, $title, $state, $info)
            : $messenger instanceof AnswerStreamMessenger && $messenger->streamStep($chatId, $streamId, $stepId, $title, $state);
    }

    public function stopStream(string $chatId, string $streamId, ?string $finalText = null, ?string $feedback = null): bool
    {
        $messenger = $this->of($chatId);
        return $messenger instanceof AnswerStreamMessenger && $messenger->stopStream($chatId, $streamId, $finalText, $feedback);
    }

    public function react(string $chatId, string $messageId, string $emoji): bool
    {
        $messenger = $this->of($chatId);
        return $messenger instanceof ReactionMessenger && $messenger->react($chatId, $messageId, $emoji);
    }

    public function unreact(string $chatId, string $messageId, string $emoji): bool
    {
        $messenger = $this->of($chatId);
        return $messenger instanceof ReactionMessenger && $messenger->unreact($chatId, $messageId, $emoji);
    }

    public function sendEphemeral(string $chatId, string $userId, string $text, ?string $threadId = null): SendResult
    {
        $messenger = $this->of($chatId);
        return $messenger instanceof EphemeralMessenger ? $messenger->sendEphemeral($chatId, $userId, $text, $threadId) : self::unsupported();
    }

    public function setStatus(string $chatId, ?string $threadId, SessionStatus $status): bool
    {
        $messenger = $this->of($chatId);
        return $messenger instanceof SessionStatusMessenger && $messenger->setStatus($chatId, $threadId, $status);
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
     * spec: brief/channels.md#возможности-мессенджера
     */
    public function capabilitiesOf(string $chatId): Capabilities
    {
        return $this->of($chatId)->capabilities();
    }

    public function kindOf(string $chatId): ?ChatType
    {
        $messenger = $this->of($chatId);
        return $messenger instanceof ChatTypes ? $messenger->kindOf($chatId) : null;
    }
}
