<?php

declare(strict_types=1);

namespace Mercurius\Messenger\Testing;

use Mercurius\Messenger\Button;
use Mercurius\Messenger\Messenger;
use Mercurius\Messenger\OutgoingMessage;
use PHPUnit\Framework\TestCase;

/**
 * What every channel must do, as tests: a package of a messenger extends it with its channel over a fake server and
 * gets the same checks as the others. Needs PHPUnit (a development dependency of the package that uses it).
 *
 * spec: brief/channels.md#как-добавить-мессенджер — a new messenger passes the contract test of the channel
 */
abstract class MessengerContract extends TestCase
{
    abstract protected function channel(): Messenger;

    /** a chat the channel can send to */
    abstract protected function chatId(): string;

    public function testNameIsStableAndNotEmpty(): void
    {
        $channel = $this->channel();

        self::assertNotSame('', $channel->name());
        self::assertSame($channel->name(), $channel->name());
    }

    public function testShortTextIsSent(): void
    {
        $result = $this->channel()->send(new OutgoingMessage($this->chatId(), 'Привет'));

        self::assertTrue($result->success, (string) $result->error);
        self::assertNotNull($result->messageId);
    }

    /** Whether it is split is the channel's own choice; the long text must not be refused. */
    public function testTextLongerThanOneMessageIsDelivered(): void
    {
        $channel = $this->channel();
        $text = \str_repeat('а', $channel->capabilities()->maxMessageLength * 2 + 10);

        $result = $channel->send(new OutgoingMessage($this->chatId(), $text));

        self::assertTrue($result->success, (string) $result->error);
        self::assertNotNull($result->messageId);
    }

    public function testEditFollowsCapabilities(): void
    {
        $channel = $this->channel();
        $sent = $channel->send(new OutgoingMessage($this->chatId(), 'Первый'));
        self::assertNotNull($sent->messageId);

        $edited = $channel->edit($this->chatId(), $sent->messageId, 'Второй');

        self::assertSame($channel->capabilities()->canEdit, $edited->success);
    }

    public function testButtonOverTheLimitIsAFailedResultNotAnException(): void
    {
        $channel = $this->channel();
        $limit = $channel->capabilities()->maxButtonDataBytes;
        if ($limit >= Button::MAX_DATA_BYTES) {
            self::markTestSkipped('the channel takes every button data');
        }

        $result = $channel->send(new OutgoingMessage(
            $this->chatId(),
            'Подтвердите',
            buttons: [[new Button('Да', \str_repeat('a', $limit + 1))]],
        ));

        self::assertFalse($result->success);
    }
}
