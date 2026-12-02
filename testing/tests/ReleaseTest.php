<?php

/*
 * Tests of what a handler can do with the running task it's given (Task::release() and Task::extendLease()), and
 * that only that task, not a copy of it, can do them.
 */

use Programster\PgsqlTaskQueue\Exceptions\ExceptionTaskFailed;
use Programster\PgsqlTaskQueue\Exceptions\ExceptionClaimNotHeld;
use Programster\PgsqlTaskQueue\Exceptions\ExceptionLeaseExpired;
use Programster\PgsqlTaskQueue\Exceptions\ExceptionTaskNotFound;
use Programster\PgsqlTaskQueue\Task;
use Programster\PgsqlTaskQueue\Collections\TaskCollection;
use Programster\PgsqlTaskQueue\Collections\TaskQueueCollection;
use Programster\PgsqlTaskQueue\Enums\TaskStatus;
use Programster\PgsqlTaskQueue\TaskStore;
use Programster\PgsqlTaskQueue\Testing\CallbackHandler;
use Programster\PgsqlTaskQueue\Testing\FakeClock;
use Programster\PgsqlTaskQueue\Testing\SmokeTest;
use Programster\PgsqlTaskQueue\Testing\TestDatabase;
use Programster\PgsqlTaskQueue\Worker;

/**
 * Create a store on the emptied test database.
 * @param FakeClock $clock
 * @return TaskStore
 */
function releaseTestCreateStore(FakeClock $clock) : TaskStore
{
    TestDatabase::reset();
    return TestDatabase::createStore($clock);
}


/**
 * Create a worker for a store's default queue, with the handler given.
 * @param TaskStore $store
 * @param Closure(Task): void $handle
 * @return Worker
 */
function releaseTestCreateWorker(TaskStore $store, Closure $handle) : Worker
{
    return new Worker(new TaskQueueCollection($store->getDefaultQueue()), new CallbackHandler('job', $handle));
}


/** @var SmokeTest $smoke */

$releasedUnchanged = function () : void {
    $store = releaseTestCreateStore(new FakeClock());
    $first = Task::create('job', ['label' => 'first'], priority: 5, group: 'run-1');
    $dependent = Task::create('job', ['label' => 'dependent'], dependsOn: new TaskCollection($first));
    [$addedFirst, $addedDependent] = $store->enqueue($first, $dependent)->toArray();
    $store->enqueue(Task::create('job', ['label' => 'second'], priority: 5));
    $ran = [];
    $released = false;

    $handle = function (Task $task) use (&$ran, &$released) : void {
        $ran[] = $task->getData()['label'];

        if (!$released)
        {
            $released = true;
            $task->release();
        }
    };

    $worker = releaseTestCreateWorker($store, $handle);
    SmokeTest::assertSame(true, $worker->runNext(), "whether it ran a task, which it released");
    $afterRelease = $store->fetch($addedFirst->getId());
    SmokeTest::assertSame(TaskStatus::WAITING, $afterRelease->getStatus(), "the released task's status");
    SmokeTest::assertSame(5, $afterRelease->getPriority(), "its priority");
    SmokeTest::assertSame('run-1', $afterRelease->getGroup(), "its group");
    SmokeTest::assertSame(['label' => 'first'], $afterRelease->getData(), "its data");
    $dependentAfter = $store->fetch($addedDependent->getId());
    SmokeTest::assertSame(TaskStatus::BLOCKED, $dependentAfter->getStatus(), "its dependent's status");
    SmokeTest::assertSame([$addedFirst->getId()], $dependentAfter->getDependsOnIds()->toArray(), "the link to it");

    // It keeps its place, so it runs again before the newer task of the same priority, then its dependent runs.
    while ($worker->runNext())
    {
        // Every task.
    }

    SmokeTest::assertSame(['first', 'first', 'second', 'dependent'], $ran, "what ran, in order");
    SmokeTest::assertSame(0, TestDatabase::countTasks(), "the tasks left");
};

$smoke->run("release: the task goes back unchanged, keeps its place, and its dependents wait", $releasedUnchanged);

