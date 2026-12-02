<?php

/*
 * A store's queues, by their names, so it gives the same queue object for the same name every time. It's changed as
 * each queue is first asked for, so it isn't readonly, and only TaskStore holds one, which it never hands out.
 *
 * @internal - for TaskStore.
 */

declare(strict_types = 1);

namespace Programster\PgsqlTaskQueue\Internal\Collections;


use Programster\Collections\AbstractMap;
use Programster\PgsqlTaskQueue\TaskQueue;


/**
 * @extends AbstractMap<TaskQueue, TaskQueueEntry>
 */
final class TaskQueueMap extends AbstractMap
{
    public function __construct(TaskQueueEntry ...$entries)
    {
        parent::__construct(...$entries);
    }
}
