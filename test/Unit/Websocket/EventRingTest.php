<?php

declare(strict_types=1);

namespace Mercurius\Messenger\Test\Unit\Websocket;

use Mercurius\Messenger\Websocket\EventRing;
use PHPUnit\Framework\TestCase;

final class EventRingTest extends TestCase
{
    /**
     * @param list<array<string, mixed>>|null $events
     * @return list<mixed>|null
     */
    private function seqs(?array $events): ?array
    {
        return $events === null ? null : array_column($events, 'seq');
    }

    public function testSequenceGrowsPerChat(): void
    {
        $ring = new EventRing(epoch: 'e1');
        self::assertSame(1, $ring->push('a', ['type' => 'x'])['seq']);
        $second = $ring->push('a', ['type' => 'x']);
        self::assertSame(2, $second['seq']);
        self::assertSame('a', $second['chat']);
        self::assertSame(1, $ring->push('b', ['type' => 'x'])['seq']);
        self::assertSame(2, $ring->last('a'));
        self::assertSame(0, $ring->last('none'));
        self::assertSame('e1', $ring->epoch());
    }

    public function testRandomEpochDiffersBetweenRings(): void
    {
        self::assertNotSame((new EventRing())->epoch(), (new EventRing())->epoch());
    }

    public function testSinceReturnsMissedInOrder(): void
    {
        $ring = new EventRing(epoch: 'e1');
        for ($i = 0; $i < 5; $i++) {
            $ring->push('a', ['n' => $i]);
        }
        self::assertSame([3, 4, 5], $this->seqs($ring->since('a', 2, 'e1')));
        self::assertSame([], $ring->since('a', 5, 'e1'));
    }

    public function testOtherEpochNeedsSnapshot(): void
    {
        $ring = new EventRing(epoch: 'e1');
        $ring->push('a', ['n' => 1]);
        self::assertNull($ring->since('a', 1, 'other'));
    }

    public function testOverflowNeedsSnapshot(): void
    {
        $ring = new EventRing(perChat: 3, epoch: 'e1');
        for ($i = 0; $i < 5; $i++) {
            $ring->push('a', ['n' => $i]);
        }
        self::assertNull($ring->since('a', 1, 'e1'));
        self::assertSame([3, 4, 5], $this->seqs($ring->since('a', 2, 'e1')));
    }

    public function testBytesBoundEvictsOldest(): void
    {
        $size = strlen((string) json_encode(['p' => str_repeat('x', 30), 'chat' => 'a', 'seq' => 1]));
        $ring = new EventRing(chatBytes: $size * 2 + 1, epoch: 'e1');
        for ($i = 0; $i < 3; $i++) {
            $ring->push('a', ['p' => str_repeat('x', 30)]);
        }
        self::assertNull($ring->since('a', 0, 'e1'));
        self::assertSame([3], $this->seqs($ring->since('a', 2, 'e1')));
        self::assertSame([2, 3], $this->seqs($ring->since('a', 1, 'e1')));
    }

    public function testTotalBytesBoundAcrossChats(): void
    {
        $size = strlen((string) json_encode(['p' => str_repeat('x', 30), 'chat' => 'a', 'seq' => 1]));
        $ring = new EventRing(totalBytes: $size * 2 + 1, epoch: 'e1');
        $ring->push('a', ['p' => str_repeat('x', 30)]); // oldest
        $ring->push('b', ['p' => str_repeat('x', 30)]);
        $ring->push('a', ['p' => str_repeat('x', 30)]); // evicts a#1
        self::assertNull($ring->since('a', 0, 'e1'));
        self::assertSame([2], $this->seqs($ring->since('a', 1, 'e1')));
        self::assertSame([1], $this->seqs($ring->since('b', 0, 'e1')));
    }

    public function testSeqAheadOfLastNeedsSnapshot(): void
    {
        $ring = new EventRing(epoch: 'e1');
        for ($i = 0; $i < 5; $i++) {
            $ring->push('a', ['n' => $i]);
        }
        self::assertNull($ring->since('a', 99, 'e1'));
    }

    public function testUnknownChatWithZeroSeqIsEmpty(): void
    {
        self::assertSame([], (new EventRing(epoch: 'e1'))->since('a', 0, 'e1'));
    }
}
