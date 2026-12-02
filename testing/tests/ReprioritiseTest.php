<?php

/*
 * Tests of changing a task's priority (TaskStore::reprioritise()): where it then runs, what it keeps, and the tasks and
 * priorities it rejects where the mistake is made.
 */

use Programster\PgsqlTaskQueue\Enums\DependencyFailurePolicy;
use Programster\PgsqlTaskQueue\Exceptions\ExceptionTaskAlreadyRunning;
use Programster\PgsqlTaskQueue\Exceptions\ExceptionTaskNotFound;
use Programster\PgsqlTaskQueue\Task;
use Programster\PgsqlTaskQueue\Collections\TaskCollection;
use Programster\PgsqlTaskQueue\Collections\TaskQueueCollection;
use Programster\PgsqlTaskQueue\TaskStore;
use Programster\PgsqlTaskQueue\Enums\TaskStatus;
use Programster\PgsqlTaskQueue\Testing\FakeClock;
use Programster\PgsqlTaskQueue\Testing\SmokeTest;
use Programster\PgsqlTaskQueue\Testing\TestDatabase;
use Programster\PgsqlTaskQueue\Testing\TestHandler;
use Programster\PgsqlTaskQueue\Worker;

/** @var SmokeTest $smoke */

$getLabel = function (Task $task) : string {
    return TestHandler::getLabel($task);
};

$runsByNewPriority = function () use ($getLabel) : void {
    TestDatabase::reset();
    $store = TestDatabase::createStore(new FakeClock());
    $oldest = TestHandler::createTask('oldest');
    $high = TestHandler::createTask('high', priority: 10);
    $newerHigh = TestHandler::createTask('newer high', priority: 10);
    $middle = TestHandler::createTask('middle', priority: 5);
    [$addedOldest, $addedHigh] = $store->enqueue($oldest, $high, $newerHigh, $middle)->toArray();

    // Raised to the top priority, the oldest task goes before those already there, as it's older. Lowered, the high
    // one goes last.
    $raised = $store->reprioritise($addedOldest, 10);
    SmokeTest::assertSame(10, $raised->getPriority(), "the raised task's priority, as returned");
    SmokeTest::assertSame(0, $addedOldest->getPriority(), "the priority of the task given, which isn't changed");
    SmokeTest::assertSame(10, $store->fetch($addedOldest->getId())->getPriority(), "its priority, fetched");
    $lowered = $store->reprioritise($addedHigh, -1);
    SmokeTest::assertSame(-1, $lowered->getPriority(), "the lowered task's priority");

    $handler = new TestHandler(TestDatabase::get());
    $worker = new Worker(new TaskQueueCollection($store->getDefaultQueue()), $handler);

    while ($worker->runNext())
    {
        // Run them all.
    }

    $expected = ['oldest', 'newer high', 'middle', 'high'];
    SmokeTest::assertSame($expected, $handler->getHandled(), "what ran, in order: new priority, then oldest");
    SmokeTest::assertSame(['oldest', 'high'], [$getLabel($raised), $getLabel($lowered)], "the tasks returned");
};

$smoke->run("reprioritise: a task runs where its new priority puts it, keeping its place by age", $runsByNewPriority);

$keepsEverythingElse = function () : void {
    $clock = new FakeClock();
    TestDatabase::reset();
    $store = TestDatabase::createStore($clock);
    $dependency = TestHandler::createTask('dependency');
    $other = TestHandler::createTask('other', priority: 50);

    $blocked = TestHandler::createTask(
        'blocked',
        dependsOn: new TaskCollection($dependency),
        onDependencyFailure: DependencyFailurePolicy::CONTINUE,
        group: 'run-1',
        leaseSeconds: 60
    );

    [$addedDependency, , $addedBlocked] = $store->enqueue($dependency, $other, $blocked)->toArray();
    $clock->advance(60);
    $raised = $store->reprioritise($addedBlocked, 100);

    SmokeTest::assertSame($addedBlocked->getId(), $raised->getId(), "its ID");
    SmokeTest::assertSame($addedBlocked->getData(), $raised->getData(), "its data");
    SmokeTest::assertSame('run-1', $raised->getGroup(), "its group");
    assert($raised->getQueue() === $store->getDefaultQueue(), "It keeps its queue.");
    SmokeTest::assertSame(TestHandler::TYPE, $raised->getType(), "its type");
    SmokeTest::assertSame(60, $raised->getLeaseSeconds(), "its lease");
    SmokeTest::assertSame(DependencyFailurePolicy::CONTINUE, $raised->getOnDependencyFailure(), "its policy");
    SmokeTest::assertSame(TaskStatus::BLOCKED, $raised->getStatus(), "its status");
    $dependsOn = [$addedDependency->getId()];
    SmokeTest::assertSame($dependsOn, $raised->getDependsOnIds()->toArray(), "its dependencies");
    SmokeTest::assertSame($addedBlocked->getCreatedAt(), $raised->getCreatedAt(), "its created time");
    SmokeTest::assertSame($addedBlocked->getAvailableAt(), $raised->getAvailableAt(), "its available time");
    SmokeTest::assertSame(3, TestDatabase::countTasks(), "the tasks in the queue");

    // It still waits for its dependency, even though it's now the highest priority.
    $handler = new TestHandler(TestDatabase::get());
    $worker = new Worker(new TaskQueueCollection($store->getDefaultQueue()), $handler);

    while ($worker->runNext())
    {
        // Run them all.
    }

    SmokeTest::assertSame(['other', 'dependency', 'blocked'], $handler->getHandled(), "what ran, in order");
};

