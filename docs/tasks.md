# Tasks

- [Creating a task](#creating-a-task)
- [Queues](#queues)
- [Dependencies](#dependencies)
- [Dependencies across queues](#dependencies-across-queues)
- [When a dependency fails](#when-a-dependency-fails)
- [Groups](#groups)
- [Handlers](#handlers)

## Creating a task
Tasks are kept in a `TaskStore`, whose tables are in PostgreSQL. There's one store for each connection, from
`TaskStore::getInstance()`: get it with the connection the application's own code uses (e.g. from its services
factory), so the tasks it adds join the application's transactions, and in a worker process, with the worker's own
connection.

A task is a type (which decides which handler runs
it), its data, and where and when it runs. Its data is any `JsonSerializable`, or an array. It's stored as JSONB, and
given back to the handler as an array (so an object's keys may come back in another order). Everything is checked when
the task is created, so a mistake throws on that line:

```php
use Programster\PgsqlLib\PgSqlConnection;
use Programster\PgsqlTaskQueue\Task;
use Programster\PgsqlTaskQueue\TaskStore;

$connection = PgSqlConnection::create('localhost', 'app', 'app', 'secret');
TaskStore::createTables($connection);
$store = TaskStore::getInstance($connection);

$task = Task::create(
    'send-email',
    ['to' => 'jo@example.com', 'template' => 'welcome'],
    $store->getQueue('emails'),     // Workers take tasks from the queues they're given.
    priority: 10,                   // Higher goes first, then the oldest. Defaults to 0.
    notBefore: time() + 600,        // The earliest it may run, as a Unix timestamp. Defaults to 0, straight away.
    leaseSeconds: 60                // How long a worker has to finish it. Defaults to 300.
);
```

A task's type, like a queue's name, is 1 to 200 letters, digits, `_`, `-`, `.` or `:`, starting with a letter or
digit, with no spaces. Both are case-sensitive (`Emails` and `emails` are two queues), so camelCase (`sendEmail`) and
snake_case (`send_email`) are both fine. A group's name is looser: anything
of up to 200 characters that isn't empty or only whitespace, with no null bytes.

```php
use Programster\PgsqlTaskQueue\Task;

// Throws InvalidArgumentException
Task::create('send email', []);
```

A task made with `Task::create()` isn't queued yet. `TaskStore::enqueue()` adds it, and returns the tasks as they
were added, with an ID (a UUID v7), a status (`TaskStatus::BLOCKED`, `WAITING` or `RUNNING`) and a created time. Every
time is a Unix timestamp (UTC, in whole seconds), as an `int`: `getCreatedAt()` is when it was added, by the store's
clock, and `getAvailableAt()` the earliest it may run, or 0 for straight away.

```php
use Programster\PgsqlTaskQueue\Enums\TaskStatus;

// $store is your TaskStore, and $task the task created above.
$added = $store->enqueue($task)->first();
assert($added->isQueued() && $added->getStatus() === TaskStatus::WAITING);
```

A task's priority can still be changed until a worker takes it, with `TaskStore::reprioritise()` (see
[Changing a task's priority](looking-after-the-queue.md#changing-a-tasks-priority)).

## Queues
Each task is in a queue, and each worker takes tasks only from the queues it's given (see [Workers](workers.md)),
e.g. so that slow exports never hold up emails. A queue is just a name: there's nothing to create.
`TaskStore::getQueue()` gives a store's queue by its name, always the same object for the same name, so queues can be
compared with `===`. A task holds its queue, and so its store.

A task created without a queue goes in the store's default queue (`TaskStore::getDefaultQueue()`, named `default`)
when it's enqueued. An application with only one queue never needs to name it. With several queues, giving each task
its queue is the application's responsibility: one that's forgotten goes in the default queue, where only a worker
given the default queue will run it.

```php
use Programster\PgsqlTaskQueue\Task;

// $store is your TaskStore.
$plain = $store->enqueue(Task::create('send-email', ['to' => 'sam@example.com']))->first();
assert($plain->getQueue() === $store->getDefaultQueue());
```

`TaskQueue::addTask()` creates a task in that queue and adds it straight away, as `Task::create()` and then
`enqueue()` would, taking the same options:

```php
// $store is your TaskStore.
$exports = $store->getQueue('exports');
$export = $exports->addTask('export-members', ['format' => 'csv'], priority: 5);
assert($export->getQueue() === $exports && $export->isQueued());
```

`enqueue()` takes tasks of any of the store's queues together (each goes in its own queue), so tasks for several
queues can be added in one atomic operation. A task whose queue is another store's (another connection's, or another
schema's) is rejected (`InvalidArgumentException`), and nothing is added.

## Dependencies
A task can depend on others, given as a `TaskCollection` (or their IDs, as a `TaskIdCollection`, below). It only
runs once they've all finished. When you're creating a task and the tasks it depends on together, enqueue them all in
one call, `enqueue()` with the tasks, or `enqueueAll()` with a `TaskCollection`. That's one atomic operation: each
task is added after the ones it depends on, whatever order they're given in, and if any can't be added, none are.

```php
use Programster\PgsqlTaskQueue\Collections\TaskCollection;
use Programster\PgsqlTaskQueue\Enums\TaskStatus;
use Programster\PgsqlTaskQueue\Task;

// $store is your TaskStore.
$export = Task::create('export-members', ['format' => 'csv']);
$upload = Task::create('upload-file', ['to' => 's3'], dependsOn: new TaskCollection($export));
$added = $store->enqueueAll(new TaskCollection($upload, $export));
assert($added->get(0)->getStatus() === TaskStatus::BLOCKED);
```

A task can also depend on tasks already in the queue, enqueued in an earlier call, by giving the tasks, or just their
IDs, in a `TaskIdCollection` (which rejects anything that isn't a UUID where it's created). `addTask()` can only do
this, as it adds one task: a worker can take and finish a task at any moment, so to add a task with the tasks it
depends on, create them all, and add them together with `enqueue()`, so they can't finish first.

```php
use Programster\PgsqlTaskQueue\Collections\TaskIdCollection;
use Programster\PgsqlTaskQueue\Task;

// $store is your TaskStore, and $added the tasks enqueued above.
$exportId = $added->get(1)->getId();
$email = Task::create('email-export', [], dependsOn: new TaskIdCollection($exportId));
$store->enqueue($email);
```

Each one's existence is checked (and it's held so it can't finish in the meantime), and if one's gone (e.g. it has
already finished, and been removed), nothing is added:

```php
use Programster\PgsqlTaskQueue\Collections\TaskCollection;
use Programster\PgsqlTaskQueue\Task;

// Throws ExceptionTaskNotFound
// $store is your TaskStore, and $added the tasks enqueued above.
$store->delete($added->get(1));
$store->enqueue(Task::create('notify-admin', [], dependsOn: new TaskCollection($added->get(1))));
```

A cycle can't be built, as a task can only be given dependencies that already exist when it's created.

## Dependencies across queues
A task can depend on tasks in other queues of its store, but it's generally a bad idea:

- **The wrong worker hears about it.** When a task fails, or its lease runs out, the tasks removed with it are reported
  to whichever worker found the failure or the expiry, which may be a worker for another queue, with handlers and
  error handling for other kinds of task. A queue's own workers never hear that its task was removed.
- **Queues can no longer be managed on their own.** A queue's tasks then wait for, and are removed with, another
  queue's, so pausing, draining or emptying one queue affects the other, and neither can be understood on its own.

So keep a chain of dependent tasks in one queue. Where a task in another queue has to follow on, have the handler of
the chain's last task add it to the other queue itself, once its work is done, so nothing in another queue depends on
it:

```php
use Programster\PgsqlTaskQueue\Collections\TaskQueueCollection;
use Programster\PgsqlTaskQueue\Task;
use Programster\PgsqlTaskQueue\TaskHandlerInterface;
use Programster\PgsqlTaskQueue\TaskQueue;
use Programster\PgsqlTaskQueue\Worker;

// $store is your TaskStore.
final class RunExportHandler implements TaskHandlerInterface
{
    private TaskQueue $m_emails;


    public function __construct(TaskQueue $emails)
    {
        $this->m_emails = $emails;
    }


    public function getType() : string
    {
        return 'runExport';
    }


    public function handle(Task $task) : void
    {
        $exportId = $task->getData()['exportId'];
        // ... run the export, then ask for the email about it.
        $this->m_emails->addTask('sendExportEmail', ['exportId' => $exportId]);
    }
}

$emails = $store->getQueue('emails');
$store->getQueue('exports')->addTask('runExport', ['exportId' => 7]);
$exportWorker = new Worker(new TaskQueueCollection($store->getQueue('exports')), new RunExportHandler($emails));
assert($exportWorker->runNext());
assert($store->fetchWithData('sendExportEmail', ['exportId' => 7])->first()->getQueue() === $emails);
```

The links are kept whatever their queues, so the dependents of a task that fails, expires or is deleted are always
removed (or released, as their policies say) automatically, whatever queue they're in:

```php
use Programster\PgsqlTaskQueue\Collections\TaskCollection;
use Programster\PgsqlTaskQueue\Task;

// $store is your TaskStore.
$build = Task::create('build-report', [], $store->getQueue('reports'));
$send = Task::create('send-report', [], $store->getQueue('emails'), dependsOn: new TaskCollection($build));
[$addedBuild, $addedSend] = $store->enqueue($build, $send)->toArray();
$removed = $store->delete($addedBuild);
assert($removed->first()->getId() === $addedSend->getId());
```

## When a dependency fails
Each task chooses what happens to it when a task it depends on fails, with its `onDependencyFailure`:

- **`DependencyFailurePolicy::REMOVE`** (the default): it's removed too, and the tasks depending on it follow their
  own policies in turn. It's included in the worker's `ExceptionTaskFailed`, to put back if wanted.
- **`DependencyFailurePolicy::CONTINUE`:** the failure counts as that dependency having finished, for a task that only
  needed the other to run first, not to succeed (e.g. a clean-up).

```php
use Programster\PgsqlTaskQueue\Collections\TaskCollection;
use Programster\PgsqlTaskQueue\Enums\DependencyFailurePolicy;
use Programster\PgsqlTaskQueue\Task;

// $store is your TaskStore.
$build = Task::create('build-report', []);

$cleanUp = Task::create(
    'delete-temporary-files',
    [],
    onDependencyFailure: DependencyFailurePolicy::CONTINUE,
    dependsOn: new TaskCollection($build)
);

$store->enqueue($build, $cleanUp);
```

## Groups
A group is any name shared by several tasks, e.g. a UUID for one test run. `fetchGroup()` returns those still in the
queue, so an empty group means they've all been handled (or removed).

```php
use Programster\PgsqlTaskQueue\Task;

// $store is your TaskStore.
$run = 'run-0190a1b2';
$store->enqueue(Task::create('run-test', ['file' => 'LoginTest.php'], group: $run));
assert($store->fetchGroup($run)->count() === 1);
```

## Handlers
A handler runs one type of task. It returns when it's done, or throws if it failed. A task that's handled is removed
from the queue, so keeping a record of what was done (or making a task safe to run twice) is up to the handler.

```php
use Programster\PgsqlTaskQueue\Task;
use Programster\PgsqlTaskQueue\TaskHandlerInterface;

final class ExportMembersHandler implements TaskHandlerInterface
{
    public function getType() : string
    {
        return 'export-members';
    }


    public function handle(Task $task) : void
    {
        $format = $task->getData()['format'];
        // ... export them.
    }
}
```
