<?php

declare(strict_types=1);

namespace Mercurius\Messenger;

/**
 * The state of a step of a run shown in a stream (a tool call): Slack shows it as a task of the stream.
 *
 * spec: brief/channels.md#slack-ответ-статус-и-стрим
 */
enum StepState: string
{
    case Running = 'running';
    case Done = 'done';
    case Failed = 'failed';
}
