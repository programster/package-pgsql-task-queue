<?php

/*
 * A task: a piece of work of a type (which decides which handler runs it), with its data, in a queue. It's the same
 * class before it's queued (made with create(), or TaskQueue::addTask()) and once it's in the queue (returned by
 * TaskStore::enqueue() or fetched), when it also has an ID (a UUID v7), a status and a created time.
 *
 * It holds its queue (getQueue()), and so the store the queue is in, so dumping or serialising a task includes them.
 * Its queue's name is getQueue()->getName(). A task created without a queue goes in the default queue of the store it's
 * enqueued in (TaskStore::getDefaultQueue()).
 *
 * A task can depend on others, which must all have finished before it runs. When one fails, the task follows its
 * DependencyFailurePolicy. As a task can only be given dependencies that already exist when it's made, a cycle of
 * dependencies can't be built.
 */

declare(strict_types = 1);

namespace Programster\PgsqlTaskQueue;


use Programster\PgsqlTaskQueue\Collections\TaskCollection;
use Programster\PgsqlTaskQueue\Collections\TaskIdCollection;
use Programster\PgsqlTaskQueue\Enums\DependencyFailurePolicy;
use Programster\PgsqlTaskQueue\Enums\TaskStatus;
use Programster\PgsqlTaskQueue\Internal\Enums\ClaimedTaskAction;
use Programster\PgsqlTaskQueue\Internal\Names;
use Programster\PgsqlTaskQueue\Internal\Priorities;
use Programster\PgsqlTaskQueue\Internal\TaskTable;


