# Looking after the queue

- [Creating the tables](#creating-the-tables)
- [Adding tasks in your own transaction](#adding-tasks-in-your-own-transaction)
- [Reading and cancelling tasks](#reading-and-cancelling-tasks)
- [Changing a task's priority](#changing-a-tasks-priority)
- [Finding tasks by their data](#finding-tasks-by-their-data)

## Creating the tables
The queue's tables go in a schema of their own (`task_queue`, unless you give another), so they never clash with
yours. The package has no migrations of its own. Either let it create them, if they don't exist, e.g. when the
application starts:

```php
use Programster\PgsqlLib\PgSqlConnection;
use Programster\PgsqlTaskQueue\TaskStore;

$connection = PgSqlConnection::create('localhost', 'app', 'app', 'secret');
TaskStore::createTables($connection);
TaskStore::createTables($connection); // Safe to run again.
```

Or put its SQL in your own migrations:

```php
use Programster\PgsqlTaskQueue\TaskStore;

$sql = TaskStore::getCreateTablesSql('jobs');
assert(str_contains($sql, 'CREATE TABLE IF NOT EXISTS "jobs".task ('));
```

A store in another schema is given it too: `TaskStore::getInstance($connection, null, 'jobs')`. Every queue of a
store is in its tables, so a queue needs nothing creating. The tables only hold tasks still to run: a task is removed
once it's handled, or has failed, so they stay small, and there's nothing to clear out.

## Adding tasks in your own transaction
If the connection is already in a transaction, the tasks are added in a savepoint within it, so they're only kept if
it's committed, e.g. a welcome email is only sent for a member who was saved:

```php
use Programster\PgsqlTaskQueue\Task;
use Programster\PgsqlTaskQueue\TaskStore;

// $connection is your PgSqlConnection.
$store = TaskStore::getInstance($connection);
$connection->query('BEGIN');
// ... save the member.
$store->enqueue(Task::create('send-welcome-email', ['memberId' => 42], group: 'member-42'));
$connection->query('ROLLBACK');
assert($store->fetchGroup('member-42')->count() === 0);
```

## Reading and cancelling tasks
A store's `fetch()` returns a task by its ID, as it is now (throwing `ExceptionTaskNotFound` once it's gone), and
`fetchGroup()` the tasks still in a group, whatever their queues. `delete()` cancels a task as if it had failed: the
tasks depending on it follow their `DependencyFailurePolicy`, and those removed with it are returned.

```php
use Programster\PgsqlTaskQueue\Enums\TaskStatus;
use Programster\PgsqlTaskQueue\Task;

// $store is your TaskStore.
$report = $store->enqueue(Task::create('build-report', [], group: 'monthly'))->first();
assert($store->fetch($report->getId())->getStatus() === TaskStatus::WAITING);
$removed = $store->delete($report);
assert($removed->count() === 0 && $store->fetchGroup('monthly')->count() === 0);
```

## Changing a task's priority
`reprioritise()` changes the priority of a task that no worker has taken yet (it's `WAITING`, or `BLOCKED` by its
dependencies), e.g. to move a member's tasks up once they've paid. Only its priority changes, in one atomic `UPDATE`:
it keeps its ID, data, group, dependencies and created time, so among the tasks of its new priority it keeps its place
by age (a task raised to the top priority goes ahead of newer tasks already there, and behind older ones). Deleting it
and enqueueing it again instead would give it a new ID and put it at the back. It returns the task as it is now, as a
`Task` is readonly, so the one given still has its old priority.

```php
use Programster\PgsqlTaskQueue\Exceptions\ExceptionTaskAlreadyRunning;
use Programster\PgsqlTaskQueue\Exceptions\ExceptionTaskNotFound;
use Programster\PgsqlTaskQueue\Task;

// $store is your TaskStore.
$free = 0;
$paid = 10;
$store->enqueue(Task::create('transcribe', ['memberId' => 7, 'meetingId' => 1], priority: $free));
$store->enqueue(Task::create('transcribe', ['memberId' => 8, 'meetingId' => 2], priority: $paid));

// Member 7 subscribes, so their tasks that are still waiting move up, ahead of member 8's, which is newer.
foreach ($store->fetchWithData('transcribe', ['memberId' => 7]) as $task)
{
    try
    {
        $store->reprioritise($task, $paid);
    }
    catch (ExceptionTaskAlreadyRunning | ExceptionTaskNotFound)
    {
        // A worker took it (or finished it) after it was fetched, so its priority no longer matters.
    }
}

assert($store->fetchWithData('transcribe', ['memberId' => 7])->first()->getPriority() === $paid);
```

A task that a worker has already taken can't be reprioritised: it throws `ExceptionTaskAlreadyRunning`, and changes
nothing. A worker can take a task at any moment between it being fetched and `reprioritise()` being called, so be
ready for that, as above. A task that's no longer in the queue (it's been handled, has failed or was deleted) throws
`ExceptionTaskNotFound`, and a priority that doesn't fit in 32 bits throws `InvalidArgumentException`, as in
`Task::create()`. Each task is changed on its own, so if one throws, those before it have still been changed.

Changing a priority doesn't wake idle workers, as it never makes a task ready to run: a worker only waits when none of
the tasks it could take are ready.

## Finding tasks by their data
`fetchWithData()` returns the tasks of a type whose data contains what's given, using PostgreSQL's JSONB
containment (`@>`, with a GIN index): each key given must be in the task's data with the same value (and the same type,
so `12` doesn't match `"12"`), and nested objects and lists only need to contain what's given. It's useful for
avoiding duplicates, e.g. not queueing a reminder that's already waiting:

```php
use Programster\PgsqlTaskQueue\Task;

// $store is your TaskStore.
$reminder = ['memberId' => 42, 'template' => 'renewal'];
$store->enqueue(Task::create('send-reminder', $reminder));
$isWaiting = !$store->fetchWithData('send-reminder', ['memberId' => 42])->isEmpty();
assert($isWaiting);
assert($store->fetchWithData('send-reminder', [])->count() === 1); // Every task of the type.
```

Checking and then enqueueing aren't one atomic step, so if several processes could queue the same thing at once, make
only one of them do it (e.g. one scheduler), or hold a lock of your own around both.

