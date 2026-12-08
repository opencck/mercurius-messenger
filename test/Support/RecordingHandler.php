<?php

declare(strict_types=1);

namespace Mercurius\Messenger\Test\Support;

use Mercurius\Messenger\IncomingMessage;
use Mercurius\Messenger\MessageHandler;

use function Amp\delay;

/**
 * Records handled messages; optional per-text delays and failures simulate slow or broken handlers.
 */
final class RecordingHandler implements MessageHandler
{
    /** @var list<IncomingMessage> */
    public array $handled = [];

    /** @var list<string> "start:<text>" / "end:<text>" in the order they happened */
    public array $events = [];

    /**
     * @param array<string, float> $delays text => seconds to spend in the handler
     * @param list<string> $failOn texts for which the handler throws
     */
    public function __construct(private readonly array $delays = [], private readonly array $failOn = [])
    {
    }

    public function handle(IncomingMessage $message): void
    {
        $this->events[] = 'start:' . $message->text;
        if (isset($this->delays[$message->text])) {
            delay($this->delays[$message->text]);
        }
        if (\in_array($message->text, $this->failOn, true)) {
            $this->events[] = 'fail:' . $message->text;

            throw new \RuntimeException('handler failure');
        }
        $this->handled[] = $message;
        $this->events[] = 'end:' . $message->text;
    }

    /**
     * @return list<string>
     */
    public function texts(): array
    {
        return \array_map(static fn (IncomingMessage $m): string => $m->text, $this->handled);
    }

    /** A private text message of a chat, as a channel would give it. */
    public static function message(int $updateId, string $chatId, string $text): IncomingMessage
    {
        return new IncomingMessage(
            messenger: 'test',
            chatId: $chatId,
            userId: $chatId,
            userName: null,
            displayName: 'User',
            text: $text,
            messageId: (string) ($updateId * 10),
            replyToMessageId: null,
            isPrivateChat: true,
            receivedAt: new \DateTimeImmutable('@1763280000'),
            updateId: (string) $updateId,
        );
    }
}
