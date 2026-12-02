# Upgrading

## 1.0.0-alpha8
A breaking release: what was `TaskQueue` is now `TaskStore`, and a `TaskQueue` is now one of its queues, an object
rather than a name. Running tasks can be handed back to the queue, and it needs PHP 8.3 or later.

- **Needs PHP 8.3 or later**, as PHP 8.2 doesn't free a store along with its connection.
- **The collections and enums have moved into namespaces of their own:** `TaskCollection`, `TaskIdCollection` and
  `ExpiredTaskCollection` are now in `Programster\PgsqlTaskQueue\Collections` (as is the new `TaskQueueCollection`),
  and `DependencyFailurePolicy` and `TaskStatus` in `Programster\PgsqlTaskQueue\Enums`. Update their `use`
  statements, e.g. `use Programster\PgsqlTaskQueue\Collections\TaskCollection;`.
- **`TaskQueue` is renamed `TaskStore`**, with the same methods: `createTables()`, `getCreateTablesSql()`,
  `enqueue()`, `enqueueAll()`, `fetch()`, `fetchGroup()`, `fetchWithData()`, `delete()` and `reprioritise()`.
  Rename it wherever it's used.
- **`extendLease()` has moved onto the task:** call `$task->extendLease($seconds)` on the task the handler is given,
  rather than `$queue->extendLease($task, $seconds)`. Only that task can extend its lease: a copy of it, such as one
  fetched from the store, or the task once it's been released, throws the new `ExceptionClaimNotHeld`. A lease that
  has already run out can no longer be extended: it throws the new `ExceptionLeaseExpired`, where before it succeeded
  if the task hadn't been removed yet. A task that's gone throws `ExceptionTaskNotFound`, as before.
- **Adds `$task->release($delaySeconds = 0)`**, for a handler to hand its running task back to the queue unchanged
  (the same ID, place, priority, data, group and dependencies), to be taken again once the delay is up, e.g. to stop
  gracefully, or back off. It throws `ExceptionClaimNotHeld`, `ExceptionLeaseExpired` or `ExceptionTaskNotFound` in
  the same cases as `extendLease()`. See [Handing a task back](workers.md#handing-a-task-back).
- **A handler that throws after releasing its task** leaves it in the queue, and `runNext()` throws what the handler
  threw, unchanged, rather than an `ExceptionTaskFailed`. So catch `Throwable` in the worker's loop too, to log it.
- **There's one store for each connection.** Its constructor is private: get it with
  `TaskStore::getInstance($connection, $clock, $schema)`, which takes what the constructor did, and gives the same
  store for the same connection object and schema every time. Asking for it again with another clock throws
  `InvalidArgumentException`. Get it with the connection the application's own code uses (e.g. from its services
  factory), so the tasks it adds join its transactions. A worker process gets its own, on a connection of its own.
- **Queues are objects.** `TaskStore::getQueue($name)` gives a queue (a new `TaskQueue`), the same object for the same
  name every time, and `getDefaultQueue()` gives the default queue, named `default` (`TaskStore::DEFAULT_QUEUE`).
- **`Task::create()` takes a `TaskQueue`, or null**, rather than a queue's name. A task given no queue goes in the
  default queue of the store it's enqueued in. `Task::getQueue()` returns its `TaskQueue`, rather than a name, and
  throws `LogicException` for a task created without one that hasn't been enqueued yet.
- **`TaskQueue::addTask()`** creates a task in the queue and adds it straight away.
- **`enqueue()` rejects a task whose queue is another store's** (another connection's or schema's), with
  `InvalidArgumentException`, and adds nothing.
- **Task types and queue names have a stricter rule:** 1 to 200 letters, digits, `_`, `-`, `.` or `:`, starting with
  a letter or digit, with no spaces. They're case-sensitive. A type that breaks it (e.g. `send email`, or one starting
  with `_`) now throws `InvalidArgumentException` in `Task::create()`, where it was accepted before. Group names keep
  the old rule.