$releasedWithDelay = function () : void {
    $clock = new FakeClock();
    $store = releaseTestCreateStore($clock);
    $later = $store->enqueue(Task::create('job', ['label' => 'later'], priority: 5))->first();
    $store->enqueue(Task::create('job', ['label' => 'other']));
    $ran = [];

    $handle = function (Task $task) use (&$ran) : void {
        $ran[] = $task->getData()['label'];

        if ($task->getData()['label'] === 'later' && count($ran) === 1)
        {
            $task->release(60);
        }
    };

    $worker = releaseTestCreateWorker($store, $handle);
    $worker->runNext();
    $availableAt = $store->fetch($later->getId())->getAvailableAt();
    SmokeTest::assertSame($clock->now()->getTimestamp() + 60, $availableAt, "its available time, after the delay");
    SmokeTest::assertSame(true, $worker->runNext(), "whether the other task ran meanwhile");
    SmokeTest::assertSame(false, $worker->runNext(), "whether anything was ready, within the delay");
    $clock->advance(59);
    SmokeTest::assertSame(false, $worker->runNext(), "whether anything was ready a second early");
    $clock->advance(1);
    SmokeTest::assertSame(true, $worker->runNext(), "whether it ran once the delay was up");
    SmokeTest::assertSame(['later', 'other', 'later'], $ran, "what ran, in order");
};

$smoke->run("release: a delay holds the task back until it's up, by the store's clock", $releasedWithDelay);

$copiesRefused = function () : void {
    $store = releaseTestCreateStore(new FakeClock());
    $added = $store->enqueue(Task::create('job', ['label' => 'job']))->first();
    $fetched = $store->fetch($added->getId());
    $refusals = [];

    $handle = function (Task $task) use ($store, &$refusals) : void {
        $copies = [
            'fetched while running' => $store->fetch($task->getId()),
            'found by its data' => $store->fetchWithData('job', [])->first(),
        ];

        foreach ($copies as $copy)
        {
            $release = function () use ($copy) : void {
                $copy->release();
            };

            $extend = function () use ($copy) : void {
                $copy->extendLease(60);
            };

            SmokeTest::expectException(ExceptionClaimNotHeld::class, $release, "job task's release was refused");
            SmokeTest::expectException(ExceptionClaimNotHeld::class, $extend, "job task's lease extension was");
            $refusals[] = 'refused';
        }
    };

    $releaseCopies = [
        'enqueued' => $added,
        'fetched' => $fetched,
        'created' => Task::create('job', []),
    ];

    foreach ($releaseCopies as $copy)
    {
        $release = function () use ($copy) : void {
            $copy->release();
        };

        SmokeTest::expectException(ExceptionClaimNotHeld::class, $release, "only the task a worker gives its handler");
    }

    releaseTestCreateWorker($store, $handle)->runNext();
    SmokeTest::assertSame(['refused', 'refused'], $refusals, "the copies refused while it ran");
    SmokeTest::assertSame(0, TestDatabase::countTasks(), "the tasks left, as it then finished");
};

$smoke->run("release: only the task given to its handler can be released, or have its lease extended", $copiesRefused);

$badDelays = function () : void {
    $store = releaseTestCreateStore(new FakeClock());
    $store->enqueue(Task::create('job', []));

    $handle = function (Task $task) : void {
        foreach ([-1, 31536001, PHP_INT_MAX] as $badDelay)
        {
            $release = function () use ($task, $badDelay) : void {
                $task->release($badDelay);
            };

            SmokeTest::expectException(\InvalidArgumentException::class, $release, "0 to 31536000 seconds");
        }

        foreach ([0, 86401] as $badLease)
        {
            $extend = function () use ($task, $badLease) : void {
                $task->extendLease($badLease);
            };

            SmokeTest::expectException(\InvalidArgumentException::class, $extend, "1 to 86400 seconds");
        }

        // The longest delay is fine.
        $task->release(31536000);
    };

    releaseTestCreateWorker($store, $handle)->runNext();
    SmokeTest::assertSame(1, TestDatabase::countTasks(), "the tasks left: the released one");
};

$smoke->run("release: a negative delay, or one over a year, is refused", $badDelays);

