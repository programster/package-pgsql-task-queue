<?php

/*
 * Tests of a store's queues (TaskStore::getQueue(), TaskQueue): the default queue, adding tasks to a queue, tasks in
 * several queues, and workers dealing only with their own queues, including their expired tasks.
 */

use Programster\PgsqlTaskQueue\Exceptions\ExceptionTaskNotFound;
use Programster\PgsqlTaskQueue\Exceptions\ExceptionTasksExpired;
use Programster\PgsqlTaskQueue\ExpiredTask;
use Programster\PgsqlTaskQueue\Task;
use Programster\PgsqlTaskQueue\Collections\TaskCollection;
use Programster\PgsqlTaskQueue\Collections\TaskQueueCollection;
use Programster\PgsqlTaskQueue\Enums\TaskStatus;
use Programster\PgsqlTaskQueue\TaskStore;
use Programster\PgsqlTaskQueue\Testing\FakeClock;
use Programster\PgsqlTaskQueue\Testing\SmokeTest;
use Programster\PgsqlTaskQueue\Testing\TestDatabase;
use Programster\PgsqlTaskQueue\Testing\TestHandler;
use Programster\PgsqlTaskQueue\Worker;

/**
 * Create a store on the emptied test database.
 * @param FakeClock $clock
 * @return TaskStore
 */
function queuesTestCreateStore(FakeClock $clock) : TaskStore
{
    TestDatabase::reset();
    return TestDatabase::createStore($clock);
}


/** @var SmokeTest $smoke */

$getLabel = function (Task $task) : string {
    return TestHandler::getLabel($task);
};

$queueObjects = function () : void {
    $store = queuesTestCreateStore(new FakeClock());
    $emails = $store->getQueue('emails');

    assert($store->getQueue('emails') === $emails, "The same name gives the same queue.");
    assert($store->getQueue('exports') !== $emails, "Another name gives another queue.");
    assert($store->getDefaultQueue() === $store->getQueue('default'), "The default queue is the one named default.");
    SmokeTest::assertSame(TaskStore::DEFAULT_QUEUE, $store->getDefaultQueue()->getName(), "the default queue's name");
    SmokeTest::assertSame('emails', $emails->getName(), "its name");
    assert($emails->getStore() === $store, "It's the store's.");
    $otherStore = TestDatabase::createStore(new FakeClock());
    assert($otherStore->getQueue('emails') !== $emails, "Another store's queue of the same name isn't the same one.");

    // Names are case-sensitive, and camelCase and snake_case are both fine.
    assert($store->getQueue('Emails') !== $emails, "Emails and emails are two queues.");
    SmokeTest::assertSame('videoExports', $store->getQueue('videoExports')->getName(), "a camelCase name");
    SmokeTest::assertSame('video_exports', $store->getQueue('video_exports')->getName(), "a snake_case name");
    SmokeTest::assertSame('a1.b-c:d_E', $store->getQueue('a1.b-c:d_E')->getName(), "a name of every allowed kind");
    SmokeTest::assertSame(str_repeat('q', 200), $store->getQueue(str_repeat('q', 200))->getName(), "a long name");
    $badNames = ['', ' ', 'video exports', ' emails', '_emails', '-emails', '.emails', 'emails!', 'e/mails', "a\0b"];
    $badNames[] = str_repeat('q', 201);
    $badNames[] = 'émails';

    foreach ($badNames as $badName)
    {
        $getBadQueue = function () use ($store, $badName) : void {
            $store->getQueue($badName);
        };

        SmokeTest::expectException(\InvalidArgumentException::class, $getBadQueue, "A queue's name must be 1 to 200");
    }
};

$smoke->run("queues: a store gives the same queue for the same name, and rejects a bad name", $queueObjects);