- **A `Worker` is given a `TaskQueueCollection`** of the queues to take tasks from, rather than the store and a list of
  names. It throws `InvalidArgumentException` for no queues, the same queue twice, or queues of different stores, as
  well as for no handlers, two for the same type, or a handler whose type breaks the rule for task types.
- **Times are Unix timestamps (UTC, in whole seconds), as ints**, rather than `DateTimeImmutable`s.
  `Task::create()`'s and `TaskQueue::addTask()`'s `notBefore` is an `int` (e.g. `time() + 600`), defaulting to 0,
  for straight away, and a negative one throws `InvalidArgumentException`. `getCreatedAt()` returns an `int`, and
  `getAvailableAt()` an `int` that's never null: 0 for a task created to run straight away. The clock given to
  `TaskStore::getInstance()` is still a PSR-20 `ClockInterface`.
- **A worker only removes the expired tasks of its own queues**, rather than every queue's. Their dependents are still
  removed with them (or released), whatever queue they're in. An expired task in a queue that no worker runs is no
  longer removed by another queue's worker: run that queue's `removeAllExpired()` instead.

A new `claim_token` column records each worker's claim on its task. `createTables()` creates it in new tables, but
doesn't add it to existing ones, so add it in a migration, before the new version runs (with `task_queue` replaced by
the schema, if you use another):

```sql
ALTER TABLE task_queue.task ADD COLUMN claim_token TEXT NULL;
```

The task table's `available_at`, `lease_expires_at` and `created_at` columns are now `BIGINT` Unix timestamps, rather
than `TIMESTAMPTZ`s. Convert them in the same migration. This rounds the earliest time each task may run, and each
lease's end, up to the next whole second, so no task runs early and no lease is cut short, and each created time down,
as a Unix timestamp does. It rewrites the table, which is locked while it runs.

```sql
ALTER TABLE task_queue.task
    ALTER COLUMN available_at TYPE BIGINT USING ceil(extract(epoch FROM available_at))::bigint,
    ALTER COLUMN lease_expires_at TYPE BIGINT USING ceil(extract(epoch FROM lease_expires_at))::bigint,
    ALTER COLUMN created_at TYPE BIGINT USING floor(extract(epoch FROM created_at))::bigint;
```

PostgreSQL rebuilds the indexes that use `lease_expires_at` itself, and none of the columns has a default, so nothing
else needs changing. The tasks already queued keep their real times, while a new task given no `notBefore` is stored
with 0.

A task a worker of the old version is running has no claim token, so stop every worker before upgrading.

A task already queued whose queue name breaks the new rule throws `InvalidArgumentException` when the store reads it,
and one whose type breaks it can never be run, as no worker accepts a handler for that type. This lists them, to
rename or delete before upgrading:

```sql
SELECT id, queue, type FROM task_queue.task
WHERE queue !~ '^[A-Za-z0-9][A-Za-z0-9_.:-]{0,199}$'
    OR type !~ '^[A-Za-z0-9][A-Za-z0-9_.:-]{0,199}$';
```

Before:

```text
TaskQueue::createTables($connection);
$queue = new TaskQueue($connection);
$queue->enqueue(Task::create('send-email', $data, queue: 'emails'));
$worker = new Worker($queue, ['emails'], new SendEmailHandler());
```

After:

```text
TaskStore::createTables($connection);
$store = TaskStore::getInstance($connection); // The same store for the same connection, every time.
$emails = $store->getQueue('emails');
$store->enqueue(Task::create('send-email', $data, $emails)); // Or $emails->addTask('send-email', $data).
$worker = new Worker(new TaskQueueCollection($emails), new SendEmailHandler());
```

