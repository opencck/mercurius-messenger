<?php

declare(strict_types=1);

namespace Mercurius\Messenger\Test\Unit\Websocket;

use Mercurius\Messenger\AttachmentKind;
use Mercurius\Messenger\Button;
use Mercurius\Messenger\MediaKind;
use Mercurius\Messenger\ChatType;
use Mercurius\Messenger\IncomingCallback;
use Mercurius\Messenger\IncomingMessage;
use Mercurius\Messenger\OutgoingMessage;
use Mercurius\Messenger\RoutingMessenger;
use Mercurius\Messenger\Test\Support\RecordingConnection;
use Mercurius\Messenger\Websocket\DuplicateMessage;
use Mercurius\Messenger\Websocket\WebsocketMessenger;
use PHPUnit\Framework\TestCase;

final class WebsocketMessengerTest extends TestCase
{
    private static function connection(): RecordingConnection
    {
        return new RecordingConnection();
    }

    public function testAMessageWithButtonsGoesToTheClientOfTheChat(): void
    {
        $messenger = new WebsocketMessenger();
        $client = self::connection();
        $messenger->attach('ws:p1', $client);

        $result = $messenger->send(new OutgoingMessage('ws:p1', 'Привет', buttons: [[new Button('Да', 'ap:1:y')]]));

        self::assertTrue($result->success);
        self::assertSame('message', $client->frames[0]['type']);
        self::assertSame('Привет', $client->frames[0]['text']);
        self::assertSame($result->messageId, $client->frames[0]['id']);
        self::assertSame([[['text' => 'Да', 'data' => 'ap:1:y']]], $client->frames[0]['buttons']);

        self::assertTrue($messenger->edit('ws:p1', (string) $result->messageId, 'Пока')->success);
        self::assertSame(['type' => 'edit', 'id' => $result->messageId, 'text' => 'Пока', 'buttons' => [], 'chat' => 'ws:p1', 'seq' => 2], $client->frames[1]);
    }

    public function testFileLimitsAreThoseOfTheSocket(): void
    {
        $capabilities = (new WebsocketMessenger())->capabilities();

        self::assertSame(WebsocketMessenger::UPLOAD_MAX, $capabilities->uploadLimitBytes);
        self::assertSame(64_000_000, $capabilities->downloadLimitBytes);
    }

    public function testABigFileFromTheDiskGoesToTheShelfAndItsFrameOnlyNamesIt(): void
    {
        $messenger = new WebsocketMessenger();
        $client = self::connection();
        $messenger->attach('ws:p1', $client);
        $path = \sys_get_temp_dir() . \DIRECTORY_SEPARATOR . 'ws-' . \bin2hex(\random_bytes(6));
        $handle = \fopen($path, 'wb');
        self::assertNotFalse($handle);
        \ftruncate($handle, WebsocketMessenger::UPLOAD_MAX + 1);
        \fclose($handle);
        try {
            self::assertFalse($messenger->sendMediaFrom('ws:p1', \Mercurius\Messenger\MediaKind::Video, 'film.mp4', $path)->success, 'nobody keeps it');
            self::assertSame(0, \count($client->frames));

            /** @var \ArrayObject<int, array{string, string, string, bool}> $kept */
            $kept = new \ArrayObject();
            $messenger->useShelf(static function (string $chat, string $id, string $name, string $from) use ($kept, $path): bool {
                $kept->append([$chat, $id, $name, $from === $path]);
                return true;
            }, 2_000_000_000);
            $sent = $messenger->sendMediaFrom('ws:p1', \Mercurius\Messenger\MediaKind::Video, 'film.mp4', $path, 'Фильм');
        } finally {
            \unlink($path);
        }

        self::assertTrue($sent->success);
        self::assertSame([['ws:p1', $sent->messageId, 'film.mp4', true]], $kept->getArrayCopy());
        self::assertSame(['type' => 'file', 'id' => $sent->messageId, 'kind' => 'video', 'name' => 'film.mp4', 'caption' => 'Фильм', 'size' => WebsocketMessenger::UPLOAD_MAX + 1, 'file' => $sent->messageId, 'chat' => 'ws:p1', 'seq' => 1], $client->frames[0]);
        self::assertSame(2_000_000_000, $messenger->capabilities()->uploadLimitBytes);
    }

    public function testABigUploadIsNamedInAMessageAndItsBytesStayWithTheApplication(): void
    {
        $now = 1000;
        $messenger = new WebsocketMessenger(clock: static function () use (&$now): int {
            return $now;
        });
        $id = $messenger->nameUpload('p1', 'film.mp4', 'video/mp4', 1_500_000_000);
        $now += WebsocketMessenger::UPLOAD_TTL + 1;
        $message = $messenger->receive('ws:p1', 'p1', null, (string) \json_encode(['type' => 'message', 'files' => [['file_id' => $id]]]));

        self::assertInstanceOf(\Mercurius\Messenger\IncomingMessage::class, $message);
        self::assertSame([[$id, 'film.mp4', 1_500_000_000, \Mercurius\Messenger\AttachmentKind::Video]], \array_map(
            static fn(\Mercurius\Messenger\Attachment $a): array => [$a->fileId, $a->fileName, $a->size, $a->kind],
            $message->attachments,
        ));
        self::assertNull($messenger->download($id, 2_000_000_000));

        $other = $messenger->nameUpload('p1', 'film.mp4', 'video/mp4', 10);
        self::assertNull($messenger->takeUpload('p2', $other));
        self::assertTrue($messenger->takeUpload('p1', $other)['big'] ?? null);
        $late = $messenger->nameUpload('p1', 'film.mp4', 'video/mp4', 10);
        $now += WebsocketMessenger::BIG_TTL + 1;
        self::assertNull($messenger->takeUpload('p1', $late));
    }

