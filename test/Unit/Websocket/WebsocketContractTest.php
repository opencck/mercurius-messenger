<?php

declare(strict_types=1);

namespace Mercurius\Messenger\Test\Unit\Websocket;

use Mercurius\Messenger\Channel;
use Mercurius\Messenger\Test\Support\RecordingConnection;
use Mercurius\Messenger\Testing\ChannelContract;
use Mercurius\Messenger\Websocket\WebsocketChannel;

final class WebsocketContractTest extends ChannelContract
{
    protected function channel(): Channel
    {
        $channel = new WebsocketChannel();
        $channel->attach($this->chatId(), new RecordingConnection());
        return $channel;
    }

    protected function chatId(): string
    {
        return 'ws:p1';
    }
}
