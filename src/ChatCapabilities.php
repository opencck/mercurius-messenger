<?php

declare(strict_types=1);

namespace Mercurius\Messenger;

/**
 * A channel over several messengers that answers what the channel of a given chat can do, not the default one.
 *
 * spec: brief/channels.md#возможности-мессенджера
 */
interface ChatCapabilities extends Messenger
{
    public function capabilitiesOf(string $chatId): Capabilities;
}
