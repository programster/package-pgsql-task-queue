<?php

/*
 * A readonly collection of queues, e.g. those a worker takes tasks from (see Worker).
 */

declare(strict_types = 1);

namespace Programster\PgsqlTaskQueue\Collections;


use Programster\Collections\AbstractReadonlyCollection;
use Programster\PgsqlTaskQueue\TaskQueue;


/**
 * @extends AbstractReadonlyCollection<TaskQueue>
 */
final readonly class TaskQueueCollection extends AbstractReadonlyCollection
{
    public function __construct(TaskQueue ...$queues)
    {
        parent::__construct(...$queues);
    }
}
