<?php

declare(strict_types=1);

namespace Mercurius\Messenger;

/**
 * What a channel can do. Callers fall back to plain behaviour when a capability is missing
 * (no edit: send a new message instead; no buttons: a numbered list). Every field past the first three has a
 * default, so a channel that names only those keeps working.
 *
 * spec: brief/channels.md#возможности-мессенджера — the fields and what a caller does without each
 * ref: references/hermes-agent/gateway/platforms/base.py@e96221fa:L1780-L1810 (BasePlatformAdapter flags) — a
 *      capability is a declared flag of the adapter and the caller falls back without it; here it is one value
 *      object per channel rather than class attributes
 */
final readonly class Capabilities
{
    /**
     * @param int $maxMessageLength limit of one message in the channel's own units (Telegram: UTF-16 code units)
     * @param int $maxButtonDataBytes how long the data of one button may be, in bytes
     * @param float $minSendInterval seconds between two messages into one chat the channel keeps itself
     * @param bool $typingCarriesText the typing indicator shows a line of text (a status), not only a sign
     * @param bool $threads a reply can go into a thread under a message
     * @param bool $topics a group has named topics, each its own conversation
     */
    public function __construct(
        public bool $canEdit,
        public int $maxMessageLength,
        public bool $supportsButtons,
        public bool $canDelete = true,
        public Formatting $formatting = Formatting::Markdown,
        public int $maxButtons = 100,
        public int $maxButtonsPerRow = 8,
        public int $maxButtonTextLength = 64,
        public int $maxButtonDataBytes = 64,
        public float $minSendInterval = 0.0,
        public bool $typingCarriesText = false,
        public bool $threads = false,
        public bool $topics = false,
        public int $uploadLimitBytes = 50_000_000,
        public int $downloadLimitBytes = 20_000_000,
    ) {
    }
}