$smoke->run("reprioritise: only the priority changes, and a blocked task still waits", $keepsEverythingElse);

$rejected = function () : void {
    TestDatabase::reset();
    $store = TestDatabase::createStore(new FakeClock());

    $toEnqueue = [
        TestHandler::createTask('waiting'),
        TestHandler::createTask('to run', priority: 2),
        TestHandler::createTask('to delete', priority: 1),
    ];

    [$waiting, $toRun, $toDelete] = $store->enqueue(...$toEnqueue)->toArray();

    // A priority that doesn't fit in 32 bits, as in Task::create(), changing nothing.
    foreach ([2147483648, -2147483649] as $badPriority)
    {
        $outOfRange = function () use ($store, $waiting, $badPriority) : void {
            $store->reprioritise($waiting, $badPriority);
        };

        SmokeTest::expectException(\InvalidArgumentException::class, $outOfRange, "32 bits");
    }

    SmokeTest::assertSame(0, $store->fetch($waiting->getId())->getPriority(), "its priority after the bad ones");
    SmokeTest::assertSame(2147483647, $store->reprioritise($waiting, 2147483647)->getPriority(), "the highest");
    SmokeTest::assertSame(-2147483648, $store->reprioritise($waiting, -2147483648)->getPriority(), "the lowest");

    $notEnqueued = function () use ($store) : void {
        $store->reprioritise(TestHandler::createTask('not enqueued'), 1);
    };

    SmokeTest::expectException(\LogicException::class, $notEnqueued, "enqueued");

    // Taken by a worker after it was fetched, as if in the race between fetching it and changing it.
    $fetched = $store->fetch($toRun->getId());
    SmokeTest::assertSame(TaskStatus::WAITING, $fetched->getStatus(), "its status when fetched");
    $claimed = $store->getTaskTable()->claimNext([TaskStore::DEFAULT_QUEUE], [TestHandler::TYPE], 'worker');
    SmokeTest::assertSame($toRun->getId(), $claimed->first()->getTask()->getId(), "the task claimed");

    $running = function () use ($store, $fetched) : void {
        $store->reprioritise($fetched, 10);
    };

    SmokeTest::expectException(ExceptionTaskAlreadyRunning::class, $running, "already running");
    $afterRunning = $store->fetch($toRun->getId());
    SmokeTest::assertSame(2, $afterRunning->getPriority(), "the running task's priority");
    SmokeTest::assertSame(TaskStatus::RUNNING, $afterRunning->getStatus(), "its status");

    // Once it's finished, it's gone.
    $store->getTaskTable()->complete($claimed->first());

    $finished = function () use ($store, $fetched) : void {
        $store->reprioritise($fetched, 10);
    };

    SmokeTest::expectException(ExceptionTaskNotFound::class, $finished);

    // As is one that's been deleted.
    $store->delete($toDelete);

    $deleted = function () use ($store, $toDelete) : void {
        $store->reprioritise($toDelete, 10);
    };

    SmokeTest::expectException(ExceptionTaskNotFound::class, $deleted);
    SmokeTest::assertSame(1, TestDatabase::countTasks(), "the tasks left");
};

$smoke->run("reprioritise: a running or gone task, an unqueued one and a bad priority are rejected", $rejected);