final readonly class Task
{
    // A day. A task that takes longer should extend its lease as it goes (extendLease()).
    private const MAX_LEASE_SECONDS = 86400;


    private ?string $m_id;
    private string $m_type;

    /** @var array<mixed> */
    private array $m_data;

    # Null for a task created without one, until it's enqueued, when it's in its store's default queue.
    private ?TaskQueue $m_queue;

    private int $m_priority;
    private ?string $m_group;
    # The earliest it may run, as a Unix timestamp, or 0 for straight away.
    private int $m_availableAt;
    private int $m_leaseSeconds;
    private DependencyFailurePolicy $m_onDependencyFailure;
    private TaskCollection $m_dependsOn;

    private TaskIdCollection $m_dependsOnIds;

    private ?TaskStatus $m_status;
    private ?int $m_createdAt;

    # The token of the claim a worker holds on it, only in the copy the worker gives its handler, so only the running
    # task itself can be released, or have its lease extended. Null in every other copy (e.g. one fetched).
    private ?string $m_claimToken;


    /**
     * @param string|null $id
     * @param string $type
     * @param array<mixed> $data
     * @param TaskQueue|null $queue
     * @param int $priority
     * @param string|null $group
     * @param int $availableAt - a Unix timestamp, or 0 for straight away.
     * @param int $leaseSeconds
     * @param DependencyFailurePolicy $onDependencyFailure
     * @param TaskCollection $dependsOn - the tasks it depends on that weren't queued when it was made.
     * @param TaskIdCollection $dependsOnIds - the IDs of the queued tasks it depends on.
     * @param TaskStatus|null $status
     * @param int|null $createdAt - a Unix timestamp.
     * @param string|null $claimToken - the claim's token, only for the copy given to the task's handler.
     */
    private function __construct(
        ?string $id,
        string $type,
        array $data,
        ?TaskQueue $queue,
        int $priority,
        ?string $group,
        int $availableAt,
        int $leaseSeconds,
        DependencyFailurePolicy $onDependencyFailure,
        TaskCollection $dependsOn,
        TaskIdCollection $dependsOnIds,
        ?TaskStatus $status,
        ?int $createdAt,
        ?string $claimToken
    )
    {
        $this->m_id = $id;
        $this->m_type = $type;
        $this->m_data = $data;
        $this->m_queue = $queue;
        $this->m_priority = $priority;
        $this->m_group = $group;
        $this->m_availableAt = $availableAt;
        $this->m_leaseSeconds = $leaseSeconds;
        $this->m_onDependencyFailure = $onDependencyFailure;
        $this->m_dependsOn = $dependsOn;
        $this->m_dependsOnIds = $dependsOnIds;
        $this->m_status = $status;
        $this->m_createdAt = $createdAt;
        $this->m_claimToken = $claimToken;
    }


    /**
     * Create a task, to add to its queue with TaskStore::enqueue(), e.g. to add several together, atomically, so those
     * that depend on others are added with them (or use TaskQueue::addTask() to create one and add it at once).
     *
     * @param string $type - what kind of task it is, which decides which handler runs it, e.g. "send-email" or
     * "sendEmail": 1 to 200 letters, digits, "_", "-", "." or ":", starting with a letter or digit. It's
     * case-sensitive.
     *
     * @param \JsonSerializable|array<mixed> $data - what its handler needs, stored as JSON (JSONB), and given back to
     * the handler as an array (so a JSON object's keys may come back in another order).
     *
     * @param TaskQueue|null $queue - the queue to put it in (TaskStore::getQueue()), as each worker takes tasks from
     * the queues it's given. Defaults to null, for the default queue of the store it's enqueued in
     * (TaskStore::getDefaultQueue()): an application with several queues is responsible for giving each task its
     * own.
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
     * @param TaskCollection|TaskIdCollection $dependsOn - the tasks that must finish before it runs, which must still
     * be in the queue when it's enqueued: the tasks themselves (already in the queue, or enqueued in the same call), or
     * the IDs of tasks already in the queue. One given more than once counts once. Defaults to none. (It's a
     * collection, rather than a variadic, so the other arguments can be given by name.)
     *
     * @return Task
     *
     * @throws \InvalidArgumentException - if the type breaks its rule, the group is empty or too long, the priority
     * doesn't fit in 32 bits, $notBefore is negative, the lease is out of range, or the data can't be encoded as a
     * JSON object or list.
     */
    public static function create(
        string $type,
        \JsonSerializable|array $data,
        ?TaskQueue $queue = null,
        int $priority = 0,
        ?string $group = null,
        int $notBefore = 0,
        int $leaseSeconds = 300,
        DependencyFailurePolicy $onDependencyFailure = DependencyFailurePolicy::REMOVE,
        TaskCollection|TaskIdCollection $dependsOn = new TaskCollection()
    ) : Task
    {
        Names::assertValidType($type);

        if ($group !== null)
        {
            Names::assertValidGroup($group);
        }

        Priorities::assertValid($priority);

        if ($notBefore < 0)
        {
            $message = "A task's notBefore must be a Unix timestamp, or 0 for straight away, not {$notBefore}.";
            throw new \InvalidArgumentException($message);
        }

        if ($leaseSeconds < 1 || $leaseSeconds > self::MAX_LEASE_SECONDS)
        {
            $max = self::MAX_LEASE_SECONDS;
            $message = "A task's lease must be from 1 to {$max} seconds, not {$leaseSeconds}.";
            throw new \InvalidArgumentException($message);
        }

        $newDependencies = [];
        $queuedDependencyIds = [];

        if ($dependsOn instanceof TaskIdCollection)
        {
            foreach ($dependsOn as $dependencyId)
            {
                $queuedDependencyIds[$dependencyId] = $dependencyId;
            }
        }
        else
        {
            foreach ($dependsOn as $dependency)
            {
                if ($dependency->isQueued())
                {
                    $queuedDependencyIds[$dependency->getId()] = $dependency->getId();
                }
                else
                {
                    $newDependencies[spl_object_id($dependency)] = $dependency;
                }
            }
        }

        return new Task(
            null,
            $type,
            self::normaliseData($data),
            $queue,
            $priority,
            $group,
            $notBefore,
            $leaseSeconds,
            $onDependencyFailure,
            new TaskCollection(...array_values($newDependencies)),
            new TaskIdCollection(...array_values($queuedDependencyIds)),
            null,
            null,
            null
        );
    }


    /**
     * Create one from its row in the task table.
     *
     * @internal - only the package's own code reads the table, as its columns may change between releases.
     *
     * @param array<array-key, string|null> $row - the row, with its status worked out, as TaskTable selects it.
     *
     * @param TaskQueue $queue - its queue, from its store, by the row's queue name.
     *
     * @param list<string> $dependsOnIds - the IDs of the tasks it depends on that are still in the queue.
     *
     * @param string|null $claimToken - the token of the claim just made on it, only for the copy a worker gives its
     * handler. Null for every other copy.
     *
     * @return Task
     *
     * @throws \UnexpectedValueException - if its data isn't a JSON object or list.
     */
    public static function createFromRow(
        array $row,
        TaskQueue $queue,
        array $dependsOnIds,
        ?string $claimToken
    ) : Task
    {
        $data = json_decode((string)$row['data'], true, 512, JSON_THROW_ON_ERROR);

        if (!is_array($data))
        {
            throw new \UnexpectedValueException("Task {$row['id']}'s data isn't a JSON object or list.");
        }

        return new Task(
            (string)$row['id'],
            (string)$row['type'],
            $data,
            $queue,
            (int)$row['priority'],
            $row['group_name'],
            (int)$row['available_at'],
            (int)$row['lease_seconds'],
            DependencyFailurePolicy::from((string)$row['on_dependency_failure']),
            new TaskCollection(),
            new TaskIdCollection(...$dependsOnIds),
            TaskStatus::from((string)$row['status']),
            (int)$row['created_at'],
            $claimToken
        );
    }


    /**
     * Find out whether it's in the queue (or was, when it was fetched), so it has an ID, a status and a created time.
     * @return bool
     */
    public function isQueued() : bool
    {
        return ($this->m_id !== null);
    }


    /**
     * Get its ID in the queue, a UUID (version 7, so the IDs of tasks added later sort after earlier ones, to the
     * millisecond).
     *
     * @return string
     *
     * @throws \LogicException - if it hasn't been queued (isQueued()).
     */
    public function getId() : string
    {
        if ($this->m_id === null)
        {
            throw new \LogicException("A {$this->m_type} task has no ID until it's been enqueued.");
        }

        return $this->m_id;
    }


    /**
     * Get its queue, and through it the queue's name (getQueue()->getName()) and store.
     *
     * @return TaskQueue
     *
     * @throws \LogicException - if it was created without one, and hasn't been queued yet: it goes in the default
     * queue of the store it's enqueued in.
     */
    public function getQueue() : TaskQueue
    {
        if ($this->m_queue === null)
        {
            $message = "A {$this->m_type} task created without a queue has none until it's enqueued, when it goes in"
                . " its store's default queue.";

            throw new \LogicException($message);
        }

        return $this->m_queue;
    }


    /**
     * Get where it is in the queue, as it was when it was fetched.
     * @return TaskStatus
     * @throws \LogicException - if it hasn't been queued (isQueued()).
     */
    public function getStatus() : TaskStatus
    {
        if ($this->m_status === null)
        {
            throw new \LogicException("A {$this->m_type} task has no status until it's been enqueued.");
        }

        return $this->m_status;
    }


    /**
     * Get when it was added to the queue, by its store's clock.
     * @return int - a Unix timestamp (UTC, in seconds).
     * @throws \LogicException - if it hasn't been queued (isQueued()).
     */
    public function getCreatedAt() : int
    {
        if ($this->m_createdAt === null)
        {
            throw new \LogicException("A {$this->m_type} task has no created time until it's been enqueued.");
        }

        return $this->m_createdAt;
    }


    /**
     * Hand the running task back to the queue unchanged, from its handler, e.g. when the worker is told to stop, or
     * something the task needs isn't ready yet. It keeps its ID, its place among the tasks of its priority, its
     * priority, data, group and dependencies, and the tasks that depend on it go on waiting for it. Its lease ends, and
     * it can be taken again (by any worker) once the delay is up, by the store's clock. The handler can then simply
     * return: the worker sees it no longer holds the task, so doesn't remove it as finished.
     *
     * Only the task a worker gives its handler can be released, until it's released or its lease runs out: not a copy
     * of it, such as one fetched from the store.
     *
     * @param int $delaySeconds - how long until it can be taken again, from 0 (straight away) to 31536000 (a year).
     * Defaults to 0.
     *
     * @return void
     *
     * @throws Exceptions\ExceptionClaimNotHeld - if this isn't the task its worker gave its handler, or it has already
     * been released.
     *
     * @throws Exceptions\ExceptionLeaseExpired - if its lease has run out (it's still in the queue, until a worker
     * removes it as expired).
     *
     * @throws Exceptions\ExceptionTaskNotFound - if it's no longer in the queue, e.g. it was deleted.
     *
     * @throws \InvalidArgumentException - if the delay is negative, or over a year.
     */
    public function release(int $delaySeconds = 0) : void
    {
        if ($this->m_queue === null)
        {
            throw TaskTable::createClaimNotHeld($this, ClaimedTaskAction::RELEASE);
        }

        $this->m_queue->getStore()->getTaskTable()->release($this, $this->m_claimToken, $delaySeconds);
    }


    /**
     * Extend the running task's lease, from its handler, to the given number of seconds from now, so a task that takes
     * a long time isn't treated as failed (as if its worker had stopped). Only the task a worker gives its handler can
     * have its lease extended, until it's released or its lease runs out: not a copy of it, such as one fetched from
     * the store.
     *
     * @param int $seconds - from 1 to 86400 (a day).
     *
     * @return void
     *
     * @throws Exceptions\ExceptionClaimNotHeld - if this isn't the task its worker gave its handler, or it has been
     * released.
     *
     * @throws Exceptions\ExceptionLeaseExpired - if its lease has already run out (it's still in the queue, until a
     * worker removes it as expired).
     *
     * @throws Exceptions\ExceptionTaskNotFound - if it's no longer in the queue, e.g. it was deleted.
     *
     * @throws \InvalidArgumentException - if the seconds are out of range.
     */
    public function extendLease(int $seconds) : void
    {
        if ($this->m_queue === null)
        {
            throw TaskTable::createClaimNotHeld($this, ClaimedTaskAction::EXTEND_LEASE);
        }

        $this->m_queue->getStore()->getTaskTable()->extendLease($this, $this->m_claimToken, $seconds);
    }


    /**
     * Get the data as it'll be stored and given back: decoded from its JSON.
     * @param \JsonSerializable|array<mixed> $data
     * @return array<mixed>
     * @throws \InvalidArgumentException - if it can't be encoded as a JSON object or list.
     */
    private static function normaliseData(\JsonSerializable|array $data) : array
    {
        try
        {
            $decoded = json_decode(json_encode($data, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
        }
        catch (\JsonException $exception)
        {
            throw new \InvalidArgumentException("A task's data must be encodable as JSON.", 0, $exception);
        }

        if (!is_array($decoded))
        {
            throw new \InvalidArgumentException("A task's data must be a JSON object or list, not a single value.");
        }

        return $decoded;
    }


    # Accessors
    public function getType() : string { return $this->m_type; }
    /** @return array<mixed> */
    public function getData() : array { return $this->m_data; }
    public function getPriority() : int { return $this->m_priority; }
    public function getGroup() : ?string { return $this->m_group; }
    public function getAvailableAt() : int { return $this->m_availableAt; }
    public function getLeaseSeconds() : int { return $this->m_leaseSeconds; }
    public function getOnDependencyFailure() : DependencyFailurePolicy { return $this->m_onDependencyFailure; }
    public function getDependsOn() : TaskCollection { return $this->m_dependsOn; }
    public function getDependsOnIds() : TaskIdCollection { return $this->m_dependsOnIds; }
}
