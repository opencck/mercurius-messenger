<?php

declare(strict_types=1);

namespace Mercurius\Messenger\Test\Unit;

use Mercurius\Messenger\Capabilities;
use Mercurius\Messenger\Channel;
use Mercurius\Messenger\RoutingChannel;
use PHPUnit\Framework\TestCase;

final class RoutingChannelTest extends TestCase
{
    private function channelWith(int $maxMessageLength): Channel
    {
        $channel = $this->createStub(Channel::class);
        $channel->method('capabilities')->willReturn(new Capabilities(true, $maxMessageLength, true));
        return $channel;
    }

    public function testCapabilitiesFollowTheChannelOfTheChat(): void
    {
        $routing = new RoutingChannel($this->channelWith(4096), ['ws:' => $this->channelWith(2000)]);

        self::assertSame(2000, $routing->capabilitiesOf('ws:p1')->maxMessageLength);
        self::assertSame(4096, $routing->capabilitiesOf('-100')->maxMessageLength);
        self::assertSame(4096, $routing->capabilities()->maxMessageLength);
    }
}
