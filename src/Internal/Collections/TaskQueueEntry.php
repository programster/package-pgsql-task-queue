<?php

/*
 * One of a store's queues, by its name, in its TaskQueueMap.
 *
 * @internal - for TaskStore.
 */

declare(strict_types = 1);

namespace Programster\PgsqlTaskQueue\Internal\Collections;


use Programster\Collections\AbstractEntry;
use Programster\PgsqlTaskQueue\TaskQueue;


/**
 * @extends AbstractEntry<TaskQueue>
 */
final readonly class TaskQueueEntry extends AbstractEntry
{
    public function __construct(int|string $name, TaskQueue $queue)
    {
        parent::__construct($name, $queue);
    }
}
