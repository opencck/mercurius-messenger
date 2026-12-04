<?php

declare(strict_types=1);

namespace Mercurius\Messenger;

/**
 * An inline button under a message. Pressing it sends `data` back as an `IncomingCallback`.
 * The data carries a short id, not a payload. Each channel has its own limit (Telegram: 64 bytes,
 * `Capabilities::$maxButtonDataBytes`); the button itself only refuses what no messenger takes.
 *
 * spec: brief/channels.md#кнопки-в-мессенджерах — the limit of the data belongs to the channel
 */
final readonly class Button
{
    /** the ceiling over all channels (Slack takes 2000 bytes in a button value) */
    public const MAX_DATA_BYTES = 2000;

    public function __construct(
        public string $text,
        public string $data,
    ) {
        if ($text === '' || $data === '' || \strlen($data) > self::MAX_DATA_BYTES) {
            throw new \InvalidArgumentException('A button needs text and 1-2000 bytes of data');
        }
    }

    /**
     * A failed result when a button of the rows carries more data than the channel takes, null when all fit. The
     * channel returns it without calling its API: an exception in the middle of a run would lose the whole answer.
     *
     * @param list<list<self>> $rows
     */
    public static function overLimit(array $rows, int $maxBytes): ?SendResult
    {
        foreach ($rows as $row) {
            foreach ($row as $button) {
                if (\strlen($button->data) > $maxBytes) {
                    return SendResult::failed(SendErrorKind::BadFormat, \sprintf('button data over %d bytes', $maxBytes));
                }
            }
        }
        return null;
    }
}
