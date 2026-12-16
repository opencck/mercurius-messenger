<?php

declare(strict_types=1);

namespace Mercurius\Messenger\Test\Unit\Websocket;

use Mercurius\Messenger\SessionStatus;
use Mercurius\Messenger\StepState;
use Mercurius\Messenger\Test\Support\RecordingConnection;
use Mercurius\Messenger\Websocket\WebsocketMessenger;
use PHPUnit\Framework\TestCase;

final class WebsocketStreamTest extends TestCase
{
    public function testStreamFramesInOrder(): void
    {
        $messenger = new WebsocketMessenger();
        $client = new RecordingConnection();
        $messenger->attach('ws:p1', $client);

        $id = $messenger->startStream('ws:p1', null, '');
        self::assertNotNull($id);
        self::assertTrue($messenger->appendStream('ws:p1', $id, 'a'));
        self::assertTrue($messenger->appendStream('ws:p1', $id, 'b'));
        self::assertTrue($messenger->streamStep('ws:p1', $id, 't1', 'Search', StepState::Running));
        self::assertTrue($messenger->streamStep('ws:p1', $id, 't1', 'Search', StepState::Done));
        self::assertTrue($messenger->stopStream('ws:p1', $id, 'ab'));

        self::assertSame(
            ['stream.start', 'stream.delta', 'stream.delta', 'stream.step', 'stream.step', 'stream.stop'],
            array_column($client->frames, 'type'),
        );
        self::assertSame(array_fill(0, 6, $id), array_column($client->frames, 'stream'));
        self::assertSame(['a', 'b'], [$client->frames[1]['text'], $client->frames[2]['text']]);
        self::assertSame(['t1', 'Search', 'running'], [$client->frames[3]['step'], $client->frames[3]['title'], $client->frames[3]['state']]);
        self::assertSame('done', $client->frames[4]['state']);
        self::assertSame([1, 2, 3, 4, 5, 6], array_column($client->frames, 'seq'));
        self::assertSame('ab', $client->frames[5]['text']);
    }

    /** spec: brief/client-app.md#подробности-шага */
    public function testAStepTellsWhatItIs(): void
    {
        $messenger = new WebsocketMessenger();
        $client = new RecordingConnection();
        $messenger->attach('ws:p1', $client);
        $id = (string) $messenger->startStream('ws:p1', null, '');
        $info = new \Mercurius\Messenger\StepInfo('write_file', 'edit', 'a.txt', '+1 −0', '', 'edit', false, true, 12);

        self::assertTrue($messenger->streamStepInfo('ws:p1', $id, 't1', 'Write', StepState::Done, $info));
        $frame = $client->frames[1];
        self::assertSame(['t1', 'Write', 'done', 'write_file', 'a.txt', 12], [$frame['step'], $frame['title'], $frame['state'], $frame['tool'], $frame['target'], $frame['detail']]);
        self::assertFalse($messenger->streamStepInfo('ws:p1', 'none', 't1', 'Write', StepState::Done, $info), 'an unknown stream');
    }

    public function testStopMakesAMessageInHistoryOrder(): void
    {
        $messenger = new WebsocketMessenger();
        $client = new RecordingConnection();
        $messenger->attach('ws:p1', $client);
        $recorded = [];
        $messenger->useRecorder(static function (string $chat, array $frame) use (&$recorded): void {
            $recorded[] = $frame;
        });

        $id = (string) $messenger->startStream('ws:p1', null, 'x');
        self::assertTrue($messenger->stopStream('ws:p1', $id, 'xy'));
        $next = $messenger->send(new \Mercurius\Messenger\OutgoingMessage('ws:p1', 'after'));

        $stop = $client->frames[1];
        self::assertSame($stop, $recorded[1]);
        self::assertSame('stream.stop', $stop['type']);
        self::assertIsString($stop['message']);
        self::assertNotSame('', $stop['message']);
        self::assertNotSame($stop['message'], $next->messageId);
        self::assertSame(3, $client->frames[2]['seq']);
        // a stopped stream takes no more frames
        self::assertFalse($messenger->appendStream('ws:p1', $id, 'z'));
        self::assertFalse($messenger->stopStream('ws:p1', $id));
    }

    public function testStopWithoutAFinalTextCarriesTheAccumulatedText(): void
    {
        $messenger = new WebsocketMessenger();
        $client = new RecordingConnection();
        $messenger->attach('ws:p1', $client);

        $id = (string) $messenger->startStream('ws:p1', null, 'ab');
        $messenger->appendStream('ws:p1', $id, 'cd');
        $messenger->stopStream('ws:p1', $id);

        self::assertSame('abcd', $client->frames[2]['text']);
    }

