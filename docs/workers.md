# Workers

- [The worker loop](#the-worker-loop)
- [Failures](#failures)
- [Putting failed tasks back](#putting-failed-tasks-back)
- [Handing a task back](#handing-a-task-back)
- [Leases](#leases)

## The worker loop
A worker takes tasks from the queues it's given (a `TaskQueueCollection` of one store's queues), of the types it has
handlers for, the highest priority first across all its queues. Run as many as you like, on as many machines as can
reach the database: no two ever take the same task. Each needs a connection of its own (made with `forceNew: true` if
the process has others), as it listens for notifications on it.

A worker is rejected where it's created (`InvalidArgumentException`) if it's given no queues, the same queue twice,
queues of different stores, no handlers, or two handlers for the same type.

The package doesn't loop, log or handle signals itself. `runNext()` runs one task (returning false if none was ready),
and `waitForTask()` waits until one may be ready (it's woken by `NOTIFY` when tasks are added or finish), so the loop
is yours, e.g.:

```php
use Programster\PgsqlLib\PgSqlConnection;
use Programster\PgsqlTaskQueue\Collections\TaskQueueCollection;
use Programster\PgsqlTaskQueue\Exceptions\ExceptionTaskFailed;
use Programster\PgsqlTaskQueue\Exceptions\ExceptionTasksExpired;
use Programster\PgsqlTaskQueue\Task;
use Programster\PgsqlTaskQueue\TaskHandlerInterface;
use Programster\PgsqlTaskQueue\TaskStore;
use Programster\PgsqlTaskQueue\Worker;

final class ResizeImageHandler implements TaskHandlerInterface
{
    public function getType() : string
    {
        return 'resize-image';
    }


    public function handle(Task $task) : void
    {
        if ($task->getData()['path'] === 'missing.jpg')
        {
            throw new RuntimeException("There's no missing.jpg.");
        }
    }
}

/**
 * Run tasks until told to stop, waiting when there are none.
 * @param Worker $worker
 * @param Closure(): bool $shouldStop
 */
function runWorker(Worker $worker, Closure $shouldStop) : void
{
    while (!$shouldStop())
    {
        try
        {
            if (!$worker->runNext())
            {
                $worker->waitForTask(5);
            }
        }
        catch (ExceptionTaskFailed $failure)
        {
            // Log it, re-enqueue it, or alert someone: the task has been removed either way.
            error_log($failure->getMessage());
        }
        catch (ExceptionTasksExpired $expiry)
        {
            // Their workers stopped partway through them (see Leases).
            error_log($expiry->getMessage());
        }
        catch (Throwable $thrown)
        {
            // A handler threw after handing its task back (see Handing a task back), so the task is still queued.
            error_log($thrown->getMessage());
        }
    }
}

$connection = PgSqlConnection::create('localhost', 'app', 'app', 'secret');
TaskStore::createTables($connection);
$store = TaskStore::getInstance($connection);
$images = $store->getQueue('images');
$images->addTask('resize-image', ['path' => 'cat.jpg'], group: 'example');
$worker = new Worker(new TaskQueueCollection($images), new ResizeImageHandler());

// Stop on SIGTERM (e.g. from Docker or supervisord), after the task in hand.
$isTerminated = false;

$terminate = function () use (&$isTerminated) : void {
    $isTerminated = true;
};

pcntl_async_signals(true);
pcntl_signal(SIGTERM, $terminate);

// Here, also stop once the example's tasks are done, so it ends.
$shouldStop = function () use (&$isTerminated, $store) : bool {
    return ($isTerminated || $store->fetchGroup('example')->count() === 0);
};

runWorker($worker, $shouldStop);
```

## Failures
When a handler throws, the task is removed, and `runNext()` throws `ExceptionTaskFailed`:

- `getTask()` is the task that failed, as it was in the queue.
- `getDependents()` is a `TaskCollection` of the tasks removed with it: those depending on it (directly, or through
  others) whose `DependencyFailurePolicy` is `REMOVE`, whatever queue they're in. Those set to `CONTINUE` are released
  instead, and run.
- `getPrevious()` is what the handler threw.

There are no retries, and nothing is logged: what to do is up to the application.

```php
use Programster\PgsqlTaskQueue\Exceptions\ExceptionTaskFailed;

// $images and $worker are from the example above.
$images->addTask('resize-image', ['path' => 'missing.jpg']);

try
{
    $worker->runNext();
}
catch (ExceptionTaskFailed $failure)
{
    assert($failure->getPrevious()->getMessage() === "There's no missing.jpg.");
    assert($failure->getDependents()->count() === 0);
}
```

## Putting failed tasks back
The tasks in an `ExceptionTaskFailed` can be enqueued again, just as they are. They're added afresh, each in its own
queue, with new IDs, and the dependencies among the tasks given together are linked to their new copies, so the whole
set waits as before:

```php
// $store is your TaskStore, and $failure the ExceptionTaskFailed caught above.
// e.g. if it's worth another try.
$retried = $store->enqueue($failure->getTask(), ...$failure->getDependents()->toArray());
assert($retried->first()->getId() !== $failure->getTask()->getId());
$store->delete($retried->first());
```

A dependent given back without the task it waited for is rejected (`ExceptionTaskNotFound`), as that task is gone.

## Handing a task back
A handler can hand its running task back to the queue, unchanged, with `$task->release()`, and then return. The task
keeps its ID, its place among the tasks of its priority, its priority, data, group and dependencies, and the tasks that
depend on it go on waiting for it. Its lease ends, and any worker can take it again. The worker sees that it no longer
holds the task, so doesn't remove it as finished.

Only the task a worker gives its handler can be released, until it's released or its lease runs out. It throws:

- `ExceptionClaimNotHeld` for a copy of it, such as one fetched from the store, or once it's been released (it may
  have been taken by another worker since).
- `ExceptionLeaseExpired` once its lease has run out. It's still in the queue until the next time a worker checks for
  expired tasks, which removes it.
- `ExceptionTaskNotFound` once it's no longer in the queue, e.g. it was deleted.

It's useful for stopping gracefully, e.g. when the worker is told to stop partway through a long task, so the task
runs again from the start on another worker, rather than waiting for its lease to run out:

```php
use Programster\PgsqlTaskQueue\Collections\TaskQueueCollection;
use Programster\PgsqlTaskQueue\Enums\TaskStatus;
use Programster\PgsqlTaskQueue\Task;
use Programster\PgsqlTaskQueue\TaskHandlerInterface;
use Programster\PgsqlTaskQueue\Worker;

// $store is your TaskStore.
final class LongImportHandler implements TaskHandlerInterface
{
    /** @var Closure(): bool */
    private Closure $m_shouldStop;


    /**
     * @param Closure(): bool $shouldStop - whether the worker has been told to stop.
     */
    public function __construct(Closure $shouldStop)
    {
        $this->m_shouldStop = $shouldStop;
    }


    public function getType() : string
    {
        return 'long-import';
    }


    public function handle(Task $task) : void
    {
        $isStopping = false;

        foreach ([1, 2, 3] as $page)
        {
            if (!$isStopping && ($this->m_shouldStop)())
            {
                // Hand it back before stopping, so another worker can take it straight away.
                $task->release();
                $isStopping = true;
            }

            // ... otherwise, import a page.
        }
    }
}

$imports = $store->getQueue('imports');
$import = $imports->addTask('long-import', []);

$stopNow = function () : bool {
    return true;
};

assert((new Worker(new TaskQueueCollection($imports), new LongImportHandler($stopNow)))->runNext());
assert($store->fetch($import->getId())->getStatus() === TaskStatus::WAITING);
```

Or for backing off, with a delay in seconds (up to a year), e.g. when a service the task needs is busy, without it
counting as a failure. It can be taken again once the delay is up, by the store's clock:

```php
use Programster\PgsqlTaskQueue\Collections\TaskQueueCollection;
use Programster\PgsqlTaskQueue\Task;
use Programster\PgsqlTaskQueue\TaskHandlerInterface;
use Programster\PgsqlTaskQueue\Worker;

// $store is your TaskStore.
final class SyncAccountHandler implements TaskHandlerInterface
{
    public function getType() : string
    {
        return 'sync-account';
    }


    public function handle(Task $task) : void
    {
        $isRateLimited = true; // e.g. the API said to slow down.

        if ($isRateLimited)
        {
            $task->release(60);
        }
    }
}

$syncs = $store->getQueue('syncs');
$sync = $syncs->addTask('sync-account', ['accountId' => 7]);
assert((new Worker(new TaskQueueCollection($syncs), new SyncAccountHandler()))->runNext());
assert($store->fetch($sync->getId())->getAvailableAt() > time() + 59);
```

If a handler releases its task and then throws, the task stays in the queue, and `runNext()` throws what the handler
threw, unchanged, rather than an `ExceptionTaskFailed`, for the application's loop to log, as the package logs
nothing. The same goes for a handler that throws after its lease has run out, and its task was removed.

## Leases
When a worker takes a task, it has the task's `leaseSeconds` to finish it. If the worker stops partway through (it's
killed, or its machine dies), the next worker for that task's queue to call `runNext()` after the lease has run out
removes the task, as it may have been partly done, so it isn't run twice. A worker only removes the expired tasks of
its own queues, one by one, each with the tasks that depend on it and can't continue without it
(`DependencyFailurePolicy::REMOVE`), whatever queue they're in. Those that can continue (`CONTINUE`) are left in the
queue, to run.

An expired task in a queue that no worker runs is never removed by a worker. `TaskQueue::removeAllExpired()` removes a
queue's expired tasks, and returns them, in the same way, e.g. from a scheduled job, for a queue whose workers have all
been stopped:

```php
// $store is your TaskStore.
$expired = $store->getQueue('retired-queue')->removeAllExpired();
assert($expired->isEmpty());
```

It then throws `ExceptionTasksExpired`, rather than running a task. Its `getExpiredTasks()` is an
`ExpiredTaskCollection`, of an `ExpiredTask` for each: `getTask()` is the task whose lease ran out, and
`getDependents()` the tasks removed because of it. Each can be put back with its dependents, if it's safe to run
again: `$store->enqueue($expired->getTask(), ...$expired->getDependents()->toArray())`.

So give each task a lease comfortably longer than it takes, and have the handler of a task that can take a long time
extend its lease.

A handler extends its task's lease as it goes, to a number of seconds from now, with `$task->extendLease()`. Like
`release()`, only the task a worker gives its handler can do this, and it throws the same exceptions in the same
cases (see [Handing a task back](#handing-a-task-back)): a lease that has already run out can't be extended.

```php
use Programster\PgsqlTaskQueue\Collections\TaskQueueCollection;
use Programster\PgsqlTaskQueue\Task;
use Programster\PgsqlTaskQueue\TaskHandlerInterface;
use Programster\PgsqlTaskQueue\Worker;

// $store is your TaskStore.
final class LongExportHandler implements TaskHandlerInterface
{
    public function getType() : string
    {
        return 'long-export';
    }


    public function handle(Task $task) : void
    {
        foreach ([1, 2, 3] as $page)
        {
            // ... export a page, then make sure there's time for the next.
            $task->extendLease(300);
        }
    }
}

$exports = $store->getQueue('exports');
$exports->addTask('long-export', []);
assert((new Worker(new TaskQueueCollection($exports), new LongExportHandler()))->runNext());
```