$oneStorePerConnection = function () : void {
    $connection = TestDatabase::connect();
    $clock = new FakeClock();
    $store = TaskStore::getInstance($connection, $clock, TestDatabase::SCHEMA);
    assert(TaskStore::getInstance($connection, $clock, TestDatabase::SCHEMA) === $store, "The same connection's.");
    $otherSchema = TaskStore::getInstance($connection, $clock, 'task_queue_other');
    assert($otherSchema !== $store, "Another schema on the same connection has another store.");
    assert(TaskStore::getInstance($connection, $clock, 'task_queue_other') === $otherSchema, "Its own, each time.");
    $otherConnection = TaskStore::getInstance(TestDatabase::connect(), $clock, TestDatabase::SCHEMA);
    assert($otherConnection !== $store, "Another connection has another store.");

    // The default schema, and the system clock (null) each time, which isn't a clash.
    $systemClockStore = TaskStore::getInstance($connection);
    assert(TaskStore::getInstance($connection) === $systemClockStore, "The system clock both times.");
    assert($systemClockStore !== $store, "Another schema's store.");

    $clashes = [
        "the system clock, then a clock" => function () use ($connection) : void {
            TaskStore::getInstance($connection, new FakeClock());
        },
        "a clock, then the system clock" => function () use ($connection) : void {
            TaskStore::getInstance($connection, null, TestDatabase::SCHEMA);
        },
        "a clock, then another clock" => function () use ($connection) : void {
            TaskStore::getInstance($connection, new FakeClock(), TestDatabase::SCHEMA);
        },
    ];

    foreach ($clashes as $clash)
    {
        SmokeTest::expectException(\InvalidArgumentException::class, $clash, "the same clock object each time");
    }

    assert(TaskStore::getInstance($connection, $clock, TestDatabase::SCHEMA) === $store, "Still the same store.");
};

$smoke->run("queues: there's one store for each connection and schema, with one clock", $oneStorePerConnection);

$defaultQueue = function () : void {
    $store = queuesTestCreateStore(new FakeClock());
    $exports = $store->getQueue('exports');
    $withoutQueue = TestHandler::createTask('without');
    [$addedWithout, $addedExport] = $store->enqueue($withoutQueue, TestHandler::createTask('export', queue: $exports));

    assert($addedWithout->getQueue() === $store->getDefaultQueue(), "One created without a queue goes in the default.");
    assert($addedExport->getQueue() === $exports, "One created with a queue goes in it.");
    $getQueue = $withoutQueue->getQueue(...);
    SmokeTest::expectException(\LogicException::class, $getQueue, "default queue"); // The one given is unchanged.
    assert($store->fetch($addedExport->getId())->getQueue() === $exports, "A fetched task has the same queue object.");

    // The same task, with no queue, goes in the default queue of whichever store it's enqueued in.
    $otherStore = TestDatabase::createStore(new FakeClock());
    $addedToOther = $otherStore->enqueue($withoutQueue)->first();
    assert($addedToOther->getQueue() === $otherStore->getDefaultQueue(), "It goes in the other store's default.");
};

$smoke->run("queues: a task created without a queue goes in its store's default queue", $defaultQueue);

$anotherStoresQueue = function () : void {
    $store = queuesTestCreateStore(new FakeClock());
    $otherStore = TestDatabase::createStore(new FakeClock());
    $fine = TestHandler::createTask('fine', queue: $store->getQueue('emails'));
    $foreign = TestHandler::createTask('foreign', queue: $otherStore->getQueue('emails'));

    $enqueueForeign = function () use ($store, $fine, $foreign) : void {
        $store->enqueue($fine, $foreign);
    };

    SmokeTest::expectException(\InvalidArgumentException::class, $enqueueForeign, "Use one store for each connection");
    SmokeTest::assertSame(0, TestDatabase::countTasks(), "the tasks added, as none are when one is rejected");
};

$smoke->run("queues: a task whose queue is another store's is rejected, and nothing is added", $anotherStoresQueue);