## 1.0.0-alpha7
- Adds `TaskQueue::reprioritise($task, $priority)`, to change the priority of a task that no worker has taken yet. Only
  its priority changes: it keeps its ID, data, group, dependencies and created time, so it keeps its place by age among
  the tasks of its new priority. It returns the task as it is now. See
  [Changing a task's priority](looking-after-the-queue.md#changing-a-tasks-priority).
- Adds `Exceptions\ExceptionTaskAlreadyRunning`, which `reprioritise()` throws for a task a worker has already taken.
  A task that's no longer in the queue throws `ExceptionTaskNotFound`, as elsewhere.
- Nothing to change when upgrading.

## 1.0.0-alpha6
- No longer needs `ramsey/uuid` (or, through it, `ramsey/collection` and `brick/math`). Task IDs are generated with
  `programster/pgsql-lib`'s `PgsqlLib::generateUuid()` instead, so it now needs `programster/pgsql-lib` 3.2 or later.
- Needs `programster/collections` 4.0, rather than 3.x. Nothing changes for the collections this package gives you
  (`TaskCollection`, `TaskIdCollection` and `ExpiredTaskCollection`), but if your application uses
  `programster/collections` maps of its own, see its upgrade notes.
- `TaskIdCollection` (and `TaskQueue::fetch()`) only accept an ID in its usual form, e.g.
  `019a8f2e-5c1b-7d3a-9e4f-0b6c2d8a1f37`, in either case. Before, an ID in braces or with a `urn:uuid:` prefix was
  accepted, and then never matched a task.

## 1.0.0-alpha4
- Fixes `fetchWithData($type, [])`, which didn't find the tasks of the type whose data is empty, or a list (as `{}`,
  which it looked for, isn't contained in a list). An empty array now matches every task of the type, as documented.
  Nothing to change when upgrading.

## 1.0.0-alpha3
- Adds `TaskQueue::fetchWithData($type, $data)`, to find tasks by what their data contains (JSONB containment).
- Adds a GIN index on the tasks' data, which `TaskQueue::createTables()` adds to existing tables (it creates only what
  doesn't exist). If you use `getCreateTablesSql()` in your own migrations, add a migration that runs it again, or just
  the new `CREATE INDEX IF NOT EXISTS task_data_idx ...` statement.

## 1.0.0-alpha2
A rewrite, cutting the package down to its one job: scheduling tasks, which may depend on others, for workers to take
and run. It has 9 public classes instead of 26. There's no upgrade path for alpha1's tables: drop the `task_queue`
schema (or your own), and create the new tables with `TaskQueue::createTables()`.

- **One `Task` class** replaces `TaskInterface`, `NewTask`, `QueuedTask` and `TaskOptions`. Create one with
  `Task::create($type, $data, ...)`, where the data is any `JsonSerializable` or array, given back to the handler as an
  array. Its dependencies are a `TaskCollection`, or a `TaskIdCollection` of their IDs (`dependsOn:`).
- **IDs are UUID v7s** (strings), not integers.
- **Groups replace batches:** a task's `group` is any name, e.g. a UUID, and `fetchGroup()` returns those left.
- **A handled task is removed,** rather than kept with its result. Keeping a history is up to the application.
- **No retries, deferral, deduplication or logging.** When a handler throws, the task is removed, with its dependents
  (unless they're set to `DependencyFailurePolicy::CONTINUE`), and `Worker::runNext()` throws `ExceptionTaskFailed`
  with them all, so they can be enqueued again as they are.
- **A task whose lease runs out is removed,** with its dependents, the next time a worker calls `runNext()`, which
  then throws `ExceptionTasksExpired`, with an `ExpiredTask` for each. This replaces `InterruptedTaskPolicy`.
- **The worker has no loop:** `Worker::run()`, its stop conditions, signal handling and logger are gone. Call
  `runNext()` and `waitForTask()` in a loop of your own (see [Workers](workers.md)).
- **No migrations:** `TaskQueueSchema::migrate()` is replaced by `TaskQueue::createTables()`, or
  `TaskQueue::getCreateTablesSql()` for your own migrations. The package no longer needs
  `programster/pgsql-migrations` or `psr/log`, and now needs `ramsey/uuid`.
- **Enqueueing:** `enqueue(Task ...)` or `enqueueAll(TaskCollection)`, both atomic.

## 1.0.0-alpha1
The first release, as an alpha, so anything may still change before 1.0.0.
