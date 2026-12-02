<?php

/*
 * Where tasks are kept, in PostgreSQL: the tables of every queue (see TaskQueue), in their own schema. Its queues come
 * from getQueue(), or getDefaultQueue() for the one a task goes in when it isn't given one, and workers take tasks from
 * the queues they're given (see Worker). The store does what applies to tasks wherever they are: adding them to their
 * queues (several queues at once, atomically), reading them (by ID, group or data, across every queue), changing their
 * priority, extending their leases, and cancelling them.
 *
 * There's one store for each connection (and schema), from getInstance(), so every part of an application that uses
 * the same connection shares it. Get it with the connection the application's own code uses (e.g. from its services
 * factory), so the tasks it adds join the application's transactions. A worker process gets its own, on a connection
 * of its own. Create its tables first, with TaskStore::createTables() (or the SQL from getCreateTablesSql(), in the
 * application's own migrations).
 *
 * A task is removed once it's been handled, or has failed, so the store only ever holds the tasks that are still to
 * run. Keeping a record of what was done is up to the application.
 */

declare(strict_types = 1);

namespace Programster\PgsqlTaskQueue;


use Programster\PgsqlLib\PgSqlConnection;
use Programster\PgsqlTaskQueue\Collections\TaskCollection;
use Programster\PgsqlTaskQueue\Internal\Collections\TaskQueueEntry;
use Programster\PgsqlTaskQueue\Internal\Collections\TaskQueueMap;
use Programster\PgsqlTaskQueue\Internal\Collections\TaskStoreEntry;
use Programster\PgsqlTaskQueue\Internal\SystemClock;
use Programster\PgsqlTaskQueue\Internal\TaskDependencyTable;
use Programster\PgsqlTaskQueue\Internal\TaskStoreRegistry;
use Programster\PgsqlTaskQueue\Internal\TaskTable;
use Psr\Clock\ClockInterface;


