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
    abstract protected function messenger(): Messenger;

    /** a chat the channel can send to */
    abstract protected function chatId(): string;

    public function testNameIsStableAndNotEmpty(): void
    {
        $messenger = $this->messenger();

        self::assertNotSame('', $messenger->name());
        self::assertSame($messenger->name(), $messenger->name());
    }

    public function testShortTextIsSent(): void
    {
        $result = $this->messenger()->send(new OutgoingMessage($this->chatId(), 'Привет'));

        self::assertTrue($result->success, (string) $result->error);
        self::assertNotNull($result->messageId);
    }

    /** Whether it is split is the channel's own choice; the long text must not be refused. */
    public function testTextLongerThanOneMessageIsDelivered(): void
    {
        $messenger = $this->messenger();
        $text = \str_repeat('а', $messenger->capabilities()->maxMessageLength * 2 + 10);

        $result = $messenger->send(new OutgoingMessage($this->chatId(), $text));

        self::assertTrue($result->success, (string) $result->error);
        self::assertNotNull($result->messageId);
    }

    public function testEditFollowsCapabilities(): void
    {
        $messenger = $this->messenger();
        $sent = $messenger->send(new OutgoingMessage($this->chatId(), 'Первый'));
        self::assertNotNull($sent->messageId);

        $edited = $messenger->edit($this->chatId(), $sent->messageId, 'Второй');

        self::assertSame($messenger->capabilities()->canEdit, $edited->success);
    }

    public function testButtonOverTheLimitIsAFailedResultNotAnException(): void
    {
        $messenger = $this->messenger();
        $limit = $messenger->capabilities()->maxButtonDataBytes;
        if ($limit >= Button::MAX_DATA_BYTES) {
            self::markTestSkipped('the channel takes every button data');
        }

        $result = $messenger->send(new OutgoingMessage(
            $this->chatId(),
            'Подтвердите',
            buttons: [[new Button('Да', \str_repeat('a', $limit + 1))]],
        ));

        self::assertFalse($result->success);
    }
}
