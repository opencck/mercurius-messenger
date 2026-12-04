<?php

declare(strict_types=1);

namespace Mercurius\Messenger;

/**
 * The state of the agent in a conversation, for a messenger that shows it apart from the typing sign (the status of
 * a Slack agent session).
 *
 * spec: brief/channels.md#поток-ответа-и-рендер
 */
enum SessionStatus: string
{
    case Working = 'working';
    case Idle = 'idle';
}