    public function testASmallFileFromTheDiskGoesInItsFrame(): void
    {
        $messenger = new WebsocketMessenger();
        $client = self::connection();
        $messenger->attach('ws:p1', $client);
        $path = \sys_get_temp_dir() . \DIRECTORY_SEPARATOR . 'ws-' . \bin2hex(\random_bytes(6));
        \file_put_contents($path, 'abc');
        try {
            self::assertTrue($messenger->sendMediaFrom('ws:p1', \Mercurius\Messenger\MediaKind::Document, 'a.txt', $path)->success);
        } finally {
            \unlink($path);
        }
        self::assertSame(\base64_encode('abc'), $client->frames[0]['content_base64']);
        self::assertFalse($messenger->sendMediaFrom('ws:p1', \Mercurius\Messenger\MediaKind::Document, 'a.txt', $path)->success);
    }

    public function testEveryChatIsPrivate(): void
    {
        self::assertSame(\Mercurius\Messenger\ChatType::Private, (new WebsocketMessenger())->kindOf('ws:p1'));
    }

    public function testAButtonOverTheLimitIsRefusedWithoutAFrame(): void
    {
        $messenger = new WebsocketMessenger();
        $client = self::connection();
        $messenger->attach('ws:p1', $client);
        $rows = [[new Button('x', \str_repeat('a', 65))]];

        self::assertFalse($messenger->send(new OutgoingMessage('ws:p1', 'Привет', buttons: $rows))->success);
        self::assertFalse($messenger->edit('ws:p1', 'm1', 'Пока', buttons: $rows)->success);
        self::assertSame([], $client->frames);
    }

    public function testMessagesWhileNobodyIsConnectedWaitForTheClient(): void
    {
        $messenger = new WebsocketMessenger(outboxMax: 2);
        $messenger->send(new OutgoingMessage('ws:p1', 'один'));
        $messenger->send(new OutgoingMessage('ws:p1', 'два'));
        $messenger->send(new OutgoingMessage('ws:p1', 'три'));

        $client = self::connection();
        $messenger->attach('ws:p1', $client);

        self::assertSame(['два', 'три'], array_column($client->frames, 'text'), 'the oldest is dropped over the limit');
        $messenger->send(new OutgoingMessage('ws:p1', 'четыре'));
        self::assertCount(3, $client->frames, 'the outbox is not sent twice');
    }

    public function testAClosedConnectionIsForgotten(): void
    {
        $messenger = new WebsocketMessenger();
        $client = self::connection();
        $key = $messenger->attach('ws:p1', $client);
        $messenger->detach('ws:p1', $key);

        $messenger->send(new OutgoingMessage('ws:p1', 'потом'));
        self::assertSame([], $client->frames);
    }

    public function testIncomingFramesBecomeMessagesAndPresses(): void
    {
        $messenger = new WebsocketMessenger();
        $client = self::connection();
        $messenger->attach('ws:p1', $client);

        $message = $messenger->receive('ws:p1', 'p1', 'Owner', json_encode(['type' => 'message', 'text' => 'сделай отчёт', 'files' => [['name' => 'a.txt', 'mime' => 'text/plain', 'content_base64' => base64_encode('hello')]]], JSON_THROW_ON_ERROR));
        self::assertInstanceOf(IncomingMessage::class, $message);
        self::assertSame('ws', $message->messenger);
        self::assertSame('ws:p1', $message->chatId);
        self::assertSame('p1', $message->userId);
        self::assertTrue($message->isPrivateChat);
        self::assertSame('сделай отчёт', $message->text);
        self::assertCount(1, $message->attachments);
        self::assertSame('a.txt', $message->attachments[0]->fileName);
        self::assertSame('hello', $messenger->download($message->attachments[0]->fileId, 100));
        self::assertNull($messenger->download($message->attachments[0]->fileId, 2), 'over the limit');
        self::assertSame('ack', $client->frames[0]['type'], 'the client learns the id of its message');

        $press = $messenger->receive('ws:p1', 'p1', 'Owner', '{"type":"callback","data":"ap:7:y","message_id":"m3"}');
        self::assertInstanceOf(IncomingCallback::class, $press);
        self::assertSame('ap:7:y', $press->data);
        self::assertSame('m3', $press->messageId);
        $messenger->answerCallback($press->callbackId, 'Готово');
        self::assertSame(['type' => 'answer', 'callback_id' => $press->callbackId, 'text' => 'Готово', 'alert' => false, 'chat' => 'ws:p1'], $client->frames[1], 'an answer is not a chat event: no seq');
    }

    public function testAReplyCarriesTheQuoteOfThePieceTheMemberSelected(): void
    {
        $messenger = new WebsocketMessenger();
        $messenger->attach('ws:p1', self::connection());

        $message = $messenger->receive('ws:p1', 'p1', 'Owner', json_encode(['type' => 'message', 'text' => 'почему так?', 'reply_to' => 'm5', 'quote' => "  второй шаг  \n"], JSON_THROW_ON_ERROR));
        self::assertInstanceOf(IncomingMessage::class, $message);
        self::assertSame('m5', $message->replyToMessageId);
        self::assertSame('второй шаг', $message->quote);

        $long = $messenger->receive('ws:p1', 'p1', 'Owner', json_encode(['type' => 'message', 'text' => 'x', 'reply_to' => 'm5', 'quote' => str_repeat('я', 1100)], JSON_THROW_ON_ERROR));
        self::assertInstanceOf(IncomingMessage::class, $long);
        self::assertSame(WebsocketMessenger::QUOTE_MAX, mb_strlen((string) $long->quote), 'cut to the bound of a quote of Telegram');

        $alone = $messenger->receive('ws:p1', 'p1', 'Owner', json_encode(['type' => 'message', 'text' => 'x', 'quote' => 'без ответа'], JSON_THROW_ON_ERROR));
        self::assertInstanceOf(IncomingMessage::class, $alone);
        self::assertNull($alone->quote, 'a quote is of a reply only');
    }

