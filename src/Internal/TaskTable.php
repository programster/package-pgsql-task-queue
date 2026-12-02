<?php

/*
 * Every query the queue and its workers run against the task table, in one place, with those against the
 * task_dependency table in TaskDependencyTable, which it makes, and which runs inside its transactions. Each change
 * that has knock-on effects (a task finishing releases or removes the tasks that depend on it) happens in one
 * transaction, so another worker never sees it half done.
 *
 * Times always come from the clock it's given, never from the database's now(), so an application with its own idea
 * of the time (e.g. a clock it can move, for testing) gets the same idea here.
 *
 * @internal - use TaskStore, TaskQueue and Worker.
 */

declare(strict_types = 1);

namespace Programster\PgsqlTaskQueue\Internal;


use Programster\PgsqlLib\PgSqlConnection;
use Programster\PgsqlLib\PgsqlLib;
use Programster\PgsqlLib\UuidVersion;
use Programster\PgsqlTaskQueue\Collections\ExpiredTaskCollection;
use Programster\PgsqlTaskQueue\Collections\TaskCollection;
use Programster\PgsqlTaskQueue\Enums\DependencyFailurePolicy;
use Programster\PgsqlTaskQueue\Exceptions\ExceptionClaimNotHeld;
use Programster\PgsqlTaskQueue\Exceptions\ExceptionLeaseExpired;
use Programster\PgsqlTaskQueue\Exceptions\ExceptionTaskAlreadyRunning;
use Programster\PgsqlTaskQueue\Exceptions\ExceptionTaskNotFound;
use Programster\PgsqlTaskQueue\ExpiredTask;
use Programster\PgsqlTaskQueue\Internal\Collections\ClaimCollection;
use Programster\PgsqlTaskQueue\Internal\Enums\ClaimedTaskAction;
use Programster\PgsqlTaskQueue\Task;
use Programster\PgsqlTaskQueue\TaskStore;
use Psr\Clock\ClockInterface;


