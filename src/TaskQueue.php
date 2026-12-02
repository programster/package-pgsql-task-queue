<?php

/*
 * One of a store's queues, by its name: where tasks are added, and what workers take them from (see Worker). Get one
 * from TaskStore::getQueue(), or TaskStore::getDefaultQueue(), which give the same object for the same name every
 * time, so queues can be compared with ===. A queue needs nothing creating first: it's just the name its tasks have.
 *
 * Add a task to it with addTask(), or create tasks in it with Task::create() and add them together with
 * TaskStore::enqueue(), which can add tasks to several queues at once, atomically.
 */

declare(strict_types = 1);

namespace Programster\PgsqlTaskQueue;


use Programster\PgsqlTaskQueue\Collections\ExpiredTaskCollection;
use Programster\PgsqlTaskQueue\Collections\TaskCollection;
use Programster\PgsqlTaskQueue\Collections\TaskIdCollection;
use Programster\PgsqlTaskQueue\Enums\DependencyFailurePolicy;
use Programster\PgsqlTaskQueue\Internal\Names;


final readonly class TaskQueue
{
    private TaskStore $m_store;
    private string $m_name;


    /**
     * @internal - get a queue from TaskStore::getQueue(), which gives the same object for the same name every time.
     * @param TaskStore $store - the store it's one of the queues of.
     * @param string $name - its name, e.g. "emails".
     * @throws \InvalidArgumentException - if the name breaks the rule for queue names (see TaskStore::getQueue()).
     */
    public function __construct(TaskStore $store, string $name)
    {
        Names::assertValidQueueName($name);
        $this->m_store = $store;
        $this->m_name = $name;
    }


    /**
     * Create a task in this queue, and add it straight away, as Task::create() then TaskStore::enqueue() would.
     *
     * A task it depends on (in $dependsOn) must still be in the queue when it's added, or this throws, and it isn't
     * added. As a worker can take and finish one at any moment, to add a task with the tasks it depends on, create
     * them all with Task::create(), and add them together with TaskStore::enqueue(), so they can't finish first.
     *
     * @param string $type - what kind of task it is, which decides which handler runs it, e.g. "send-email".
     *
     * @param \JsonSerializable|array<mixed> $data - what its handler needs, stored as JSON (JSONB), and given back to
     * the handler as an array (so a JSON object's keys may come back in another order).
     *
     * @param int $priority - tasks with a higher priority are claimed first, then the oldest. Defaults to 0.
     *
     * @param string|null $group - a name for a group of tasks (e.g. a UUID for a test run), to fetch them together
     * (TaskStore::fetchGroup()). Defaults to null, for none.
     *
     * @param int $notBefore - the earliest it may run, as a Unix timestamp (UTC, in seconds), e.g. time() + 600.
     * Defaults to 0, for straight away.
     *
     * @param int $leaseSeconds - how long a worker has to finish it (or extend its lease) before it's treated as
     * failed, as its worker must have stopped. From 1 to 86400 (a day). Defaults to 300.
     *
     * @param DependencyFailurePolicy $onDependencyFailure - what happens to it if a task it depends on fails.
     * Defaults to REMOVE: it's removed too.
     *
     * @param TaskCollection|TaskIdCollection $dependsOn - the tasks already in the queue that must finish before it
     * runs, or their IDs. Defaults to none.
     *
     * @return Task - the task, as added, with its ID.
     *
     * @throws \InvalidArgumentException - if the type breaks its rule (see Task::create()), the group is empty or too
     * long, the priority doesn't fit in 32 bits, $notBefore is negative, the lease is out of range, or the data can't
     * be encoded as a JSON object or list.
     *
     * @throws \LogicException - if it depends on a task that hasn't been queued (add them together with
     * TaskStore::enqueue() instead).
     *
     * @throws Exceptions\ExceptionTaskNotFound - if it depends on a task that's no longer in the queue, e.g. as it has
     * already finished.
     */
    public function addTask(
        string $type,
        \JsonSerializable|array $data,
        int $priority = 0,
        ?string $group = null,
        int $notBefore = 0,
        int $leaseSeconds = 300,
        DependencyFailurePolicy $onDependencyFailure = DependencyFailurePolicy::REMOVE,
        TaskCollection|TaskIdCollection $dependsOn = new TaskCollection()
    ) : Task
    {
        $task = Task::create(
            $type,
            $data,
            $this,
            $priority,
            $group,
            $notBefore,
            $leaseSeconds,
            $onDependencyFailure,
            $dependsOn
        );

        return $this->m_store->enqueue($task)->first();
    }


    /**
     * Remove every task in this queue whose lease has run out, as its worker must have stopped partway through it (e.g.
     * it was killed), each with the tasks that depended on it and couldn't continue without it, whichever queues
     * they're in. Those that could continue are left to run. A worker does this for its own queues before taking each
     * task (see Worker::runNext()), so this is only needed for a queue no worker is running.
     *
     * @return ExpiredTaskCollection - the tasks removed, each with the dependents removed with it, for the application
     * to log, or enqueue again (TaskStore::enqueue()). None, if there were none.
     */
    public function removeAllExpired() : ExpiredTaskCollection
    {
        return $this->m_store->getTaskTable()->removeAllExpired([$this->m_name]);
    }


    # Accessors
    public function getName() : string { return $this->m_name; }
    public function getStore() : TaskStore { return $this->m_store; }
}