    public function testStatusFrame(): void
    {
        $messenger = new WebsocketMessenger();
        $client = new RecordingConnection();
        $messenger->attach('ws:p1', $client);

        self::assertTrue($messenger->setStatus('ws:p1', null, SessionStatus::Working));
        self::assertTrue($messenger->setStatus('ws:p1', null, SessionStatus::Idle));

        // when the turn began: the client counts its time
        $working = $client->frames[0] ?? [];
        $idle = $client->frames[1] ?? [];
        $since = $working['since'] ?? null;
        self::assertIsString($since);
        self::assertMatchesRegularExpression('~^\d{4}-\d\d-\d\dT~', $since);
        self::assertSame('working', $working['status'] ?? null);
        self::assertSame(['idle', null], [$idle['status'] ?? null, $idle['since'] ?? null]);
    }

    public function testStreamToUnknownChatFails(): void
    {
        $messenger = new WebsocketMessenger();
        $messenger->useAudience(static fn(string $chat): ?array => null);

        self::assertNull($messenger->startStream('ws:c9', null, 'x'));
        self::assertFalse($messenger->setStatus('ws:c9', null, SessionStatus::Working));
        self::assertFalse($messenger->appendStream('ws:c9', 's1', 'x'));
    }

    public function testStreamGoesToEveryMemberOfASharedChat(): void
    {
        $messenger = new WebsocketMessenger();
        $one = new RecordingConnection();
        $two = new RecordingConnection();
        $messenger->attach('ws:p1', $one);
        $messenger->attach('ws:p2', $two);
        $messenger->useAudience(static fn(string $chat): ?array => $chat === 'ws:c7' ? ['ws:p1', 'ws:p2'] : null);

        $id = (string) $messenger->startStream('ws:c7', null, 'hi');

        self::assertSame($id, $one->frames[0]['stream']);
        self::assertSame($id, $two->frames[0]['stream']);
        self::assertSame('ws:c7', $two->frames[0]['chat']);
    }

    public function testTheStreamsAreBounded(): void
    {
        $messenger = new WebsocketMessenger();
        $messenger->attach('ws:p1', new RecordingConnection());

        $first = (string) $messenger->startStream('ws:p1', null, '');
        for ($i = 0; $i < WebsocketMessenger::STREAMS_MAX; $i++) {
            $messenger->startStream('ws:p1', null, '');
        }

        self::assertFalse($messenger->appendStream('ws:p1', $first, 'x'));
    }

    public function testTheTextOfStartIsCappedAndAFinalTextOverTheLimitIsRefused(): void
    {
        $messenger = new WebsocketMessenger();
        $client = new RecordingConnection();
        $messenger->attach('ws:p1', $client);
        $long = str_repeat('я', WebsocketMessenger::TEXT_MAX + 10);

        $id = (string) $messenger->startStream('ws:p1', null, $long);
        // the answer does not fit one message: the stream ends empty (the draft would show twice) and the caller sends
        // the answer as messages, as with Slack
        self::assertFalse($messenger->stopStream('ws:p1', $id, $long));

        $start = $client->frames[0]['text'];
        $stop = $client->frames[1];
        self::assertIsString($start);
        self::assertSame(WebsocketMessenger::TEXT_MAX, mb_strlen($start));
        self::assertSame(['stream.stop', '', null], [$stop['type'], $stop['text'], $stop['message']]);
        self::assertFalse($messenger->appendStream('ws:p1', $id, 'x'), 'the stream is closed');
    }

    public function testAnEvictedStreamIsStoppedWithItsText(): void
    {
        $messenger = new WebsocketMessenger();
        $client = new RecordingConnection();
        $messenger->attach('ws:p1', $client);

        $first = (string) $messenger->startStream('ws:p1', null, 'ab');
        $messenger->appendStream('ws:p1', $first, 'cd');
        for ($i = 0; $i < WebsocketMessenger::STREAMS_MAX; $i++) {
            $messenger->startStream('ws:p1', null, '');
        }

        $stops = array_values(array_filter(
            $client->frames,
            static fn(array $frame): bool => $frame['type'] === 'stream.stop',
        ));
        self::assertCount(1, $stops);
        self::assertSame($first, $stops[0]['stream']);
        self::assertSame('abcd', $stops[0]['text']);
        self::assertIsString($stops[0]['message']);
        // the stop comes before the start of the stream that took its place
        $stopAt = array_search($stops[0], $client->frames, true);
        self::assertIsInt($stopAt);
        self::assertSame('stream.start', $client->frames[$stopAt + 1]['type']);
        self::assertNotSame($first, $client->frames[$stopAt + 1]['stream']);
    }
}
