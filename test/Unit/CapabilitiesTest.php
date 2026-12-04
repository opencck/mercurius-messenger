<?php

declare(strict_types=1);

namespace Mercurius\Messenger\Test\Unit;

use Mercurius\Messenger\Capabilities;
use Mercurius\Messenger\Formatting;
use PHPUnit\Framework\TestCase;

final class CapabilitiesTest extends TestCase
{
    public function testOldThreeArgumentCallKeepsTelegramLikeDefaults(): void
    {
        $capabilities = new Capabilities(true, 4096, true);

        self::assertTrue($capabilities->canDelete);
        self::assertSame(64, $capabilities->maxButtonDataBytes);
        self::assertSame(Formatting::Markdown, $capabilities->formatting);
        self::assertSame(0.0, $capabilities->minSendInterval);
        self::assertFalse($capabilities->threads);
        self::assertFalse($capabilities->topics);
    }
}