    public function testAPublishedReplyShowsItsQuoteToTheChat(): void
    {
        $messenger = new WebsocketMessenger();
        $client = self::connection();
        $messenger->attach('ws:p1', $client);
        $message = $messenger->receive('ws:p1', 'p1', 'Owner', json_encode(['type' => 'message', 'text' => 'да', 'reply_to' => 'm5', 'quote' => 'шаг'], JSON_THROW_ON_ERROR));
        self::assertInstanceOf(IncomingMessage::class, $message);

        $messenger->published($message, 1);

        $frames = array_values(array_filter($client->frames, static fn(array $f): bool => ($f['type'] ?? null) === 'message'));
        self::assertSame(['m5', 'шаг'], [$frames[0]['reply_to'] ?? null, $frames[0]['quote'] ?? null]);
    }

    public function testBadFramesAreRefused(): void
    {
        $messenger = new WebsocketMessenger();
        $refused = 0;
        foreach (['not json', '{"type":"message"}', '{"type":"message","text":5}', '{"type":"spam"}', '{"type":"message","text":"x","files":[{"name":"a","content_base64":"%%%"}]}'] as $frame) {
            try {
                $messenger->receive('ws:p1', 'p1', null, $frame);
                self::fail($frame);
            } catch (\InvalidArgumentException) {
                $refused++;
            }
        }
        self::assertSame(5, $refused);
    }

    public function testFilesArePassedWhole(): void
    {
        $messenger = new WebsocketMessenger();
        $client = self::connection();
        $messenger->attach('ws:p1', $client);

        self::assertTrue($messenger->sendFile('ws:p1', 'r.txt', 'data', 'итог')->success);

        self::assertSame('file', $client->frames[0]['type']);
        self::assertSame('r.txt', $client->frames[0]['name']);
        self::assertSame(base64_encode('data'), $client->frames[0]['content_base64']);
        self::assertSame('итог', $client->frames[0]['caption']);
    }

    public function testTheRouterSendsByThePrefixOfTheChat(): void
    {
        $ws = new WebsocketMessenger();
        $client = self::connection();
        $ws->attach('ws:p1', $client);
        $other = new WebsocketMessenger();
        $otherClient = self::connection();
        $other->attach('100', $otherClient);
        $router = new RoutingMessenger($other, [WebsocketMessenger::PREFIX => $ws]);

        $router->send(new OutgoingMessage('ws:p1', 'в сокет'));
        $router->send(new OutgoingMessage('100', 'в телеграм'));

        self::assertSame(['в сокет'], array_column($client->frames, 'text'));
        self::assertSame(['в телеграм'], array_column($otherClient->frames, 'text'));
        self::assertSame($other->name(), $router->name());
        $press = $ws->receive('ws:p1', 'p1', null, '{"type":"callback","data":"x"}');
        self::assertInstanceOf(IncomingCallback::class, $press);
        $router->answerCallback($press->callbackId);
        self::assertSame('answer', $client->frames[1]['type'], 'a press of the socket is answered there');
    }

    public function testAChatWhoseChannelHasNoTopicsGetsAFailure(): void
    {
        $ws = new WebsocketMessenger();
        $client = self::connection();
        $ws->attach('ws:p1', $client);
        $router = new RoutingMessenger(new WebsocketMessenger(), [WebsocketMessenger::PREFIX => $ws]);

        self::assertNull($router->createTopic('ws:p1', 'Сайт'));
        self::assertFalse($router->closeTopic('ws:p1', '5'));
        self::assertTrue($router->sendPoll('ws:p1', 'Куда?', ['А', 'Б'])->success, 'the socket has polls');
        self::assertSame('poll', $client->frames[0]['type'] ?? null);
    }

    /** @return array{WebsocketMessenger, RecordingConnection, RecordingConnection, RecordingConnection} */
    private static function sharedChat(): array
    {
        $messenger = new WebsocketMessenger();
        $messenger->useAudience(static fn(string $chatId): ?array => $chatId === 'ws:c7' ? ['ws:p1', 'ws:p2'] : null);
        $p1 = self::connection();
        $p2 = self::connection();
        $p3 = self::connection();
        $messenger->attach('ws:p1', $p1);
        $messenger->attach('ws:p2', $p2);
        $messenger->attach('ws:p3', $p3);
        return [$messenger, $p1, $p2, $p3];
    }

    private static function frame(string $text, ?string $chat = null, ?string $clientId = null): string
    {
        $frame = ['type' => 'message', 'text' => $text];
        if ($chat !== null) {
            $frame['chat'] = $chat;
        }
        if ($clientId !== null) {
            $frame['client_id'] = $clientId;
        }
        return json_encode($frame, JSON_THROW_ON_ERROR);
    }

    public function testFrameOfAppChatReachesEveryMemberOfItsAudience(): void
    {
        [$messenger, $p1, $p2, $p3] = self::sharedChat();

        $messenger->send(new OutgoingMessage('ws:c7', 'всем'));

        foreach ([$p1, $p2] as $member) {
            self::assertCount(1, $member->frames);
            self::assertSame('всем', $member->frames[0]['text']);
            self::assertSame('ws:c7', $member->frames[0]['chat']);
            self::assertSame(1, $member->frames[0]['seq']);
        }
        self::assertSame([], $p3->frames, 'not a member of the chat');
    }

