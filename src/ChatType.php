<?php

declare(strict_types=1);

namespace Mercurius\Messenger;

/**
 * Where a message was written: a conversation of one person with the bot, a group of people, or a channel the bot
 * posts to. Every messenger maps its own chat types onto these three.
 *
 * spec: brief/channels.md#место-и-вид-чата
 */
enum ChatType: string
{
    case Private = 'private';
    case Group = 'group';
    case Messenger = 'channel';
}
