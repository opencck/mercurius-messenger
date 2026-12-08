<?php

declare(strict_types=1);

namespace Mercurius\Messenger;

/**
 * The markup a channel renders. The caller writes Markdown; the channel converts it into its own dialect, and a
 * caller that builds markup by hand (a table, a code block) picks the form by this value.
 *
 * spec: brief/channels.md#возможности-мессенджера — the dialect of markup is a capability of the channel
 */
enum Formatting: string
{
    case TelegramHtml = 'telegram-html';
    case SlackMrkdwn = 'slack-mrkdwn';
    case Markdown = 'markdown';
    case Plain = 'plain';
}