    public function testAMemberWhoIsAwayGetsTheFrameOfAppChatOnReturn(): void
    {
        $messenger = new WebsocketMessenger();
        $messenger->useAudience(static fn(string $chatId): array => ['ws:p1', 'ws:p2']);
        $p1 = self::connection();
        $messenger->attach('ws:p1', $p1);

        $messenger->send(new OutgoingMessage('ws:c7', 'пока тебя не было'));
        $p2 = self::connection();
        $messenger->attach('ws:p2', $p2);

        self::assertCount(1, $p1->frames);
        self::assertSame('пока тебя не было', $p2->frames[0]['text'] ?? null, 'the outbox keeps the frame per member address');
        self::assertSame('ws:c7', $p2->frames[0]['chat'] ?? null);
    }

    public function testFramesCarryChatAndSequence(): void
    {
        $messenger = new WebsocketMessenger();
        $client = self::connection();
        $messenger->attach('ws:p1', $client);

        $messenger->send(new OutgoingMessage('ws:p1', 'один'));
        $messenger->send(new OutgoingMessage('ws:p1', 'два'));

        self::assertSame([1, 2], array_column($client->frames, 'seq'));
        self::assertSame(['ws:p1', 'ws:p1'], array_column($client->frames, 'chat'));
    }

    public function testUnknownAppChatIsNotDelivered(): void
    {
        [$messenger, $p1, $p2, $p3] = self::sharedChat();
        $recorded = [];
        $messenger->useRecorder(static function (string $chatId, array $frame) use (&$recorded): void {
            $recorded[] = $chatId;
        });

        $messenger->send(new OutgoingMessage('ws:c9', 'никому'));
        $late = self::connection();
        $messenger->attach('ws:c9', $late);

        self::assertSame([], $p1->frames);
        self::assertSame([], $p2->frames);
        self::assertSame([], $p3->frames);
        self::assertSame([], $late->frames, 'nothing queued');
        self::assertSame([], $recorded);
    }

    public function testRepeatedClientIdGivesTheSameAck(): void
    {
        $messenger = new WebsocketMessenger();
        $client = self::connection();
        $messenger->attach('ws:p1', $client);

        $first = $messenger->receive('ws:p1', 'p1', null, self::frame('привет', clientId: 'x1'));
        $again = $messenger->receive('ws:p1', 'p1', null, self::frame('привет', clientId: 'x1'));

        self::assertInstanceOf(IncomingMessage::class, $first);
        self::assertInstanceOf(DuplicateMessage::class, $again);
        self::assertSame($first->messageId, $again->ackId);
        self::assertSame('ws:p1', $again->chatId);
        self::assertCount(2, $client->frames, 'the receipt is sent again');
        foreach ($client->frames as $ack) {
            self::assertSame(['type' => 'ack', 'id' => $first->messageId, 'chat' => 'ws:p1', 'clientId' => 'x1'], $ack);
        }
    }

    public function testClientIdIsPerChat(): void
    {
        [$messenger] = self::sharedChat();

        $personal = $messenger->receive('ws:p1', 'p1', null, self::frame('a', clientId: 'x1'));
        $shared = $messenger->receive('ws:p1', 'p1', null, self::frame('a', 'ws:c7', 'x1'));

        self::assertInstanceOf(IncomingMessage::class, $personal);
        self::assertInstanceOf(IncomingMessage::class, $shared);
        self::assertSame('ws:p1', $personal->chatId);
        self::assertSame('ws:c7', $shared->chatId);
        self::assertNotSame($personal->messageId, $shared->messageId);
    }

    public function testClientIdIsPerSender(): void
    {
        [$messenger, $p1, $p2] = self::sharedChat();

        $one = $messenger->receive('ws:p1', 'p1', null, self::frame('a', 'ws:c7', 'x1'));
        $two = $messenger->receive('ws:p2', 'p2', null, self::frame('b', 'ws:c7', 'x1'));

        self::assertInstanceOf(IncomingMessage::class, $one);
        self::assertInstanceOf(IncomingMessage::class, $two);
        self::assertSame([['type' => 'ack', 'id' => $one->messageId, 'chat' => 'ws:c7', 'clientId' => 'x1']], $p1->frames);
        self::assertSame([['type' => 'ack', 'id' => $two->messageId, 'chat' => 'ws:c7', 'clientId' => 'x1']], $p2->frames, 'nobody sees the receipt of another member');
    }

    public function testAnAckIsNotAChatEvent(): void
    {
        $messenger = new WebsocketMessenger();
        $client = self::connection();
        $messenger->attach('ws:p1', $client);
        $recorded = [];
        $messenger->useRecorder(static function (string $chatId, array $frame) use (&$recorded): void {
            $recorded[] = $frame;
        });

        $messenger->receive('ws:p1', 'p1', null, self::frame('a'));
        $messenger->send(new OutgoingMessage('ws:p1', 'ответ'));

        self::assertSame(['type' => 'ack', 'id' => $client->frames[0]['id'], 'chat' => 'ws:p1'], $client->frames[0], 'no seq, no clientId when none was given');
        self::assertSame(1, $client->frames[1]['seq'], 'the ack takes no number');
        self::assertSame(['message'], array_column($recorded, 'type'));
        self::assertSame([], $messenger->since('ws:p1', 1, $messenger->epoch()));
    }

    public function testRememberedClientIdsAreForgottenAfterADay(): void
    {
        $now = 1_000_000;
        $messenger = new WebsocketMessenger(clock: static function () use (&$now): int {
            return $now;
        });

        $first = $messenger->receive('ws:p1', 'p1', null, self::frame('a', clientId: 'x1'));
        $now += 86_401;
        $later = $messenger->receive('ws:p1', 'p1', null, self::frame('a', clientId: 'x1'));

        self::assertInstanceOf(IncomingMessage::class, $first);
        self::assertInstanceOf(IncomingMessage::class, $later, 'a day later the same number is a new message');
    }