final readonly class TaskTable
{
    // The columns createTaskFromRow() reads, with the status worked out from them.
    private const TASK_COLUMNS = "id, queue, type, data, group_name, priority, available_at, lease_seconds,"
        . " on_dependency_failure, created_at,"
        . " CASE WHEN num_unmet_dependencies > 0 THEN 'blocked' WHEN lease_expires_at IS NOT NULL THEN 'running'"
        . " ELSE 'waiting' END AS status";

    private const SCHEMA_PATTERN = '#^[a-z_][a-z0-9_]{0,62}$#';
    private const MAX_LEASE_SECONDS = 86400;
    private const MAX_RELEASE_DELAY_SECONDS = 31536000;

    private TaskStore $m_store;
    private PgSqlConnection $m_connection;
    private ClockInterface $m_clock;
    private string $m_taskTable;
    private TaskDependencyTable $m_dependencyTable;
    private string $m_channel;


    /**
     * @param TaskStore $store - the store they're the tables of, which the tasks read from them are in.
     * @param PgSqlConnection $connection
     * @param ClockInterface $clock
     * @param string $schema - the schema the tables are in.
     * @throws \InvalidArgumentException - if the schema isn't a lowercase identifier.
     */
    public function __construct(TaskStore $store, PgSqlConnection $connection, ClockInterface $clock, string $schema)
    {
        self::assertValidSchema($schema);
        $escapedSchema = $connection->escapeIdentifier($schema);
        $this->m_store = $store;
        $this->m_connection = $connection;
        $this->m_clock = $clock;
        $this->m_taskTable = "{$escapedSchema}.\"task\"";
        $this->m_dependencyTable = new TaskDependencyTable($connection, $schema);
        $this->m_channel = $connection->escapeIdentifier("{$schema}_tasks");
    }


    /**
     * Check a schema name is a plain lowercase identifier, which also makes a valid notification channel name.
     * @param string $schema
     * @throws \InvalidArgumentException
     */
    public static function assertValidSchema(string $schema) : void
    {
        if (preg_match(self::SCHEMA_PATTERN, $schema) !== 1)
        {
            throw new \InvalidArgumentException(
                "The schema must be 1 to 63 lowercase letters, digits and underscores, not starting with a digit, not "
                . "\"{$schema}\"."
            );
        }
    }


    /**
     * Get a schema's name, checked and quoted, for SQL, e.g. "task_queue" (with the quotes).
     * @param string $schema
     * @return string
     * @throws \InvalidArgumentException - if it isn't 1 to 63 lowercase letters, digits and underscores.
     */
    public static function getSchemaSql(string $schema) : string
    {
        // It's checked to be a plain lowercase identifier, so it's safe to quote like this.
        self::assertValidSchema($schema);
        return '"' . $schema . '"';
    }


    /**
     * Get the task table's name, with its schema, for SQL, e.g. for the task_dependency table's foreign keys to it.
     * @param string $schema
     * @return string
     * @throws \InvalidArgumentException - if the schema isn't 1 to 63 lowercase letters, digits and underscores.
     */
    public static function getTableNameSql(string $schema) : string
    {
        return self::getSchemaSql($schema) . ".task";
    }


    /**
     * Get the SQL that creates the task table and its indexes, if they don't exist.
     * @param string $schema - the schema to create it in.
     * @return string - several statements, separated by semicolons.
     * @throws \InvalidArgumentException - if the schema isn't 1 to 63 lowercase letters, digits and underscores.
     */
    public static function getCreateTableSql(string $schema) : string
    {
        $s = self::getSchemaSql($schema);

        return <<<SQL
            CREATE TABLE IF NOT EXISTS {$s}.task (
                id UUID PRIMARY KEY,
                -- The order tasks were added in, as UUID v7s only sort by the millisecond they were made in.
                seq BIGINT GENERATED ALWAYS AS IDENTITY UNIQUE,
                queue TEXT NOT NULL,
                type TEXT NOT NULL,
                data JSONB NOT NULL,
                group_name TEXT NULL,
                priority INT NOT NULL,
                num_unmet_dependencies INT NOT NULL CHECK (num_unmet_dependencies >= 0),
                -- Times are Unix timestamps (UTC, in whole seconds). 0 is available straight away.
                available_at BIGINT NOT NULL,
                lease_seconds INT NOT NULL CHECK (lease_seconds >= 1),
                lease_expires_at BIGINT NULL,
                worker TEXT NULL,
                -- A random token for the worker's claim on it, so the worker can tell whether it still holds it.
                claim_token TEXT NULL,
                on_dependency_failure TEXT NOT NULL CHECK (on_dependency_failure IN ('remove', 'continue')),
                created_at BIGINT NOT NULL
            );

            -- Claiming the next task, which is the queue's busiest query.
            CREATE INDEX IF NOT EXISTS task_claim_idx ON {$s}.task (queue, priority DESC, seq)
                WHERE num_unmet_dependencies = 0 AND lease_expires_at IS NULL;

            -- Finding running tasks whose lease has run out.
            CREATE INDEX IF NOT EXISTS task_lease_idx ON {$s}.task (lease_expires_at)
                WHERE lease_expires_at IS NOT NULL;

            CREATE INDEX IF NOT EXISTS task_group_idx ON {$s}.task (group_name) WHERE group_name IS NOT NULL;

            -- Finding tasks by their data (fetchWithData()).
            CREATE INDEX IF NOT EXISTS task_data_idx ON {$s}.task USING GIN (data jsonb_path_ops);
            SQL;
    }


    /**
     * Add tasks, in one transaction, each to its own queue (or the default queue, for one created without one), after
     * the tasks it depends on.
     *
     * A task that was in the queue before (e.g. one removed when another failed) is added afresh, and its
     * dependencies on others in the same call (by their old IDs) are linked to their new copies.
     *
     * @param TaskCollection $tasks - the tasks, whose queues are this store's, as TaskStore checks.
     *
     * @return TaskCollection - the tasks, as added, in the order they were given.
     *
     * @throws \LogicException - if a task depends on one that isn't queued, and isn't among them.
     * @throws ExceptionTaskNotFound - if a task depends on a queued task that's no longer in the queue.
     */
    public function insertTasks(TaskCollection $tasks) : TaskCollection
    {
        $ordered = self::orderDependenciesFirst($tasks);

        $insertAll = function () use ($tasks, $ordered) : TaskCollection {
            $addedByObject = [];
            $newIdsByOldId = [];

            foreach ($ordered as $task)
            {
                $dependencyIds = [];

                foreach ($task->getDependsOn() as $dependency)
                {
                    $dependencyIds[] = $addedByObject[spl_object_id($dependency)]->getId();
                }

                foreach ($task->getDependsOnIds() as $dependencyId)
                {
                    $dependencyIds[] = $newIdsByOldId[$dependencyId] ?? $dependencyId;
                }

                $dependencyIds = array_values(array_unique($dependencyIds));
                $added = $this->insertTask($task, $dependencyIds);
                $addedByObject[spl_object_id($task)] = $added;

                if ($task->isQueued())
                {
                    $newIdsByOldId[$task->getId()] = $added->getId();
                }
            }

            $this->notify();
            $inGivenOrder = [];

            foreach ($tasks as $task)
            {
                $inGivenOrder[] = $addedByObject[spl_object_id($task)];
            }

            return new TaskCollection(...$inGivenOrder);
        };

        return $this->inTransaction($insertAll);
    }


    /**
     * Claim the next task that's ready, from the queues, of a type there's a handler for, start its lease, and record
     * a new random token for the claim on its row, so the worker can tell whether it still holds it.
     *
     * @param list<string> $queues
     *
     * @param list<string> $types
     *
     * @param string $worker - who's claiming it.
     *
     * @return ClaimCollection - the claim on the task, or none when nothing was ready, which is the usual case for an
     * idle worker, rather than an error.
     */
    public function claimNext(array $queues, array $types, string $worker) : ClaimCollection
    {
        $columns = self::TASK_COLUMNS;
        $token = bin2hex(random_bytes(16));

        $query = <<<SQL
            UPDATE {$this->m_taskTable}
            SET worker = $1, lease_expires_at = $2::bigint + lease_seconds, claim_token = $5
            WHERE id = (
                SELECT id FROM {$this->m_taskTable}
                WHERE num_unmet_dependencies = 0 AND lease_expires_at IS NULL
                    AND queue = ANY($3::text[]) AND type = ANY($4::text[]) AND available_at <= $2::bigint
                ORDER BY priority DESC, seq
                LIMIT 1
                FOR UPDATE SKIP LOCKED
            )
            RETURNING {$columns}
            SQL;

        $params = [
            $worker,
            $this->getNow(),
            SqlValues::formatTextArray($queues),
            SqlValues::formatTextArray($types),
            $token,
        ];

        $result = $this->m_connection->query($query, $params);
        $claims = [];

        while (($row = pg_fetch_assoc($result)) !== false)
        {
            $dependsOnIds = $this->fetchDependsOnIds((string)$row['id']);
            $queue = $this->m_store->getQueue((string)$row['queue']);
            $claims[] = new Claim(Task::createFromRow($row, $queue, $dependsOnIds, $token), $token);
        }

        return new ClaimCollection(...$claims);
    }


    /**
     * Remove a task that its worker has finished, and release the tasks waiting for it. If its worker no longer holds
     * the claim (its handler released it, or its lease ran out, so it was removed as failed), there's nothing to do.
     *
     * @param Claim $claim
     *
     * @return void
     */
    public function complete(Claim $claim) : void
    {
        $task = $claim->getTask();

        $completeAndRelease = function () use ($task, $claim) : void {
            $query = "SELECT id FROM {$this->m_taskTable} WHERE id = $1 AND claim_token = $2 FOR UPDATE";

            if (pg_num_rows($this->m_connection->query($query, [$task->getId(), $claim->getToken()])) === 1)
            {
                $this->releaseDependents($task->getId(), null);
                $this->m_connection->query("DELETE FROM {$this->m_taskTable} WHERE id = $1", [$task->getId()]);
                $this->notify();
            }
        };

        $this->inTransaction($completeAndRelease);
    }


    /**
     * Remove a task that failed (or is cancelled), and deal with the tasks that depend on it, directly or through
     * others, as each one's DependencyFailurePolicy says: remove it too, or release it as if this one had finished.
     *
     * @param Task $task
     *
     * @return TaskCollection - the tasks removed with it, as they were in the queue.
     *
     * @throws ExceptionTaskNotFound - if it's no longer in the queue.
     */
    public function removeFailed(Task $task) : TaskCollection
    {
        $remove = function () use ($task) : TaskCollection {
            $query = "SELECT id FROM {$this->m_taskTable} WHERE id = $1 FOR UPDATE";

            if (pg_num_rows($this->m_connection->query($query, [$task->getId()])) !== 1)
            {
                throw new ExceptionTaskNotFound("There's no task {$task->getId()} in the queue.");
            }

            $removed = $this->removeWithDependents($task->getId());
            $this->notify();
            return $removed;
        };

        return $this->inTransaction($remove);
    }


    /**
     * Remove a claimed task whose handler failed, as removeFailed() does, but only while its worker still holds the
     * claim, so a task its handler released before failing stays in the queue.
     *
     * @param Claim $claim
     *
     * @return TaskCollection - the tasks removed with it, as they were in the queue.
     *
     * @throws ExceptionTaskNotFound - if the claim is no longer held (the task was released, or its lease ran out and
     * it was removed), in which case nothing is removed.
     */
    public function removeFailedClaim(Claim $claim) : TaskCollection
    {
        $task = $claim->getTask();

        $remove = function () use ($task, $claim) : TaskCollection {
            $query = "SELECT id FROM {$this->m_taskTable} WHERE id = $1 AND claim_token = $2 FOR UPDATE";

            if (pg_num_rows($this->m_connection->query($query, [$task->getId(), $claim->getToken()])) !== 1)
            {
                throw new ExceptionTaskNotFound("The claim on task {$task->getId()} is no longer held.");
            }

            $removed = $this->removeWithDependents($task->getId());
            $this->notify();
            return $removed;
        };

        return $this->inTransaction($remove);
    }


    /**
     * Hand a running task back to the queue unchanged, as Task::release() does: its lease, worker and claim token are
     * cleared, and it's available again once the delay is up. Its ID, seq, priority, data, group and dependencies stay
     * as they are, as do the tasks depending on it.
     *
     * @param Task $task - the task, as the caller has it.
     *
     * @param string|null $claimToken - the token of the claim the caller holds on it, or null for a copy without one.
     *
     * @param int $delaySeconds - how long until it's available again, from 0 to 31536000 (a year).
     *
     * @return void
     *
     * @throws ExceptionClaimNotHeld - if the caller doesn't hold the task's claim.
     * @throws ExceptionLeaseExpired - if it does, but the task's lease has run out.
     * @throws ExceptionTaskNotFound - if the task is no longer in the queue.
     * @throws \InvalidArgumentException - if the delay is out of range.
     */
    public function release(Task $task, ?string $claimToken, int $delaySeconds) : void
    {
        $releaseTask = function () use ($task, $claimToken, $delaySeconds) : void {
            $now = $this->getNow();
            $this->assertClaimHeld($task, $claimToken, ClaimedTaskAction::RELEASE, $now);

            if ($delaySeconds < 0 || $delaySeconds > self::MAX_RELEASE_DELAY_SECONDS)
            {
                $max = self::MAX_RELEASE_DELAY_SECONDS;
                $message = "A task can be released with a delay of 0 to {$max} seconds, not {$delaySeconds}.";
                throw new \InvalidArgumentException($message);
            }

            $query = <<<SQL
                UPDATE {$this->m_taskTable}
                SET worker = NULL, lease_expires_at = NULL, claim_token = NULL,
                    available_at = $2::bigint + $3::int
                WHERE id = $1
                SQL;

            $this->m_connection->query($query, [$task->getId(), $now, $delaySeconds]);
            $this->notify();
        };

        $this->inTransaction($releaseTask);
    }


    /**
     * Create the exception for a task whose claim the caller doesn't hold, so its wording is in one place: for the
     * check in release() and extendLease(), and for Task, for a task with no queue, so no store to check with.
     *
     * @param Task $task
     *
     * @param ClaimedTaskAction $action - what was refused.
     *
     * @return ExceptionClaimNotHeld
     */
    public static function createClaimNotHeld(Task $task, ClaimedTaskAction $action) : ExceptionClaimNotHeld
    {
        return new ExceptionClaimNotHeld(
            "A {$task->getType()} task's {$action->getDescription()} was refused: only the task a worker gives its"
            . " handler can do that, until it's released or its lease runs out."
        );
    }


    /**
     * Remove every running task in the queues given whose lease has run out (its worker must have stopped partway
     * through it), one by one, each with the tasks that depend on it, as removeFailed() does, whichever queues they're
     * in. Tasks another worker is removing at the same time are skipped, as that worker removes (and reports) them.
     *
     * @param list<string> $queues - the names of the queues to remove them from.
     *
     * @return ExpiredTaskCollection - the tasks removed, each with its dependents removed with it, once they've all
     * been removed. None, if there were none.
     */
    public function removeAllExpired(array $queues) : ExpiredTaskCollection
    {
        $expiredTasks = [];

        $removeExpired = function () use (&$expiredTasks, $queues) : void {
            $columns = self::TASK_COLUMNS;

            $query = <<<SQL
                SELECT {$columns} FROM {$this->m_taskTable}
                WHERE lease_expires_at < $1::bigint AND queue = ANY($2::text[])
                ORDER BY seq
                FOR UPDATE SKIP LOCKED
                SQL;

            $params = [$this->getNow(), SqlValues::formatTextArray($queues)];
            $result = $this->m_connection->query($query, $params);

            while (($row = pg_fetch_assoc($result)) !== false)
            {
                $task = $this->createTaskFromRow($row, $this->fetchDependsOnIds((string)$row['id']));
                $expiredTasks[] = new ExpiredTask($task, $this->removeWithDependents($task->getId()));
            }

            if (count($expiredTasks) > 0)
            {
                $this->notify();
            }
        };

        $this->inTransaction($removeExpired);
        return new ExpiredTaskCollection(...$expiredTasks);
    }


    /**
     * Extend a running task's lease, to the given number of seconds from now, as Task::extendLease() does.
     * @param Task $task - the task, as the caller has it.
     * @param string|null $claimToken - the token of the claim the caller holds on it, or null for a copy without one.
     * @param int $seconds - from 1 to 86400 (a day).
     * @return void
     * @throws ExceptionClaimNotHeld - if the caller doesn't hold the task's claim.
     * @throws ExceptionLeaseExpired - if it does, but the task's lease has run out.
     * @throws ExceptionTaskNotFound - if the task is no longer in the queue.
     * @throws \InvalidArgumentException - if the seconds are out of range.
     */
    public function extendLease(Task $task, ?string $claimToken, int $seconds) : void
    {
        $extend = function () use ($task, $claimToken, $seconds) : void {
            $now = $this->getNow();
            $this->assertClaimHeld($task, $claimToken, ClaimedTaskAction::EXTEND_LEASE, $now);

            if ($seconds < 1 || $seconds > self::MAX_LEASE_SECONDS)
            {
                $max = self::MAX_LEASE_SECONDS;
                throw new \InvalidArgumentException("A lease can be extended by 1 to {$max} seconds, not {$seconds}.");
            }

            $query = <<<SQL
                UPDATE {$this->m_taskTable} SET lease_expires_at = $2::bigint + $3::int
                WHERE id = $1
                SQL;

            $this->m_connection->query($query, [$task->getId(), $now, $seconds]);
        };

        $this->inTransaction($extend);
    }


    /**
     * Change the priority of a task that no worker has taken yet (it's blocked or waiting), in one UPDATE, so nothing
     * else about it changes, including its place by age (its seq) among the tasks of its new priority.
     *
     * @param Task $task
     *
     * @param int $priority
     *
     * @return Task - as it is now, with its new priority.
     *
     * @throws \InvalidArgumentException - if the priority doesn't fit in 32 bits.
     * @throws \LogicException - if the task hasn't been queued.
     * @throws ExceptionTaskAlreadyRunning - if a worker has taken it.
     * @throws ExceptionTaskNotFound - if it's no longer in the queue.
     */
    public function reprioritise(Task $task, int $priority) : Task
    {
        Priorities::assertValid($priority);
        $columns = self::TASK_COLUMNS;

        // A worker claiming it at the same moment holds its row, so this waits for the claim, then sees the lease and
        // changes nothing, rather than changing a task that's running.
        $query = <<<SQL
            UPDATE {$this->m_taskTable} SET priority = $2
            WHERE id = $1 AND lease_expires_at IS NULL
            RETURNING {$columns}
            SQL;

        $row = pg_fetch_assoc($this->m_connection->query($query, [$task->getId(), $priority]));

        if ($row !== false)
        {
            $dependsOnIds = $this->fetchDependsOnIds($task->getId());
            $reprioritised = $this->createTaskFromRow($row, $dependsOnIds);
        }
        else
        {
            // Only to say why nothing changed. A task that's gone can't come back in between, as IDs aren't reused.
            $leaseQuery = "SELECT lease_expires_at FROM {$this->m_taskTable} WHERE id = $1";
            $leaseRow = pg_fetch_assoc($this->m_connection->query($leaseQuery, [$task->getId()]));

            if ($leaseRow !== false)
            {
                $message = "Task {$task->getId()} is already running, so its priority can't be changed.";
                throw new ExceptionTaskAlreadyRunning($message);
            }

            throw new ExceptionTaskNotFound("There's no task {$task->getId()} in the queue, to change its priority.");
        }

        return $reprioritised;
    }


    public function fetch(string $id) : Task
    {
        if (!PgsqlLib::isValidUuid($id))
        {
            throw new ExceptionTaskNotFound("There's no task \"{$id}\" in the queue, as that isn't a task's ID.");
        }

        $columns = self::TASK_COLUMNS;
        $query = "SELECT {$columns} FROM {$this->m_taskTable} WHERE id = $1";
        $row = pg_fetch_assoc($this->m_connection->query($query, [$id]));

        if ($row === false)
        {
            throw new ExceptionTaskNotFound("There's no task {$id} in the queue.");
        }

        return $this->createTaskFromRow($row, $this->fetchDependsOnIds($id));
    }


    public function fetchGroup(string $group) : TaskCollection
    {
        $columns = self::TASK_COLUMNS;
        $query = "SELECT {$columns} FROM {$this->m_taskTable} WHERE group_name = $1 ORDER BY seq";
        $result = $this->m_connection->query($query, [$group]);
        $tasks = [];

        while (($row = pg_fetch_assoc($result)) !== false)
        {
            $tasks[] = $this->createTaskFromRow($row, $this->fetchDependsOnIds((string)$row['id']));
        }

        return new TaskCollection(...$tasks);
    }


    /**
     * Fetch the tasks of a type whose data contains the data given (JSONB containment), oldest first.
     * @param string $type
     * @param array<mixed> $data - e.g. ['subscriptionId' => 12], or [] for every task of the type.
     * @return TaskCollection
     */
    public function fetchWithData(string $type, array $data) : TaskCollection
    {
        $columns = self::TASK_COLUMNS;

        // With no data to look for, every task of the type matches, whether its data is an object or a list (which
        // {} wouldn't contain).
        if (count($data) === 0)
        {
            $query = "SELECT {$columns} FROM {$this->m_taskTable} WHERE type = $1 ORDER BY seq";
            $result = $this->m_connection->query($query, [$type]);
        }
        else
        {
            $query = "SELECT {$columns} FROM {$this->m_taskTable} WHERE type = $1 AND data @> $2::jsonb ORDER BY seq";
            $result = $this->m_connection->query($query, [$type, json_encode($data, JSON_THROW_ON_ERROR)]);
        }

        $tasks = [];

        while (($row = pg_fetch_assoc($result)) !== false)
        {
            $tasks[] = $this->createTaskFromRow($row, $this->fetchDependsOnIds((string)$row['id']));
        }

        return new TaskCollection(...$tasks);
    }


    /**
     * Start listening for the notifications sent when tasks are added or finish, for waitForNotification().
     */
    public function listen() : void
    {
        $this->m_connection->query("LISTEN {$this->m_channel}");
    }


    /**
     * Wait until a notification arrives (after listen()), or the time runs out, whichever is first.
     * @param float $seconds - the longest to wait.
     */
    public function waitForNotification(float $seconds) : void
    {
        $socket = pg_socket($this->m_connection->getResource());

        if ($socket === false)
        {
            usleep((int)($seconds * 1000000));
        }
        // Something may already have arrived while the worker was busy, which select() wouldn't see.
        elseif (!$this->drainNotifications())
        {
            $wholeSeconds = (int)floor($seconds);
            $microseconds = (int)(($seconds - $wholeSeconds) * 1000000);
            $read = [$socket];
            $write = null;
            $except = null;

            // An interrupted select() (e.g. by SIGTERM) returns false, which is fine: the caller checks why next.
            @stream_select($read, $write, $except, $wholeSeconds, $microseconds);
            $this->drainNotifications();
        }
    }


    /**
     * Read and discard the notifications that have arrived, as which task caused one doesn't matter: the worker just
     * checks the queue again.
     *
     * @return bool - whether there were any.
     */
    private function drainNotifications() : bool
    {
        $resource = $this->m_connection->getResource();
        pg_consume_input($resource);
        $hadAny = false;

        while (pg_get_notify($resource) !== false)
        {
            $hadAny = true;
        }

        return $hadAny;
    }


    /**
     * Put the tasks in an order in which each comes after the tasks among them that it depends on, as their IDs are
     * needed to insert it, keeping the order they were given in wherever it can.
     *
     * @param TaskCollection $tasks
     *
     * @return TaskCollection
     *
     * @throws \LogicException - if a task depends on one that isn't queued, and isn't among them.
     */
    private static function orderDependenciesFirst(TaskCollection $tasks) : TaskCollection
    {
        $isGiven = [];
        $byOldId = [];

        foreach ($tasks as $task)
        {
            $isGiven[spl_object_id($task)] = true;

            if ($task->isQueued())
            {
                $byOldId[$task->getId()] = $task;
            }
        }

        $ordered = [];
        $isOrdered = [];

        // Adds a task to the order, after the tasks among them that it depends on.
        $addInOrder = function (Task $task) use (&$addInOrder, &$ordered, &$isOrdered, $isGiven, $byOldId) : void {
            if (!isset($isOrdered[spl_object_id($task)]))
            {
                $isOrdered[spl_object_id($task)] = true;

                foreach ($task->getDependsOn() as $dependency)
                {
                    if (!isset($isGiven[spl_object_id($dependency)]))
                    {
                        throw new \LogicException(
                            "A {$task->getType()} task depends on a {$dependency->getType()} task that isn't in the "
                            . "queue, and isn't being enqueued with it. Enqueue them together."
                        );
                    }

                    $addInOrder($dependency);
                }

                foreach ($task->getDependsOnIds() as $dependencyId)
                {
                    if (isset($byOldId[$dependencyId]))
                    {
                        $addInOrder($byOldId[$dependencyId]);
                    }
                }

                $ordered[] = $task;
            }
        };

        foreach ($tasks as $task)
        {
            $addInOrder($task);
        }

        return new TaskCollection(...$ordered);
    }


    /**
     * Insert one task, with its dependencies, which must already be in the queue.
     * @param Task $task
     * @param list<string> $dependencyIds
     * @return Task - as added.
     * @throws ExceptionTaskNotFound - if a dependency isn't in the queue.
     */
    private function insertTask(Task $task, array $dependencyIds) : Task
    {
        if (count($dependencyIds) > 0)
        {
            // FOR SHARE stops a dependency finishing until this transaction commits, so it can't finish between being
            // checked here and its dependency row being added, which would leave this task blocked forever.
            $query = "SELECT id FROM {$this->m_taskTable} WHERE id = ANY($1::uuid[]) FOR SHARE";
            $result = $this->m_connection->query($query, [SqlValues::formatTextArray($dependencyIds)]);

            if (pg_num_rows($result) !== count($dependencyIds))
            {
                $type = $task->getType();
                throw new ExceptionTaskNotFound("A {$type} task depends on a task that's no longer in the queue.");
            }
        }

        $columns = self::TASK_COLUMNS;

        $insertQuery = <<<SQL
            INSERT INTO {$this->m_taskTable} (
                id, queue, type, data, group_name, priority, num_unmet_dependencies, available_at, lease_seconds,
                on_dependency_failure, created_at
            )
            VALUES ($11, $1, $2, $3::jsonb, $4, $5, $6, $7, $8, $9, $10)
            RETURNING {$columns}
            SQL;

        $params = [
            $this->m_store->getQueueFor($task)->getName(),
            $task->getType(),
            json_encode($task->getData(), JSON_THROW_ON_ERROR),
            $task->getGroup(),
            $task->getPriority(),
            count($dependencyIds),
            $task->getAvailableAt(),
            $task->getLeaseSeconds(),
            $task->getOnDependencyFailure(),
            $this->getNow(),
            PgsqlLib::generateUuid(UuidVersion::V7),
        ];

        $row = pg_fetch_assoc($this->m_connection->query($insertQuery, $params));

        if ($row === false)
        {
            throw new \UnexpectedValueException("Adding a {$task->getType()} task didn't return it.");
        }

        if (count($dependencyIds) > 0)
        {
            $this->m_dependencyTable->insertDependencies((string)$row['id'], $dependencyIds);
        }

        return $this->createTaskFromRow($row, $dependencyIds);
    }


    /**
     * Count down the unmet dependencies of the tasks that depend on one that's finished (or failed, for those that
     * continue anyway).
     *
     * @param string $finishedId
     *
     * @param DependencyFailurePolicy|null $onlyWithPolicy - only release those with this policy, or null for all.
     */
    private function releaseDependents(string $finishedId, ?DependencyFailurePolicy $onlyWithPolicy) : void
    {
        $dependentIdsSubQuery = $this->m_dependencyTable->getSelectDependentIdsSql($finishedId);

        $query = <<<SQL
            UPDATE {$this->m_taskTable}
            SET num_unmet_dependencies = num_unmet_dependencies - 1
            WHERE id IN ({$dependentIdsSubQuery})
                AND ($1::text IS NULL OR on_dependency_failure = $1::text)
            SQL;

        $this->m_connection->query($query, [$onlyWithPolicy]);
    }


    /**
     * Delete a task that failed, release its dependents that continue anyway, and delete those that don't, with
     * their own dependents in turn, as their policies say.
     *
     * @param string $failedId
     *
     * @return TaskCollection - the dependents deleted, as they were in the queue.
     */
    private function removeWithDependents(string $failedId) : TaskCollection
    {
        $columns = self::TASK_COLUMNS;
        $dependentIdsSubQuery = $this->m_dependencyTable->getSelectDependentIdsSql($failedId);

        $query = <<<SQL
            SELECT {$columns} FROM {$this->m_taskTable}
            WHERE on_dependency_failure = 'remove'
                AND id IN ({$dependentIdsSubQuery})
            ORDER BY seq
            FOR UPDATE
            SQL;

        $result = $this->m_connection->query($query);
        $directDependents = [];

        while (($row = pg_fetch_assoc($result)) !== false)
        {
            $dependsOnIds = $this->fetchDependsOnIds((string)$row['id']);
            $directDependents[] = $this->createTaskFromRow($row, $dependsOnIds);
        }

        $this->releaseDependents($failedId, DependencyFailurePolicy::CONTINUE);
        $this->m_connection->query("DELETE FROM {$this->m_taskTable} WHERE id = $1", [$failedId]);
        $removed = $directDependents;

        foreach ($directDependents as $dependent)
        {
            $removed = [...$removed, ...$this->removeWithDependents($dependent->getId())->toArray()];
        }

        return new TaskCollection(...$removed);
    }


    /**
     * Check the caller holds a running task's claim, for release() and extendLease(), holding its row until the
     * transaction it's called in ends. It doesn't remove expired tasks.
     *
     * @param Task $task - the task, as the caller has it.
     *
     * @param string|null $claimToken - the token of the claim the caller holds on it, or null for a copy without one,
     * which is refused without a query.
     *
     * @param ClaimedTaskAction $action - what's being done, for the messages.
     *
     * @param int $now - the store clock's time, as a Unix timestamp.
     *
     * @return void
     *
     * @throws ExceptionClaimNotHeld - if the caller has no token, or it isn't the one on the task's row (e.g. the task
     * was released, and perhaps claimed by another worker since).
     *
     * @throws ExceptionLeaseExpired - if the token matches, but the task's lease has run out.
     *
     * @throws ExceptionTaskNotFound - if the task's row is gone.
     */
    private function assertClaimHeld(Task $task, ?string $claimToken, ClaimedTaskAction $action, int $now) : void
    {
        $refused = "A {$task->getType()} task's {$action->getDescription()} was refused";

        if ($claimToken === null)
        {
            throw self::createClaimNotHeld($task, $action);
        }

        $query = <<<SQL
            SELECT claim_token, (lease_expires_at < $2::bigint) AS has_expired
            FROM {$this->m_taskTable} WHERE id = $1 FOR UPDATE
            SQL;

        $row = pg_fetch_assoc($this->m_connection->query($query, [$task->getId(), $now]));

        if ($row === false)
        {
            throw new ExceptionTaskNotFound("{$refused}: task {$task->getId()} is no longer in the queue.");
        }
        elseif ($row['claim_token'] !== $claimToken)
        {
            throw self::createClaimNotHeld($task, $action);
        }
        elseif ($row['has_expired'] === 't')
        {
            throw new ExceptionLeaseExpired(
                "{$refused}: task {$task->getId()}'s lease ran out, and it'll be removed as expired the next time a"
                . " worker checks."
            );
        }
    }


    /**
     * @param string $id
     * @return list<string> - the IDs of the tasks it depends on that are still in the queue, oldest first.
     */
    private function fetchDependsOnIds(string $id) : array
    {
        $dependsOnIdsSubQuery = $this->m_dependencyTable->getSelectDependsOnIdsSql($id);
        $query = "SELECT id FROM {$this->m_taskTable} WHERE id IN ({$dependsOnIdsSubQuery}) ORDER BY seq";
        $ids = [];

        foreach (pg_fetch_all_columns($this->m_connection->query($query)) as $dependsOnId)
        {
            $ids[] = (string)$dependsOnId;
        }

        return $ids;
    }


    /**
     * Create a task from its row, in its queue of this store, which gives the same queue object for the same name.
     * @param array<array-key, string|null> $row - the row, with its status worked out, as TASK_COLUMNS selects it.
     * @param list<string> $dependsOnIds - the IDs of the tasks it depends on that are still in the queue.
     * @return Task
     */
    private function createTaskFromRow(array $row, array $dependsOnIds) : Task
    {
        return Task::createFromRow($row, $this->m_store->getQueue((string)$row['queue']), $dependsOnIds, null);
    }


    private function notify() : void
    {
        $this->m_connection->query("NOTIFY {$this->m_channel}");
    }


    /**
     * Get the time by the store's clock, as a Unix timestamp (UTC, in whole seconds), the only place it's converted.
     * @return int
     */
    private function getNow() : int
    {
        return $this->m_clock->now()->getTimestamp();
    }


    /**
     * Run some work in a transaction, rolling it back if the work throws. If the connection is already in a
     * transaction (e.g. the application is adding a task along with the change that needs it), the work goes in a
     * savepoint within it instead, so the application's transaction is neither committed early nor lost.
     *
     * @template T
     *
     * @param \Closure(): T $work
     *
     * @return T
     */
    private function inTransaction(\Closure $work) : mixed
    {
        $isNested = (pg_transaction_status($this->m_connection->getResource()) !== PGSQL_TRANSACTION_IDLE);
        $this->m_connection->query($isNested ? 'SAVEPOINT task_queue' : 'BEGIN');

        try
        {
            $result = $work();
            $this->m_connection->query($isNested ? 'RELEASE SAVEPOINT task_queue' : 'COMMIT');
        }
        catch (\Throwable $exception)
        {
            $this->m_connection->query($isNested ? 'ROLLBACK TO SAVEPOINT task_queue' : 'ROLLBACK');
            throw $exception;
        }

        return $result;
    }
}