$addTask = function () use ($getLabel) : void {
    $clock = new FakeClock();
    $store = queuesTestCreateStore($clock);
    $emails = $store->getQueue('emails');
    $data = ['label' => 'welcome', 'behaviour' => 'succeed', 'sleepMs' => 0];
    $welcome = $emails->addTask(TestHandler::TYPE, $data, priority: 4, group: 'run-1', leaseSeconds: 60);

    assert($welcome->isQueued() && $welcome->getQueue() === $emails, "It's added straight away, in the queue.");
    SmokeTest::assertSame(4, $welcome->getPriority(), "its priority");
    SmokeTest::assertSame('run-1', $welcome->getGroup(), "its group");
    SmokeTest::assertSame(60, $welcome->getLeaseSeconds(), "its lease");
    SmokeTest::assertSame('welcome', $getLabel($store->fetch($welcome->getId())), "its data, fetched");

    // It can depend on a task already in the queue.
    $data['label'] = 'reminder';
    $reminder = $emails->addTask(TestHandler::TYPE, $data, dependsOn: new TaskCollection($welcome));
    SmokeTest::assertSame([$welcome->getId()], $reminder->getDependsOnIds()->toArray(), "its dependency");
    SmokeTest::assertSame(TaskStatus::BLOCKED, $reminder->getStatus(), "its status");

    // But not on one that isn't queued, or has gone, when nothing is added.
    $notQueued = TestHandler::createTask('not queued', queue: $emails);

    $dependOnUnqueued = function () use ($emails, $notQueued) : void {
        $emails->addTask(TestHandler::TYPE, [], dependsOn: new TaskCollection($notQueued));
    };

    SmokeTest::expectException(\LogicException::class, $dependOnUnqueued, "Enqueue them together");
    $store->delete($reminder);

    $dependOnGone = function () use ($emails, $reminder) : void {
        $emails->addTask(TestHandler::TYPE, [], dependsOn: new TaskCollection($reminder));
    };

    SmokeTest::expectException(ExceptionTaskNotFound::class, $dependOnGone);
    SmokeTest::assertSame(1, TestDatabase::countTasks(), "the tasks left: just welcome");

    $badTask = function () use ($emails) : void {
        $emails->addTask('', []);
    };

    SmokeTest::expectException(\InvalidArgumentException::class, $badTask, "type");
};

$smoke->run("queues: addTask() creates a task in the queue and adds it at once", $addTask);

$acrossQueues = function () : void {
    $store = queuesTestCreateStore(new FakeClock());
    $exports = $store->getQueue('exports');
    $emails = $store->getQueue('emails');
    $export = TestHandler::createTask('export', queue: $exports);
    $email = TestHandler::createTask('email', queue: $emails, dependsOn: new TaskCollection($export));
    $gone = $store->enqueue(TestHandler::createTask('gone', queue: $emails))->first();
    $store->delete($gone);
    $onGone = TestHandler::createTask('on gone', queue: $exports, dependsOn: new TaskCollection($gone));

    // Together, atomically: one that can't be added means none are.
    $enqueueWithGone = function () use ($store, $email, $export, $onGone) : void {
        $store->enqueue($email, $export, $onGone);
    };

    SmokeTest::expectException(ExceptionTaskNotFound::class, $enqueueWithGone);
    SmokeTest::assertSame(0, TestDatabase::countTasks(), "the tasks added, as none are when one can't be");

    [$addedEmail, $addedExport] = $store->enqueue($email, $export)->toArray();
    assert($addedEmail->getQueue() === $emails && $addedExport->getQueue() === $exports, "Each is in its own queue.");
    SmokeTest::assertSame([$addedExport->getId()], $addedEmail->getDependsOnIds()->toArray(), "the link across them");

    // A worker for one queue runs only its own tasks, and the other's dependent once its dependency has finished.
    $handler = new TestHandler(TestDatabase::get());
    $emailWorker = new Worker(new TaskQueueCollection($emails), $handler);
    SmokeTest::assertSame(false, $emailWorker->runNext(), "whether the emails worker ran the blocked email");
    $exportWorker = new Worker(new TaskQueueCollection($exports), $handler);
    SmokeTest::assertSame(true, $exportWorker->runNext(), "whether the exports worker ran the export");
    SmokeTest::assertSame(false, $exportWorker->runNext(), "whether it ran anything else");
    SmokeTest::assertSame(true, $emailWorker->runNext(), "whether the emails worker then ran the email");
    SmokeTest::assertSame(['export', 'email'], $handler->getHandled(), "what ran");
};

$smoke->run("queues: tasks in several queues can be added together, atomically, and linked", $acrossQueues);