    public function testRememberedClientIdsAreBounded(): void
    {
        $messenger = new WebsocketMessenger();
        for ($i = 0; $i <= WebsocketMessenger::REPEATS_MAX; $i++) {
            $messenger->receive('ws:p1', 'p1', null, self::frame('a', clientId: 'n' . $i));
        }

        self::assertInstanceOf(IncomingMessage::class, $messenger->receive('ws:p1', 'p1', null, self::frame('a', clientId: 'n0')), 'the oldest is forgotten');
        self::assertInstanceOf(DuplicateMessage::class, $messenger->receive('ws:p1', 'p1', null, self::frame('a', clientId: 'n' . WebsocketMessenger::REPEATS_MAX)));
    }

    public function testBadChatOrClientIdIsRefused(): void
    {
        $messenger = new WebsocketMessenger();
        $frames = [
            '{"type":"message","text":"x","chat":5}',
            '{"type":"message","text":"x","chat":"tg:100"}',
            '{"type":"message","text":"x","chat":"ws:a b"}',
            '{"type":"message","text":"x","client_id":"a b"}',
            '{"type":"message","text":"x","client_id":7}',
            json_encode(['type' => 'message', 'text' => 'x', 'client_id' => \str_repeat('a', 65)], JSON_THROW_ON_ERROR),
        ];
        $refused = 0;
        foreach ($frames as $frame) {
            try {
                $messenger->receive('ws:p1', 'p1', null, $frame);
                self::fail($frame);
            } catch (\InvalidArgumentException) {
                $refused++;
            }
        }
        self::assertSame(\count($frames), $refused);
        self::assertInstanceOf(IncomingMessage::class, $messenger->receive('ws:p1', 'p1', null, self::frame('x', clientId: \str_repeat('a', 64))));
    }

    public function testKindComesFromTheResolver(): void
    {
        [$messenger] = self::sharedChat();
        $messenger->useKinds(static fn(string $chatId): ChatType => $chatId === 'ws:c7' ? ChatType::Group : ChatType::Private);

        self::assertSame(ChatType::Group, $messenger->kindOf('ws:c7'));
        self::assertSame(ChatType::Private, $messenger->kindOf('ws:p1'));
        $shared = $messenger->receive('ws:p1', 'p1', null, self::frame('a', 'ws:c7'));
        self::assertInstanceOf(IncomingMessage::class, $shared);
        self::assertFalse($shared->isPrivateChat);
        self::assertSame(ChatType::Group, $shared->chatKind);
        $press = $messenger->receive('ws:p1', 'p1', null, '{"type":"callback","data":"x","chat":"ws:c7"}');
        self::assertInstanceOf(IncomingCallback::class, $press);
        self::assertSame('ws:c7', $press->chatId);
    }

    public function testSinceReplaysMissedFrames(): void
    {
        $messenger = new WebsocketMessenger();
        $client = self::connection();
        $messenger->attach('ws:p1', $client);
        $messenger->send(new OutgoingMessage('ws:p1', 'один'));
        $messenger->send(new OutgoingMessage('ws:p1', 'два'));
        $messenger->send(new OutgoingMessage('ws:p1', 'три'));

        $missed = $messenger->since('ws:p1', 1, $messenger->epoch());

        self::assertNotNull($missed);
        self::assertSame(['два', 'три'], array_column($missed, 'text'));
        self::assertSame([2, 3], array_column($missed, 'seq'));
        self::assertSame($client->frames[1], $missed[0], 'the same frame as was sent');
        self::assertNull($messenger->since('ws:p1', 1, 'another epoch'), 'a restart needs a snapshot');
    }

    public function testTheAnswerToAPressInASharedChatReachesOnlyThePresser(): void
    {
        [$messenger, $p1, $p2] = self::sharedChat();
        $recorded = [];
        $messenger->useRecorder(static function (string $chatId, array $frame) use (&$recorded): void {
            $recorded[] = $frame;
        });

        $press = $messenger->receive('ws:p1', 'p1', null, '{"type":"callback","data":"ap:7:y","chat":"ws:c7"}');
        self::assertInstanceOf(IncomingCallback::class, $press);
        self::assertSame('ws:c7', $press->chatId);
        $messenger->answerCallback($press->callbackId, 'Готово');

        self::assertSame([['type' => 'answer', 'callback_id' => $press->callbackId, 'text' => 'Готово', 'alert' => false, 'chat' => 'ws:c7']], $p1->frames);
        self::assertSame([], $p2->frames, 'another member never sees the answer');
        self::assertSame([], $messenger->since('ws:c7', 0, $messenger->epoch()), 'nor gets it from a replay');
        self::assertSame([], $recorded, 'nor is it history');
    }

    public function testTypingReachesTheChatButIsNotAChatEvent(): void
    {
        [$messenger, $p1, $p2, $p3] = self::sharedChat();
        $recorded = [];
        $messenger->useRecorder(static function (string $chatId, array $frame) use (&$recorded): void {
            $recorded[] = $frame;
        });

        $messenger->typing('ws:c7');
        $messenger->send(new OutgoingMessage('ws:c7', 'готово'));

        foreach ([$p1, $p2] as $member) {
            self::assertSame(['type' => 'typing', 'chat' => 'ws:c7'], $member->frames[0] ?? null);
            self::assertSame(1, $member->frames[1]['seq'] ?? null, 'typing takes no number');
        }
        self::assertSame([], $p3->frames);
        self::assertSame(['message'], array_column($recorded, 'type'));
        self::assertSame(['message'], array_column($messenger->since('ws:c7', 0, $messenger->epoch()) ?? [], 'type'));

        $away = new WebsocketMessenger();
        $away->typing('ws:p1');
        $late = self::connection();
        $away->attach('ws:p1', $late);
        self::assertSame([], $late->frames, 'typing does not wait in the outbox');
    }

