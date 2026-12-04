<?php

declare(strict_types=1);

namespace Mercurius\Messenger\Test\Unit;

use Mercurius\Messenger\Capabilities;
use Mercurius\Messenger\Channel;
use Mercurius\Messenger\ChatCapabilities;
use Mercurius\Messenger\ChatKind;
use Mercurius\Messenger\ChatKinds;
use Mercurius\Messenger\ReactionChannel;
use Mercurius\Messenger\RoutingChannel;
use Mercurius\Messenger\SessionStatus;
use Mercurius\Messenger\Websocket\WebsocketChannel;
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

    public function testOptionalInterfacesFallBackForChannelsWithoutThem(): void
    {
        $routing = new RoutingChannel($this->channelWith(4096), ['ws:' => new WebsocketChannel()]);

        self::assertFalse($routing->react('ws:p1', 'm1', '👀'));
        self::assertFalse($routing->unreact('ws:p1', 'm1', '👀'));
        self::assertNull($routing->startStream('ws:p1', null, 'Начало'));
        self::assertFalse($routing->appendStream('ws:p1', 's1', 'ещё'));
        self::assertFalse($routing->stopStream('ws:p1', 's1'));
        self::assertFalse($routing->sendEphemeral('ws:p1', 'u1', 'Только вам')->success);
        self::assertFalse($routing->setStatus('ws:p1', null, SessionStatus::Working));
    }

    public function testKindOfFollowsTheChannelOfTheChat(): void
    {
        $routing = new RoutingChannel($this->channelWith(4096), ['ws:' => new WebsocketChannel()]);

        self::assertInstanceOf(ChatKinds::class, $routing);
        self::assertInstanceOf(ChatCapabilities::class, $routing);
        self::assertSame(ChatKind::Private, $routing->kindOf('ws:p1'));
        self::assertNull($routing->kindOf('-1005'), 'the default channel does not tell kinds');
    }

    public function testOptionalInterfacesReachTheChannelThatHasThem(): void
    {
        $reacting = $this->createMock(ReactionChannel::class);
        $reacting->expects(self::once())->method('react')->with('-100', '7', '👍')->willReturn(true);
        $routing = new RoutingChannel($reacting, ['ws:' => new WebsocketChannel()]);

        self::assertTrue($routing->react('-100', '7', '👍'));
    }
}