$severalQueues = function () : void {
    $store = queuesTestCreateStore(new FakeClock());
    $urgent = $store->getQueue('urgent');
    $normal = $store->getQueue('normal');
    $low = TestHandler::createTask('normal low', queue: $normal);
    $high = TestHandler::createTask('normal high', queue: $normal, priority: 5);
    $urgentTask = TestHandler::createTask('urgent', queue: $urgent, priority: 9);
    $elsewhere = TestHandler::createTask('elsewhere', queue: $store->getQueue('elsewhere'), priority: 99);
    $store->enqueue($low, $high, $urgentTask, $elsewhere);
    $handler = new TestHandler(TestDatabase::get());
    $worker = new Worker(new TaskQueueCollection($normal, $urgent), $handler);

    while ($worker->runNext())
    {
        // Every task in its queues.
    }

    SmokeTest::assertSame(['urgent', 'normal high', 'normal low'], $handler->getHandled(), "what ran, by priority");
    SmokeTest::assertSame(1, TestDatabase::countTasks(), "the tasks left: the one in another queue");
};

$smoke->run("queues: a worker takes tasks from all its queues, by priority across them", $severalQueues);

$ownExpiredOnly = function () use ($getLabel) : void {
    $clock = new FakeClock();
    $store = queuesTestCreateStore($clock);
    $emails = $store->getQueue('emails');
    $exports = $store->getQueue('exports');
    $email = TestHandler::createTask('email', queue: $emails, leaseSeconds: 60);
    $notify = TestHandler::createTask('notify', queue: $exports, dependsOn: new TaskCollection($email));
    $export = TestHandler::createTask('export', queue: $exports, leaseSeconds: 60);
    $store->enqueue($email, $notify, $export);

    // As if a worker for each queue claimed its task, and stopped, without saying how it went.
    $tables = $store->getTaskTable();
    $tables->claimNext(['emails'], [TestHandler::TYPE], 'gone');
    $tables->claimNext(['exports'], [TestHandler::TYPE], 'gone too');
    $clock->advance(61);
    $handler = new TestHandler(TestDatabase::get());
    $emailWorker = new Worker(new TaskQueueCollection($emails), $handler);

    try
    {
        $emailWorker->runNext();
        throw new \Exception("The emails worker should have thrown its queue's expired task.");
    }
    catch (ExceptionTasksExpired $expiry)
    {
        $expiredTasks = $expiry->getExpiredTasks();
    }

    SmokeTest::assertSame(1, $expiredTasks->count(), "the expired tasks the emails worker removed");
    $expiredEmail = $expiredTasks->first();
    SmokeTest::assertSame('email', $getLabel($expiredEmail->getTask()), "its expired task");

    // Its dependent in the other queue is removed with it, and reported to the worker that found it.
    SmokeTest::assertSame(['notify'], $expiredEmail->getDependents()->map($getLabel), "those removed with it");
    SmokeTest::assertSame(1, TestDatabase::countTasks(), "the tasks left: the other queue's expired export");

    // The other queue's expired task is left, for its own workers, or its queue, to remove.
    $getExpiredLabel = function (ExpiredTask $expired) use ($getLabel) : string {
        return $getLabel($expired->getTask());
    };

    $exportsExpired = $exports->removeAllExpired()->map($getExpiredLabel);
    SmokeTest::assertSame(['export'], $exportsExpired, "the exports queue's expired tasks");
    SmokeTest::assertSame(0, $exports->removeAllExpired()->count(), "its expired tasks, once removed");
    SmokeTest::assertSame(0, TestDatabase::countTasks(), "the tasks left");

    // Put back as they were, each goes back in its own queue, with its link kept.
    $again = $store->enqueue($expiredEmail->getTask(), ...$expiredEmail->getDependents()->toArray());
    assert($again->get(0)->getQueue() === $emails && $again->get(1)->getQueue() === $exports, "Each in its queue.");
    SmokeTest::assertSame([$again->get(0)->getId()], $again->get(1)->getDependsOnIds()->toArray(), "the link");
};

$smoke->run("queues: a worker only removes its own queues' expired tasks, with their dependents", $ownExpiredOnly);