    public function testRecorderSeesEveryChatFrameEvenWhenNobodyIsConnected(): void
    {
        $messenger = new WebsocketMessenger();
        $recorded = [];
        $messenger->useRecorder(static function (string $chatId, array $frame) use (&$recorded): void {
            $recorded[] = [$chatId, $frame];
        });

        $messenger->send(new OutgoingMessage('ws:p1', 'один'));
        $messenger->delete('ws:p1', 'm1');

        self::assertCount(2, $recorded);
        self::assertSame('ws:p1', $recorded[0][0]);
        self::assertSame('один', $recorded[0][1]['text']);
        self::assertSame(1, $recorded[0][1]['seq']);
        self::assertSame(['type' => 'delete', 'id' => 'm1', 'chat' => 'ws:p1', 'seq' => 2], $recorded[1][1]);
    }

    /** spec: brief/client-app.md#досылка-и-квитанции — ids of messages outlive the process in the history */
    public function testMessageIdsDifferBetweenProcesses(): void
    {
        $one = new WebsocketMessenger();
        $two = new WebsocketMessenger();

        self::assertNotSame($one->send(new OutgoingMessage('ws:p1', 'a'))->messageId, $two->send(new OutgoingMessage('ws:p1', 'a'))->messageId);
        $first = $one->receive('ws:p1', 'p1', null, self::frame('x'));
        $second = $two->receive('ws:p1', 'p1', null, self::frame('x'));
        self::assertInstanceOf(IncomingMessage::class, $first);
        self::assertInstanceOf(IncomingMessage::class, $second);
        self::assertNotSame($first->messageId, $second->messageId);
    }

    /** spec: brief/client-app.md#устройство-протокола — the question is seen live by the chat, like the answer */
    public function testAMemberMessageIsAChatEventWithoutTheClientId(): void
    {
        [$messenger, $p1, $p2, $p3] = self::sharedChat();
        $incoming = $messenger->receive('ws:p1', 'p1', 'Рома', self::frame('вопрос', 'ws:c7', 'x1'));
        self::assertInstanceOf(IncomingMessage::class, $incoming);

        $messenger->published($incoming, 7);

        $event = ['type' => 'message', 'id' => $incoming->messageId, 'from' => 'p1', 'member' => 7, 'name' => 'Рома',
            'text' => 'вопрос', 'reply_to' => null, 'files' => [], 'chat' => 'ws:c7', 'seq' => 1];
        self::assertSame($event, end($p2->frames));
        self::assertSame($event, end($p1->frames), 'the other devices of the sender see it too');
        self::assertSame([], $p3->frames);
        self::assertSame([$event], $messenger->since('ws:c7', 0, $messenger->epoch()));
        self::assertStringNotContainsString('x1', (string) json_encode(end($p2->frames)));
    }

    /** spec: brief/client-app.md#файлы-клиентского-приложения — a file that came over HTTP is named in the message by its id */
    public function testAnUploadedFileGoesWithAMessageOnce(): void
    {
        $messenger = new WebsocketMessenger();
        $id = $messenger->keepUpload('p1', '../../отчёт.pdf', 'application/pdf', '%PDF-1');

        $message = $messenger->receive('ws:p1', 'p1', 'Рома', json_encode(['type' => 'message', 'text' => '', 'files' => [['file_id' => $id]]], JSON_THROW_ON_ERROR));

        self::assertInstanceOf(IncomingMessage::class, $message);
        self::assertCount(1, $message->attachments);
        self::assertSame($id, $message->attachments[0]->fileId);
        self::assertSame('отчёт.pdf', $message->attachments[0]->fileName);
        self::assertSame('application/pdf', $message->attachments[0]->mimeType);
        self::assertSame(6, $message->attachments[0]->size);
        self::assertSame('%PDF-1', $messenger->download($id, 100));
        foreach ([$id, 'ws:unknown'] as $spent) {
            try {
                $messenger->receive('ws:p1', 'p1', 'Рома', json_encode(['type' => 'message', 'files' => [['file_id' => $spent]]], JSON_THROW_ON_ERROR));
                self::fail('a used or unknown upload is refused: ' . $spent);
            } catch (\InvalidArgumentException) {
            }
        }
    }

    public function testAnUploadNotUsedInTimeIsForgotten(): void
    {
        $now = 1000;
        $messenger = new WebsocketMessenger(clock: static function () use (&$now): int {
            return $now;
        });
        $id = $messenger->keepUpload('p1', 'a.txt', null, 'hello');
        $now += WebsocketMessenger::UPLOAD_TTL + 1;

        $this->expectException(\InvalidArgumentException::class);
        $messenger->receive('ws:p1', 'p1', null, json_encode(['type' => 'message', 'files' => [['file_id' => $id]]], JSON_THROW_ON_ERROR));
    }

    public function testFilesOfAPublishedMessageCarryTheirIds(): void
    {
        [$messenger, , $p2] = self::sharedChat();
        $id = $messenger->keepUpload('p1', 'a.png', 'image/png', 'PNG');
        $incoming = $messenger->receive('ws:p1', 'p1', 'Рома', json_encode(['type' => 'message', 'chat' => 'ws:c7', 'files' => [['file_id' => $id], ['name' => 'b.txt', 'content_base64' => base64_encode('b')]]], JSON_THROW_ON_ERROR));
        self::assertInstanceOf(IncomingMessage::class, $incoming);

        $messenger->published($incoming, 7);

        $second = $incoming->attachments[1]->fileId;
        self::assertSame([
            ['name' => 'a.png', 'mime' => 'image/png', 'size' => 3, 'file' => $id, 'kind' => 'photo'],
            ['name' => 'b.txt', 'mime' => null, 'size' => 1, 'file' => $second, 'kind' => 'document'],
        ], end($p2->frames)['files'] ?? null);
        self::assertStringStartsWith('ws:f', $second);
    }

