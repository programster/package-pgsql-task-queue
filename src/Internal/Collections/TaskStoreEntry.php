<?php

/*
 * One of a connection's stores, by its schema, in a TaskStoreMap.
 *
 * @internal - for TaskStore.
 */

declare(strict_types = 1);

namespace Programster\PgsqlTaskQueue\Internal\Collections;


use Programster\Collections\AbstractEntry;
use Programster\PgsqlTaskQueue\TaskStore;


/**
 * @extends AbstractEntry<TaskStore>
 */
final readonly class TaskStoreEntry extends AbstractEntry
{
    public function __construct(int|string $schema, TaskStore $store)
    {
        parent::__construct($schema, $store);
    }
}
