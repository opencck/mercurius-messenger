<?php

declare(strict_types=1);

namespace Mercurius\Messenger\Test\Unit\Websocket;

use Mercurius\Messenger\Messenger;
use Mercurius\Messenger\Test\Support\RecordingConnection;
use Mercurius\Messenger\Testing\MessengerContract;
use Mercurius\Messenger\Websocket\WebsocketMessenger;

final class WebsocketContractTest extends MessengerContract
{
    protected function messenger(): Messenger
    {
        $messenger = new WebsocketMessenger();
        $messenger->attach($this->chatId(), new RecordingConnection());
        return $messenger;
    }

    protected function chatId(): string
    {
        return 'ws:p1';
    }
}
