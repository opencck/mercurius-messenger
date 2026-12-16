<?php

declare(strict_types=1);

namespace Mercurius\Messenger;

/**
 * What a step of a run is, for a messenger that shows more than a title: the tool, its kind, what it worked on, how it
 * ended in numbers. Never the content it read or wrote: an event goes to everybody who reads the chat.
 *
 * spec: brief/client-app.md#подробности-шага
 */
final class StepInfo
{
    public function __construct(
        public readonly string $tool,
        /** read, search, edit, command, send, delegate, other */
        public readonly string $kind,
        /** the path, the command, the query; '' in a chat others read */
        public readonly string $target = '',
        /** the outcome in numbers: `+12 −3` */
        public readonly string $note = '',
        /** why it failed, one line; '' in a chat others read */
        public readonly string $reason = '',
        /** what similar steps are counted under in one line: the kind or the server of an MCP */
        public readonly string $group = '',
        /** it may go into one line with the steps beside it */
        public readonly bool $fold = false,
        /** a person allowed it: by the card or by a saved grant */
        public readonly bool $approved = false,
        /** the number its details are asked by; null — there are none */
        public readonly ?int $detail = null,
    ) {
    }

    /** The same step for a chat others read: no path, no command, no text of an error. */
    public function forEveryone(): self
    {
        return new self($this->tool, $this->kind, '', $this->note, '', $this->group, $this->fold, $this->approved, $this->detail);
    }

    public function withDetail(int $number): self
    {
        return new self($this->tool, $this->kind, $this->target, $this->note, $this->reason, $this->group, $this->fold, $this->approved, $number);
    }

    /** @return array<string, string|bool|int|null> the fields of an event and of a page of the history */
    public function toArray(): array
    {
        return [
            'tool' => $this->tool, 'kind' => $this->kind, 'target' => $this->target, 'note' => $this->note, 'reason' => $this->reason,
            'group' => $this->group, 'fold' => $this->fold, 'approved' => $this->approved, 'detail' => $this->detail,
        ];
    }
}
