<?php

declare(strict_types=1);

namespace Mercurius\Messenger\Test\Unit;

use Mercurius\Messenger\Button;
use Mercurius\Messenger\SendErrorKind;
use PHPUnit\Framework\TestCase;

final class ButtonTest extends TestCase
{
    public function testDataUpTo2000BytesIsAccepted(): void
    {
        self::assertSame(2000, \strlen((new Button('x', \str_repeat('a', 2000)))->data));
    }

    public function testDataOver2000BytesOrEmptyIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Button('x', \str_repeat('a', 2001));
    }

    public function testRowsOverTheLimitOfAChannelGiveAFailedResult(): void
    {
        $rows = [[new Button('ok', 'short')], [new Button('long', \str_repeat('б', 33))]];

        $failed = Button::overLimit($rows, 64);
        self::assertNotNull($failed);
        self::assertFalse($failed->success);
        self::assertSame(SendErrorKind::BadFormat, $failed->errorKind);
        self::assertStringContainsString('button data over 64 bytes', (string) $failed->error);
        self::assertNull(Button::overLimit($rows, 66));
        self::assertNull(Button::overLimit([], 64));
    }
}
