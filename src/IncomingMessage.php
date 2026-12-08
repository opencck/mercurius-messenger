<?php

declare(strict_types=1);

namespace Mercurius\Messenger;

use DateTimeImmutable;

/**
 * A normalized incoming message, independent of the platform.
 *
 * Every field comes from the outside world: treat `text`, `userName`, `displayName`, `chatTitle`, `topicName`,
 * `quote`, `replied` and `contentSummary` as untrusted data. The core reads the normalized fields; `raw` stays for
 * details only one messenger has.
 *
 * spec: brief/channels.md#входящее-сообщение-без-сырых-полей
 */
final readonly class IncomingMessage
{
    /**
     * @param string $messenger name of the channel that received the message (`Messenger::name()`)
     * @param string $text message text or media caption; empty for media without a caption and service messages
     * @param string $updateId platform delivery id used for deduplication (Telegram `update_id`)
     * @param string|null $threadId topic/thread inside the chat, if any
     * @param bool $isEdited the message is an edit of an earlier one
     * @param array<array-key, mixed> $raw the original platform payload (for media and other details)
     * @param list<Attachment> $attachments files that came with the message (voice, photo, video, document…)
     * @param list<Attachment> $repliedAttachments files of the message it replies to
     */
    public function __construct(
        public string $messenger,
        public string $chatId,
        public string $userId,
        public ?string $userName,
        public ?string $displayName,
        public string $text,
        public string $messageId,
        public ?string $replyToMessageId,
        public bool $isPrivateChat,
        public DateTimeImmutable $receivedAt,
        public string $updateId,
        public ?string $threadId = null,
        public bool $isEdited = false,
        public array $raw = [],
        /** @var list<Attachment> files that came with the message */
        public array $attachments = [],
        /** @var list<Attachment> files of the message this one replies to (a question to a photo sent earlier) */
        public array $repliedAttachments = [],
        /** the sender is another bot (only in groups, and only when the parser allows bots) */
        public bool $fromBot = false,
        ?ChatType $chatKind = null,
        /** the name of the group or channel; null in a private chat */
        public ?string $chatTitle = null,
        /** the group has topics (Telegram forum) */
        public bool $isForum = false,
        /** the thread is a conversation of its own (a forum topic, a Slack thread), not only a reply chain */
        public bool $threadIsConversation = false,
        /** the name of the topic the message is in, when the messenger tells it */
        public ?string $topicName = null,
        /** a service message: a topic with this name was opened */
        public ?string $topicOpened = null,
        /** the text is what someone else wrote and the sender forwarded */
        public bool $forwarded = false,
        /** the piece of the replied message the sender selected */
        public ?string $quote = null,
        /** the message this one answers; null for no reply and for the root of a topic */
        public ?RepliedMessage $replied = null,
        /** the chat got a new id */
        public ?ChatMove $moved = null,
        /** what a message without text was, `<kind> <detail>` (`sticker 😀`, `voice 5`); null when it has text */
        public ?string $contentSummary = null,
        /**
         * who started the branch the message is in (the author of a forum topic, of the first message of a thread);
         * a message in a branch the bot started is addressed to the bot
         */
        public ?string $threadStarterId = null,
    ) {
        $this->chatKind = $chatKind ?? ($isPrivateChat ? ChatType::Private : ChatType::Group);
    }

    /** private chat, group or channel; when not given — by `isPrivateChat` */
    public ChatType $chatKind;

    /**
     * Key for deduplication across channels: `<channel>:<updateId>`.
     */
    public function dedupeKey(): string
    {
        return $this->messenger . ':' . $this->updateId;
    }
}