$releaseThenThrow = function () : void {
    $store = releaseTestCreateStore(new FakeClock());
    $failing = Task::create('job', ['label' => 'failing']);
    $dependent = Task::create('job', ['label' => 'dependent'], dependsOn: new TaskCollection($failing));
    [$addedFailing, $addedDependent] = $store->enqueue($failing, $dependent)->toArray();
    $thrown = new \RuntimeException("Couldn't tidy up after releasing it.");

    $handle = function (Task $task) use ($thrown) : void {
        $task->release();
        throw $thrown;
    };

    $worker = releaseTestCreateWorker($store, $handle);

    try
    {
        $worker->runNext();
        throw new \Exception("What the handler threw should have come out of runNext().");
    }
    catch (ExceptionTaskFailed $failure)
    {
        throw new \Exception("It shouldn't have failed the task: {$failure->getMessage()}");
    }
    catch (\RuntimeException $caught)
    {
        assert($caught === $thrown, "What the handler threw comes out unchanged.");
    }

    SmokeTest::assertSame(TaskStatus::WAITING, $store->fetch($addedFailing->getId())->getStatus(), "its status");
    $dependentStatus = $store->fetch($addedDependent->getId())->getStatus();
    SmokeTest::assertSame(TaskStatus::BLOCKED, $dependentStatus, "its dependent's status");
};

$smoke->run("release: a task released before its handler throws stays queued, and it rethrows", $releaseThenThrow);

$afterLeaseRanOut = function () : void {
    $clock = new FakeClock();
    $store = releaseTestCreateStore($clock);
    $store->enqueue(Task::create('job', ['label' => 'slow'], leaseSeconds: 60));
    $store->enqueue(Task::create('job', ['label' => 'extended'], leaseSeconds: 60));

    $handle = function (Task $task) use ($clock, $store) : void {
        if ($task->getData()['label'] === 'slow')
        {
            $clock->advance(61);

            $release = function () use ($task) : void {
                $task->release();
            };

            $extend = function () use ($task) : void {
                $task->extendLease(600);
            };

            // Refused, but it's still there, as these don't remove expired tasks.
            SmokeTest::expectException(ExceptionLeaseExpired::class, $release, "lease ran out");
            SmokeTest::expectException(ExceptionLeaseExpired::class, $extend, "removed as expired the next time");
            SmokeTest::assertSame(TaskStatus::RUNNING, $store->fetch($task->getId())->getStatus(), "its status");
        }
        else
        {
            // Extending its lease keeps it, past the lease it started with.
            $task->extendLease(600);
            $clock->advance(100);
            $task->release(3600);
        }
    };

    $worker = releaseTestCreateWorker($store, $handle);
    $worker->runNext();
    SmokeTest::assertSame(1, TestDatabase::countTasks(), "the tasks left, as the slow one finished");
    $worker->runNext();
    SmokeTest::assertSame(1, TestDatabase::countTasks(), "the tasks left: the extended one, released");
};

$smoke->run("release: refused once the lease has run out, but not once it's been extended", $afterLeaseRanOut);

$claimNoLongerHeld = function () : void {
    $store = releaseTestCreateStore(new FakeClock());
    $store->enqueue(Task::create('job', ['label' => 'released']));
    $store->enqueue(Task::create('job', ['label' => 'deleted']));

    $handle = function (Task $task) use ($store) : void {
        $release = function () use ($task) : void {
            $task->release();
        };

        $extend = function () use ($task) : void {
            $task->extendLease(60);
        };

        if ($task->getData()['label'] === 'released')
        {
            // Held back, so the worker takes the other task next.
            $task->release(3600);
            SmokeTest::expectException(ExceptionClaimNotHeld::class, $release, "release was refused");
            SmokeTest::expectException(ExceptionClaimNotHeld::class, $extend, "lease extension was refused");
        }
        else
        {
            $store->delete($store->fetch($task->getId()));
            SmokeTest::expectException(ExceptionTaskNotFound::class, $release, "no longer in the queue");
            SmokeTest::expectException(ExceptionTaskNotFound::class, $extend, "no longer in the queue");
        }
    };

    $worker = releaseTestCreateWorker($store, $handle);
    $worker->runNext();
    $worker->runNext();
    SmokeTest::assertSame(1, TestDatabase::countTasks(), "the tasks left: the released one");
};

$smoke->run("release: refused once released, and once the task has gone", $claimNoLongerHeld);
