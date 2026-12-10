<?php

declare(strict_types=1);

namespace Mercurius\Messenger\Websocket;

use JsonException;

/**
 * Numbers the events of each chat and keeps the latest of them in memory, so a client that reconnects can be sent
 * what it missed. The numbers grow per chat from 1 and live in the process, so a restart resets them: the epoch
 * (random per process) lets the client notice that and ask for a snapshot instead of a replay. The ring is bounded
 * three ways: events per chat, bytes per chat and bytes in all chats; the size of an event is the length of its
 * JSON. When a bound is hit the oldest events go first, and a client whose position is older than what is left
 * gets `null` — it must load a snapshot.
 *
 * spec: brief/client-app.md#досылка-и-квитанции
 * ref: references/hermes-agent/tui_gateway/event_replay.py@e96221f:L26-L36 — the same three bounds (512 events,
 * 4 MiB per chat, 64 MiB in all) and a per-process epoch; ours is keyed by chat, and the total bound evicts from
 * the chat that holds the oldest event, not from the least recently used session.
 */
final class EventRing
{
    /** @var array<array-key, array<int, array{event: array<string, mixed>, bytes: int, tick: int}>> */
    private array $chats = [];
    /** @var array<array-key, int> */
    private array $last = [];
    /** @var array<array-key, int> */
    private array $chatSize = [];
    private int $total = 0;
    private int $tick = 0;
    private readonly string $epoch;

    public function __construct(
        private readonly int $perChat = 512,
        private readonly int $chatBytes = 4194304,
        private readonly int $totalBytes = 67108864,
        ?string $epoch = null,
    ) {
        $this->epoch = $epoch ?? bin2hex(random_bytes(8));
    }

    public function epoch(): string
    {
        return $this->epoch;
    }

    /**
     * Gives the event the next number of the chat and stores it.
     *
     * @param array<string, mixed> $event
     * @return array<string, mixed> the event with `chat` and `seq`
     */
    public function push(string $chatId, array $event): array
    {
        $seq = ($this->last[$chatId] ?? 0) + 1;
        $this->last[$chatId] = $seq;
        $event['chat'] = $chatId;
        $event['seq'] = $seq;

        try {
            $bytes = strlen(json_encode($event, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
        } catch (JsonException) {
            $bytes = 0;
        }
        $this->chats[$chatId][$seq] = ['event' => $event, 'bytes' => $bytes, 'tick' => $this->tick++];
        $this->chatSize[$chatId] = ($this->chatSize[$chatId] ?? 0) + $bytes;
        $this->total += $bytes;

        while (count($this->chats[$chatId]) > $this->perChat || $this->chatSize[$chatId] > $this->chatBytes) {
            $this->evictOldest($chatId);
        }
        while ($this->total > $this->totalBytes) {
            $this->evictOldest($this->chatWithOldestEvent());
        }
        return $event;
    }

    /**
     * The events after `$seq`, oldest first; `null` when the client must load a snapshot: another epoch, a position
     * ahead of the chat, or events already dropped from the ring.
     *
     * @return list<array<string, mixed>>|null
     */
    public function since(string $chatId, int $seq, string $epoch): ?array
    {
        if ($epoch !== $this->epoch) {
            return null;
        }
        $last = $this->last[$chatId] ?? 0;
        if ($seq > $last || $seq < 0) {
            return null;
        }
        if ($seq === $last) {
            return [];
        }
        $held = $this->chats[$chatId] ?? [];
        // The held numbers are contiguous up to `$last`, so the first missed event must still be there.
        if (!isset($held[$seq + 1])) {
            return null;
        }
        $events = [];
        for ($n = $seq + 1; $n <= $last; $n++) {
            $events[] = $held[$n]['event'];
        }
        return $events;
    }

    public function last(string $chatId): int
    {
        return $this->last[$chatId] ?? 0;
    }

    private function evictOldest(string|int $chatId): void
    {
        $seq = array_key_first($this->chats[$chatId]);
        if ($seq === null) {
            return;
        }
        $bytes = $this->chats[$chatId][$seq]['bytes'];
        unset($this->chats[$chatId][$seq]);
        $this->chatSize[$chatId] -= $bytes;
        $this->total -= $bytes;
    }

    /** Numeric chat ids are integer array keys, hence the union. */
    private function chatWithOldestEvent(): string|int
    {
        $oldest = null;
        $winner = '';
        foreach ($this->chats as $chatId => $held) {
            if ($held === []) {
                continue;
            }
            $tick = $held[array_key_first($held)]['tick'];
            if ($oldest === null || $tick < $oldest) {
                $oldest = $tick;
                $winner = $chatId;
            }
        }
        return $winner;
    }
}
