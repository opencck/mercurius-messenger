<?php

declare(strict_types=1);

namespace Mercurius\Messenger\Test\Unit;

use Mercurius\Messenger\Capabilities;
use Mercurius\Messenger\Messenger;
use Mercurius\Messenger\ChatCapabilities;
use Mercurius\Messenger\ChatType;
use Mercurius\Messenger\ChatTypes;
use Mercurius\Messenger\ReactionMessenger;
use Mercurius\Messenger\RoutingMessenger;
use Mercurius\Messenger\SessionStatus;
use Mercurius\Messenger\Websocket\WebsocketMessenger;
use PHPUnit\Framework\TestCase;

final class RoutingMessengerTest extends TestCase
{
    private function channelWith(int $maxMessageLength): Messenger
    {
        $messenger = $this->createStub(Messenger::class);
        $messenger->method('capabilities')->willReturn(new Capabilities(true, $maxMessageLength, true));
        return $messenger;
    }

    public function testCapabilitiesFollowTheChannelOfTheChat(): void
    {
        $routing = new RoutingMessenger($this->channelWith(4096), ['ws:' => $this->channelWith(2000)]);

        self::assertSame(2000, $routing->capabilitiesOf('ws:p1')->maxMessageLength);
        self::assertSame(4096, $routing->capabilitiesOf('-100')->maxMessageLength);
        self::assertSame(4096, $routing->capabilities()->maxMessageLength);
    }

    public function testOptionalInterfacesFallBackForChannelsWithoutThem(): void
    {
        $routing = new RoutingMessenger($this->channelWith(4096), ['ws:' => $this->channelWith(2000)]);

        self::assertFalse($routing->react('ws:p1', 'm1', '👀'));
        self::assertFalse($routing->unreact('ws:p1', 'm1', '👀'));
        self::assertNull($routing->startStream('ws:p1', null, 'Начало'));
        self::assertFalse($routing->appendStream('ws:p1', 's1', 'ещё'));
        self::assertFalse($routing->stopStream('ws:p1', 's1'));
        self::assertFalse($routing->streamStep('ws:p1', 's1', 'c1', 'Ищу', \Mercurius\Messenger\StepState::Running));
        self::assertFalse($routing->sendEphemeral('ws:p1', 'u1', 'Только вам')->success);
        self::assertFalse($routing->setStatus('ws:p1', null, SessionStatus::Working));
    }

    public function testKindOfFollowsTheChannelOfTheChat(): void
    {
        $routing = new RoutingMessenger($this->channelWith(4096), ['ws:' => new WebsocketMessenger()]);

        self::assertInstanceOf(ChatTypes::class, $routing);
        self::assertInstanceOf(ChatCapabilities::class, $routing);
        self::assertSame(ChatType::Private, $routing->kindOf('ws:p1'));
        self::assertNull($routing->kindOf('-1005'), 'the default channel does not tell kinds');
    }

    public function testOptionalInterfacesReachTheChannelThatHasThem(): void
    {
        $reacting = $this->createMock(ReactionMessenger::class);
        $reacting->expects(self::once())->method('react')->with('-100', '7', '👍')->willReturn(true);
        $routing = new RoutingMessenger($reacting, ['ws:' => new WebsocketMessenger()]);

        self::assertTrue($routing->react('-100', '7', '👍'));
    }

    public function testStepsAndFeedbackOfAStreamReachTheChannelThatHasThem(): void
    {
        $streaming = $this->createMock(\Mercurius\Messenger\AnswerStreamMessenger::class);
        $streaming->expects(self::once())->method('streamStep')->with('slack:C1', 's1', 'c1', 'Ищу', \Mercurius\Messenger\StepState::Done)->willReturn(true);
        $streaming->expects(self::once())->method('stopStream')->with('slack:C1', 's1', 'Ответ', 'fb:7')->willReturn(true);
        $routing = new RoutingMessenger($this->channelWith(4096), ['slack:' => $streaming]);

        self::assertTrue($routing->streamStep('slack:C1', 's1', 'c1', 'Ищу', \Mercurius\Messenger\StepState::Done));
        self::assertTrue($routing->stopStream('slack:C1', 's1', 'Ответ', 'fb:7'));
    }
}
