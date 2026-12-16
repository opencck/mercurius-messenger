<?php

declare(strict_types=1);

namespace Mercurius\Messenger;

/**
 * An optional ability beside AnswerStreamMessenger: the step of a stream with what it is (StepInfo). A messenger
 * without it gets the title alone, as before.
 *
 * spec: brief/client-app.md#подробности-шага
 */
interface StepDetailMessenger
{
    public function streamStepInfo(string $chatId, string $streamId, string $stepId, string $title, StepState $state, StepInfo $info): bool;
}