    /** spec: brief/client-app.md#голос-в-клиентском-приложении — a recorded voice is a voice message, not an audio file */
    public function testAVoiceOfTheClientIsAVoiceMessageWithItsDuration(): void
    {
        [$messenger, , $p2] = self::sharedChat();
        $id = $messenger->keepUpload('p1', 'voice.webm', 'audio/webm', 'OPUS');
        $incoming = $messenger->receive('ws:p1', 'p1', 'Рома', json_encode(['type' => 'message', 'chat' => 'ws:c7', 'files' => [
            ['file_id' => $id, 'voice' => true, 'duration' => 7],
            ['name' => 'song.mp3', 'mime' => 'audio/mpeg', 'content_base64' => base64_encode('ID3'), 'duration' => 200],
            // a video taken by the camera of the input (spec: brief/client-app.md#фото-и-видео-с-камеры)
            ['name' => 'video.webm', 'mime' => 'video/webm', 'content_base64' => base64_encode('VP8'), 'duration' => 12],
        ]], JSON_THROW_ON_ERROR));
        self::assertInstanceOf(IncomingMessage::class, $incoming);
        self::assertSame([AttachmentKind::Video, 12], [$incoming->attachments[2]->kind, $incoming->attachments[2]->duration]);

        self::assertSame(AttachmentKind::Voice, $incoming->attachments[0]->kind);
        self::assertSame(7, $incoming->attachments[0]->duration);
        self::assertFalse($incoming->attachments[0]->forwarded);
        self::assertSame(AttachmentKind::Audio, $incoming->attachments[1]->kind);
        self::assertSame(200, $incoming->attachments[1]->duration);

        $messenger->published($incoming, 7);
        self::assertSame([
            ['name' => 'voice.webm', 'mime' => 'audio/webm', 'size' => 4, 'file' => $id, 'kind' => 'voice', 'duration' => 7, 'transcript' => null],
            ['name' => 'song.mp3', 'mime' => 'audio/mpeg', 'size' => 3, 'file' => $incoming->attachments[1]->fileId, 'kind' => 'audio', 'duration' => 200],
            ['name' => 'video.webm', 'mime' => 'video/webm', 'size' => 3, 'file' => $incoming->attachments[2]->fileId, 'kind' => 'video', 'duration' => 12],
        ], end($p2->frames)['files'] ?? null);
    }

    /** spec: brief/client-app.md#голос-в-клиентском-приложении — only a sound is a voice, and not longer than ten minutes */
    public function testAVoiceThatIsNotASoundOrTooLongIsRefused(): void
    {
        $messenger = new WebsocketMessenger();
        $bad = [
            ['name' => 'a.png', 'mime' => 'image/png', 'content_base64' => 'UE5H', 'voice' => true],
            ['name' => 'a.ogg', 'content_base64' => 'T2dn', 'voice' => true],
            ['name' => 'a.ogg', 'mime' => 'audio/ogg', 'content_base64' => 'T2dn', 'voice' => 'yes'],
            ['name' => 'a.ogg', 'mime' => 'audio/ogg', 'content_base64' => 'T2dn', 'voice' => true, 'duration' => 601],
            ['name' => 'a.ogg', 'mime' => 'audio/ogg', 'content_base64' => 'T2dn', 'voice' => true, 'duration' => 0],
            ['name' => 'a.pdf', 'mime' => 'application/pdf', 'content_base64' => 'UERG', 'duration' => 5],
            ['name' => 'v.webm', 'mime' => 'video/webm', 'content_base64' => 'VlA4', 'voice' => true],
        ];
        $refused = 0;
        foreach ($bad as $i => $file) {
            try {
                $messenger->receive('ws:p1', 'p1', null, json_encode(['type' => 'message', 'files' => [$file]], JSON_THROW_ON_ERROR));
                self::fail('refused: ' . $i);
            } catch (\InvalidArgumentException) {
                $refused++;
            }
        }
        self::assertSame(\count($bad), $refused);
    }

    /**
     * spec: brief/client-app.md#голос-в-клиентском-приложении — what a voice said comes to the chat as its own event, after
     * the message: numbered, replayed, recorded, cut to a bound
     */
    public function testATranscriptIsAnEventOfTheChat(): void
    {
        [$messenger, $p1, $p2] = self::sharedChat();
        $recorded = [];
        $messenger->useRecorder(static function (string $chat, array $frame) use (&$recorded): void {
            $recorded[] = $frame;
        });

        self::assertTrue($messenger->transcribed('ws:c7', 'cX-1', 'ws:uX-2', 'привет ' . str_repeat('а', 5000)));

        $event = end($p2->frames);
        self::assertIsArray($event);
        self::assertSame('transcript', $event['type'] ?? null);
        self::assertSame('cX-1', $event['message']);
        self::assertSame('ws:uX-2', $event['file']);
        self::assertSame('привет ' . str_repeat('а', WebsocketMessenger::TRANSCRIPT_MAX - 7), $event['text']);
        self::assertSame($event, end($p1->frames), 'the sender\'s other devices see it too');
        self::assertSame('transcript', $recorded[0]['type'] ?? null);
        self::assertSame('transcript', ($messenger->since('ws:c7', 0, $messenger->epoch()) ?? [])[0]['type'] ?? null);
        self::assertFalse($messenger->transcribed('ws:c999', 'c1', 'f1', 'x'), 'an unknown chat gets nothing');
    }

    /** spec: brief/client-app.md#голос-в-клиентском-приложении — the client app shows a sound of the agent as a sound */
    public function testAFileOfTheAgentNamesItsKind(): void
    {
        $messenger = new WebsocketMessenger();
        $client = self::connection();
        $messenger->attach('ws:p1', $client);

        $messenger->sendMedia('ws:p1', MediaKind::Voice, 'speech.ogg', 'OggS');
        $messenger->sendFile('ws:p1', 'song.mp3', 'ID3');
        $messenger->sendFile('ws:p1', 'report.pdf', '%PDF');

        self::assertSame(['voice', 'audio', 'document'], array_map(static fn(array $f): mixed => $f['kind'] ?? null, $client->frames));
    }