final readonly class TaskStore
{
    public const DEFAULT_SCHEMA = 'task_queue';

    # The name of the queue a task goes in when it isn't given one (see getDefaultQueue()).
    public const DEFAULT_QUEUE = 'default';

    private TaskTable $m_taskTable;

    # The clock it was given (null for the system clock), so asking for it again with another clock can be refused.
    private ?ClockInterface $m_clock;

    private string $m_schema;

    # Each of its queues made so far, by its name, so getQueue() gives the same object for the same name every time.
    private TaskQueueMap $m_queues;


    /**
     * Use getInstance(), which gives the same store for the same connection and schema every time.
     * @param PgSqlConnection $connection
     * @param ClockInterface|null $clock
     * @param string $schema
     * @throws \InvalidArgumentException - if the schema isn't 1 to 63 lowercase letters, digits and underscores.
     */
    private function __construct(PgSqlConnection $connection, ?ClockInterface $clock, string $schema)
    {
        $this->m_taskTable = new TaskTable($this, $connection, $clock ?? new SystemClock(), $schema);
        $this->m_clock = $clock;
        $this->m_schema = $schema;
        $this->m_queues = new TaskQueueMap();
    }


    /**
     * Get the store for a connection and schema: the same object every time for the same connection object and schema
     * (and a separate one for each schema on it). It's kept only as long as the connection is, and it never queries
     * the database.
     *
     * @param PgSqlConnection $connection - the database the tables are in. Use the connection the application's own
     * code uses, so the tasks it adds join its transactions. A worker process needs a connection of its own (made with
     * forceNew: true), as it listens for notifications on it.
     *
     * @param ClockInterface|null $clock - where every time it records comes from, e.g. a clock the application can
     * move, for testing. Defaults to null, for the system clock. Every request for the same store must give the same
     * clock (the same object, or null each time).
     *
     * @param string $schema - the schema the tables are in, as given to createTables(). Defaults to "task_queue".
     *
     * @return TaskStore
     *
     * @throws \InvalidArgumentException - if the schema isn't 1 to 63 lowercase letters, digits and underscores, or the
     * store was already got for this connection and schema with another clock.
     */
    public static function getInstance(
        PgSqlConnection $connection,
        ?ClockInterface $clock = null,
        string $schema = self::DEFAULT_SCHEMA
    ) : TaskStore
    {
        $stores = TaskStoreRegistry::getStoresFor($connection);

        if ($stores->containsKey($schema))
        {
            $store = $stores->get($schema);
            $store->assertSameClock($clock);
        }
        else
        {
            $store = new TaskStore($connection, $clock, $schema);
            $stores->put(new TaskStoreEntry($schema, $store));
        }

        return $store;
    }


    /**
     * Get the SQL that creates the schema and the queue's tables (and their indexes), for an application to run in its
     * own migrations. Everything is created only if it doesn't exist, so it's safe to run again.
     *
     * @param string $schema - the schema to put the tables in. Defaults to "task_queue".
     *
     * @return string - several statements, separated by semicolons.
     *
     * @throws \InvalidArgumentException - if the schema isn't 1 to 63 lowercase letters, digits and underscores.
     */
    public static function getCreateTablesSql(string $schema = self::DEFAULT_SCHEMA) : string
    {
        $s = TaskTable::getSchemaSql($schema);
        $taskTableSql = TaskTable::getCreateTableSql($schema);
        $dependencyTableSql = TaskDependencyTable::getCreateTableSql($schema);
        return "CREATE SCHEMA IF NOT EXISTS {$s};\n\n{$taskTableSql}\n\n{$dependencyTableSql}";
    }


    /**
     * Create the schema and the queue's tables (getCreateTablesSql()), if they don't exist, e.g. when the application
     * starts.
     *
     * @param PgSqlConnection $connection - the database.
     *
     * @param string $schema - the schema to put the tables in. Defaults to "task_queue".
     *
     * @return void
     *
     * @throws \InvalidArgumentException - if the schema isn't 1 to 63 lowercase letters, digits and underscores.
     * @throws \Programster\PgsqlLib\Exceptions\ExceptionQueryError - if they can't be created.
     */
    public static function createTables(PgSqlConnection $connection, string $schema = self::DEFAULT_SCHEMA) : void
    {
        $connection->query(self::getCreateTablesSql($schema));
    }


    /**
     * Get one of its queues, by its name, to add tasks to (TaskQueue::addTask(), or Task::create() and enqueue()), and
     * for workers to take them from. A queue needs nothing creating first, and doesn't query the database: it's just
     * where the tasks given it go. The same name always gives the same object, so a queue can be compared with ===.
     *
     * @param string $name - the queue's name, e.g. "emails" or "videoExports": 1 to 200 letters, digits, "_", "-", "."
     * or ":", starting with a letter or digit. It's case-sensitive, so "Emails" and "emails" are two queues.
     *
     * @return TaskQueue
     *
     * @throws \InvalidArgumentException - if the name breaks that rule.
     */
    public function getQueue(string $name) : TaskQueue
    {
        if (!$this->m_queues->containsKey($name))
        {
            $this->m_queues->put(new TaskQueueEntry($name, new TaskQueue($this, $name)));
        }

        return $this->m_queues->get($name);
    }


    /**
     * Get the queue a task goes in when it's created without one (DEFAULT_QUEUE), the same as getQueue("default"). An
     * application with only one queue need never name it. One with several is responsible for giving each task its
     * queue, as one left out goes in this one, where only a worker given it takes it.
     *
     * @return TaskQueue
     */
    public function getDefaultQueue() : TaskQueue
    {
        return $this->getQueue(self::DEFAULT_QUEUE);
    }


    /**
     * Add tasks to their queues, all or none of them, in one transaction (or, if the connection is already in one, in
     * a savepoint within it, so they're only added if it's committed), whichever of this store's queues each is in, or
     * its default queue (getDefaultQueue()) for a task created without one. Each is added after the ones among them it
     * depends on, whatever order they're given in.
     *
     * A task that was in the queue before (e.g. from an ExceptionTaskFailed or an ExpiredTask) can be given back as it
     * is: it's added afresh, to the same queue, with a new ID, and its dependencies on the others given with it are
     * linked to their new copies.
     *
     * @param Task ...$tasks
     *
     * @return TaskCollection - the tasks, as added (with their IDs), in the order they were given.
     *
     * @throws \InvalidArgumentException - if a task's queue is another store's, in which case none of them are added.
     * @throws \LogicException - if a task depends on one that hasn't been queued, and isn't given with it.
     * @throws Exceptions\ExceptionTaskNotFound - if a task depends on one that's no longer in the queue, in which case
     * none of them are added.
     */
    public function enqueue(Task ...$tasks) : TaskCollection
    {
        return $this->enqueueAll(new TaskCollection(...$tasks));
    }


    /**
     * Add a collection of tasks to their queues, as one atomic operation, exactly as enqueue() does: all of them are
     * added, or (if any can't be) none are. Build the whole set of tasks, with their dependencies on each other, and
     * add it in one go, so a task is never linked to one that has already finished and been removed.
     *
     * @param TaskCollection $tasks
     *
     * @return TaskCollection - the tasks, as added (with their IDs), in the order they were given.
     *
     * @throws \InvalidArgumentException - if a task's queue is another store's, in which case none of them are added.
     * @throws \LogicException - if a task depends on one that hasn't been queued, and isn't in the collection.
     * @throws Exceptions\ExceptionTaskNotFound - if a task depends on one that's no longer in the queue.
     */
    public function enqueueAll(TaskCollection $tasks) : TaskCollection
    {
        foreach ($tasks as $task)
        {
            $queue = $this->getQueueFor($task);

            if ($queue->getStore() !== $this)
            {
                throw new \InvalidArgumentException(
                    "A {$task->getType()} task's queue, \"{$queue->getName()}\", is another"
                    . " store's (another connection's, or another schema's), so it can't be added to this one. Use one"
                    . " store for each connection: TaskStore::getInstance() with the application's connection."
                );
            }
        }

        return $this->m_taskTable->insertTasks($tasks);
    }


    /**
     * Fetch a task, as it is now.
     *
     * @param string $id - its ID, a UUID.
     *
     * @return Task
     *
     * @throws Exceptions\ExceptionTaskNotFound - if it isn't in the queue (e.g. it's been handled), or $id isn't a
     * UUID.
     */
    public function fetch(string $id) : Task
    {
        return $this->m_taskTable->fetch($id);
    }


    /**
     * Fetch the tasks still in the queue in a group, oldest first, e.g. to see whether a test run has finished (when
     * there are none left).
     *
     * @param string $group
     *
     * @return TaskCollection
     */
    public function fetchGroup(string $group) : TaskCollection
    {
        return $this->m_taskTable->fetchGroup($group);
    }


    /**
     * Fetch the tasks still in the queue of a type whose data contains the data given, oldest first, using JSONB
     * containment (as PostgreSQL's @> does): every key given must be in the task's data with the same value, and a
     * nested object or list given must be contained in the task's. E.g. to see whether an email to a subscription is
     * already waiting, before queueing another.
     *
     * @param string $type - the type of task, e.g. "send-email".
     *
     * @param array<mixed> $data - what the data must contain, e.g. ['subscriptionId' => 12]. An empty array matches
     * every task of the type.
     *
     * @return TaskCollection
     *
     * @throws \InvalidArgumentException - if $data can't be encoded as JSON.
     */
    public function fetchWithData(string $type, array $data) : TaskCollection
    {
        try
        {
            $tasks = $this->m_taskTable->fetchWithData($type, $data);
        }
        catch (\JsonException $exception)
        {
            throw new \InvalidArgumentException("The data to look for must be encodable as JSON.", 0, $exception);
        }

        return $tasks;
    }


    /**
     * Remove a task that hasn't run yet (or is running) from its queue, as if it had failed: the tasks that depend on
     * it follow their DependencyFailurePolicy.
     *
     * @param Task $task
     *
     * @return TaskCollection - the tasks removed with it, as they were in the queue.
     *
     * @throws Exceptions\ExceptionTaskNotFound - if it isn't in the queue.
     */
    public function delete(Task $task) : TaskCollection
    {
        return $this->m_taskTable->removeFailed($task);
    }


    /**
     * Change the priority of a task that no worker has taken yet (it's waiting, or blocked by its dependencies), e.g.
     * to move a member's tasks up once they've paid. Only its priority changes, atomically: it keeps its ID, data,
     * group, dependencies and created time, so among the tasks of its new priority, it keeps its place by age.
     *
     * A worker may take the task between it being fetched and this being called, in which case nothing is changed,
     * and this throws, as a running task's priority no longer means anything.
     *
     * @param Task $task - a task in the queue, as returned by enqueue() or fetched.
     *
     * @param int $priority - its new priority, which must fit in 32 bits, as in Task::create(). Higher goes first.
     *
     * @return Task - the task as it is now, with its new priority (the one given isn't changed, as a Task is readonly).
     *
     * @throws \InvalidArgumentException - if the priority doesn't fit in 32 bits.
     * @throws \LogicException - if the task hasn't been enqueued, so has no ID.
     * @throws Exceptions\ExceptionTaskAlreadyRunning - if a worker has already taken it.
     * @throws Exceptions\ExceptionTaskNotFound - if it isn't in the queue, e.g. it's been handled, or deleted.
     */
    public function reprioritise(Task $task, int $priority) : Task
    {
        return $this->m_taskTable->reprioritise($task, $priority);
    }


    /**
     * Get the queue a task goes in: its own, or this store's default queue for one created without a queue.
     * @internal - for the package's own code, which adds tasks to their queues.
     * @param Task $task
     * @return TaskQueue
     */
    public function getQueueFor(Task $task) : TaskQueue
    {
        try
        {
            $queue = $task->getQueue();
        }
        catch (\LogicException)
        {
            // It was created without a queue, and hasn't been queued.
            $queue = $this->getDefaultQueue();
        }

        return $queue;
    }


    /**
     * Check the store is asked for again with the clock it was made with (the same object, or null each time).
     * @param ClockInterface|null $clock - the clock it's asked for with now.
     * @return void
     * @throws \InvalidArgumentException - if it's another clock.
     */
    private function assertSameClock(?ClockInterface $clock) : void
    {
        if ($clock !== $this->m_clock)
        {
            $had = ($this->m_clock === null) ? "the system clock (null)" : "a " . get_class($this->m_clock);
            $now = ($clock === null) ? "the system clock (null)" : "a different " . get_class($clock);

            throw new \InvalidArgumentException(
                "The task store for this connection and the \"{$this->m_schema}\" schema was made with"
                . " {$had}, so it can't be got again with {$now}. Give TaskStore::getInstance() the same clock object"
                . " each time."
            );
        }
    }


    # Accessors
    /**
     * Get the task table the queues, tasks and workers use (with the task_dependency table, through it).
     * @internal - for TaskQueue, Task and Worker, as the tables' queries may change between releases.
     * @return TaskTable
     */
    public function getTaskTable() : TaskTable
    {
        return $this->m_taskTable;
    }
}
