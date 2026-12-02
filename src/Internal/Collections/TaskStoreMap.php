<?php

/*
 * A connection's stores, by their schemas, so TaskStore::getInstance() gives the same store for the same connection
 * and schema every time. It's changed as each store is first asked for, so it isn't readonly, and only TaskStore holds
 * them, which it never hands out.
 *
 * @internal - for TaskStore.
 */

declare(strict_types = 1);

namespace Programster\PgsqlTaskQueue\Internal\Collections;


use Programster\Collections\AbstractMap;
use Programster\PgsqlTaskQueue\TaskStore;


/**
 * @extends AbstractMap<TaskStore, TaskStoreEntry>
 */
final class TaskStoreMap extends AbstractMap
{
    public function __construct(TaskStoreEntry ...$entries)
    {
        parent::__construct(...$entries);
    }
}