    private static function withUpload(string $id): string
    {
        return json_encode(['type' => 'message', 'files' => [['file_id' => $id]]], JSON_THROW_ON_ERROR);
    }

    /** spec: brief/client-app.md#файлы-клиентского-приложения — an upload is its owner's: its id is guessable */
    public function testAnUploadOfAnotherClientIsRefusedAndStaysItsOwners(): void
    {
        $messenger = new WebsocketMessenger();
        $id = $messenger->keepUpload('p1', 'a.txt', null, 'mine');

        try {
            $messenger->receive('ws:p2', 'p2', 'Чужой', self::withUpload($id));
            self::fail('another client named the upload');
        } catch (\InvalidArgumentException) {
        }
        $own = $messenger->receive('ws:p1', 'p1', 'Рома', self::withUpload($id));
        self::assertInstanceOf(IncomingMessage::class, $own);
        self::assertSame('mine', $messenger->download($id, 100), 'the agent reads a used upload');
    }

    public function testOneBadFileOfAMessageLeavesTheOtherUploadsUsable(): void
    {
        $messenger = new WebsocketMessenger();
        $first = $messenger->keepUpload('p1', 'a.txt', null, 'a');
        $second = $messenger->keepUpload('p1', 'b.txt', null, 'b');

        try {
            $messenger->receive('ws:p1', 'p1', null, json_encode(['type' => 'message', 'files' => [['file_id' => $first], ['file_id' => 'ws:nope'], ['file_id' => $second]]], JSON_THROW_ON_ERROR));
            self::fail('a bad id is refused');
        } catch (\InvalidArgumentException) {
        }
        try {
            $messenger->receive('ws:p1', 'p1', null, json_encode(['type' => 'message', 'files' => [['file_id' => $first], ['file_id' => $first]]], JSON_THROW_ON_ERROR));
            self::fail('one upload named twice is refused');
        } catch (\InvalidArgumentException) {
        }
        $message = $messenger->receive('ws:p1', 'p1', null, json_encode(['type' => 'message', 'files' => [['file_id' => $first], ['file_id' => $second]]], JSON_THROW_ON_ERROR));
        self::assertInstanceOf(IncomingMessage::class, $message);
        self::assertCount(2, $message->attachments);
    }

    public function testUploadsHaveTheirOwnBudgetsPerClientAndInAll(): void
    {
        $messenger = new WebsocketMessenger(filesMax: 4, uploadsMax: 30, uploadsPerUser: 20);
        $kept = $messenger->keepUpload('p1', 'a', null, str_repeat('a', 15));
        try {
            $messenger->keepUpload('p1', 'b', null, str_repeat('b', 6));
            self::fail('past the budget of the client');
        } catch (\OverflowException) {
        }
        $messenger->keepUpload('p2', 'c', null, str_repeat('c', 15));
        try {
            $messenger->keepUpload('p3', 'd', null, str_repeat('d', 1));
            self::fail('past the budget of all uploads');
        } catch (\OverflowException) {
        }
        // inline files have their own small store: they never push an upload out
        $messenger->receive('ws:p1', 'p1', null, json_encode(['type' => 'message', 'files' => [['name' => 'x', 'content_base64' => base64_encode('12345678')]]], JSON_THROW_ON_ERROR));
        self::assertInstanceOf(IncomingMessage::class, $messenger->receive('ws:p1', 'p1', null, self::withUpload($kept)));
    }

    /** spec: brief/client-app.md#места-мессенджеров-в-клиентском-приложении — an event of a place goes to the members on line, numbered */
    public function testAnEventOfAPlaceIsNumberedKeptAndSentOnlyToConnectedReaders(): void
    {
        $messenger = new WebsocketMessenger();
        $recorded = [];
        $messenger->useRecorder(static function (string $chat, array $frame) use (&$recorded): void {
            $recorded[] = $chat;
        });
        $messenger->useAudience(static fn(string $chatId): ?array => $chatId === 'telegram:-100#5' ? ['ws:p1', 'ws:p2'] : null);
        $online = self::connection();
        $messenger->attach('ws:p1', $online);

        $messenger->publish('telegram:-100#5', ['type' => 'message', 'id' => 7, 'text' => 'Привет']);
        $messenger->publish('telegram:-200', ['type' => 'message', 'id' => 8, 'text' => 'никому']);

        self::assertSame(['type' => 'message', 'id' => 7, 'text' => 'Привет', 'chat' => 'telegram:-100#5', 'seq' => 1], $online->frames[0]);
        self::assertCount(1, $online->frames);
        self::assertSame(['telegram:-100#5'], $recorded);
        $replay = $messenger->since('telegram:-100#5', 0, $messenger->epoch());
        self::assertNotNull($replay);
        self::assertSame(7, $replay[0]['id']);
        // a reader who comes later replays it; nothing waited in the outbox
        $late = self::connection();
        $messenger->attach('ws:p2', $late);
        self::assertSame([], $late->frames);
    }

    /** spec: brief/client-app.md#места-мессенджеров-в-клиентском-приложении — an upload sent into a place is taken once, by its own client */
    public function testAnUploadIsTakenOnceByItsOwnClient(): void
    {
        $messenger = new WebsocketMessenger();
        $id = $messenger->keepUpload('p1', 'a.txt', 'text/plain', 'abc');

        self::assertNull($messenger->takeUpload('p2', $id));
        self::assertSame(['name' => 'a.txt', 'mime' => 'text/plain', 'bytes' => 'abc', 'big' => false], $messenger->takeUpload('p1', $id));
        self::assertNull($messenger->takeUpload('p1', $id));
        self::assertNull($messenger->takeUpload('p1', 'ws:unknown'));
    }
}
