<?php

/*
 * Takes tasks from its queues, one at a time (runNext()), and runs each with the handler for its type. Run as many as
 * you like, on as many machines as can reach the database: no two ever take the same task. Each needs a database
 * connection of its own, as it listens for notifications on it (waitForTask()).
 *
 * It only ever deals with its own queues' tasks: it takes them from those queues, in priority order across them, and
 * removes the expired tasks of those queues alone, so a task in a queue no worker runs is never removed (see
 * TaskQueue::removeAllExpired()). The tasks removed with one of its own (its dependents) can be in other queues, as a
 * task can depend on a task in another queue, so it's best to keep a chain of dependent tasks in one queue.
 *
 * It doesn't loop, log, or handle signals itself, so the application can do those however it likes, e.g.:
 *
 *     while (!$shouldStop)
 *     {
 *         try
 *         {
 *             if (!$worker->runNext())
 *             {
 *                 $worker->waitForTask(1);
 *             }
 *         }
 *         catch (ExceptionTaskFailed $failure)
 *         {
 *             // e.g. log it, or re-enqueue the task and its dependents.
 *         }
 *         catch (ExceptionTasksExpired $expiry)
 *         {
 *             // e.g. log them: their workers stopped partway through them.
 *         }
 *         catch (\Throwable $thrown)
 *         {
 *             // e.g. log it: a handler threw after releasing its task (Task::release()), which is still queued.
 *         }
 *     }
 */

declare(strict_types = 1);

namespace Programster\PgsqlTaskQueue;


use Programster\PgsqlTaskQueue\Collections\TaskQueueCollection;
use Programster\PgsqlTaskQueue\Exceptions\ExceptionTaskFailed;
use Programster\PgsqlTaskQueue\Exceptions\ExceptionTaskNotFound;
use Programster\PgsqlTaskQueue\Exceptions\ExceptionTasksExpired;
use Programster\PgsqlTaskQueue\Internal\Claim;
use Programster\PgsqlTaskQueue\Internal\Collections\TaskHandlerEntry;
use Programster\PgsqlTaskQueue\Internal\Collections\TaskHandlerMap;
use Programster\PgsqlTaskQueue\Internal\Names;
use Programster\PgsqlTaskQueue\Internal\TaskTable;


final class Worker
{
    private readonly TaskTable $m_taskTable;

    /** @var list<string> - the names of the queues it takes tasks from. */
    private readonly array $m_queueNames;

    /** @var list<string> - the types of task it has a handler for. */
    private readonly array $m_handledTypes;

    // Each handler, by the type it handles.
    private readonly TaskHandlerMap $m_handlersByType;

    private readonly string $m_name;
    private bool $m_isListening = false;


    /**
     * @param TaskQueueCollection $queues - the queues it takes tasks from, all from the same store, e.g. the store's
     * default queue (TaskStore::getDefaultQueue()).
     *
     * @param TaskHandlerInterface ...$handlers - a handler for each type of task it runs. It only takes tasks of those
     * types.
     *
     * @throws \InvalidArgumentException - if there are no queues or handlers, a queue is given twice, the queues are
     * from different stores, a handler's type breaks the rule for task types (see Task::create()), or two handlers
     * handle the same type.
     */
    public function __construct(TaskQueueCollection $queues, TaskHandlerInterface ...$handlers)
    {
        if ($queues->isEmpty() || count($handlers) === 0)
        {
            throw new \InvalidArgumentException("A worker needs at least one queue and at least one handler.");
        }

        $store = $queues->first()->getStore();
        $queueNames = [];

        foreach ($queues as $queue)
        {
            if ($queue->getStore() !== $store)
            {
                throw new \InvalidArgumentException(
                    "A worker's queues must all be from the same store, but the \"{$queue->getName()}\" queue is from"
                    . " another. Get each from the same TaskStore."
                );
            }

            if (in_array($queue->getName(), $queueNames, true))
            {
                throw new \InvalidArgumentException("The \"{$queue->getName()}\" queue was given to a worker twice.");
            }

            $queueNames[] = $queue->getName();
        }

        $handledTypes = [];
        $handlerEntries = [];

        foreach ($handlers as $handler)
        {
            Names::assertValidType($handler->getType());

            if (in_array($handler->getType(), $handledTypes, true))
            {
                throw new \InvalidArgumentException("Two handlers handle the {$handler->getType()} type of task.");
            }

            $handledTypes[] = $handler->getType();
            $handlerEntries[] = TaskHandlerEntry::createUsingHandler($handler);
        }

        $this->m_taskTable = $store->getTaskTable();
        $this->m_queueNames = $queueNames;
        $this->m_handledTypes = $handledTypes;
        $this->m_handlersByType = new TaskHandlerMap(...$handlerEntries);
        $this->m_name = sprintf('%s:%d:%s', gethostname(), getmypid(), bin2hex(random_bytes(4)));
    }


    /**
     * Take the next task that's ready, from the worker's queues, of a type it has a handler for, and run it. Once it
     * succeeds, it's removed from the queue, and the tasks waiting for it are released.
     *
     * First, though, it removes every running task in its own queues whose lease has run out (its worker must have
     * stopped partway through it), with the tasks that depend on it, whichever queues they're in, as each one's
     * DependencyFailurePolicy says. If there were any, it throws, with them all, rather than going on to run a task.
     *
     * A handler can hand its task back to the queue (Task::release()), and then return: the task isn't removed, and
     * the tasks waiting for it go on waiting.
     *
     * @return bool - whether it ran a task (false when there was none ready).
     *
     * @throws ExceptionTasksExpired - if tasks' leases had run out: they've been removed, with their dependents that
     * couldn't continue without them, and are all in the exception. Nothing was run, so call it again to carry on.
     *
     * @throws ExceptionTaskFailed - if the task's handler threw while the worker still held the task: the task has
     * been removed, with the tasks that depended on it whose policy is to be removed too. All are in the exception.
     *
     * @throws \Throwable - what the handler threw, unchanged, if the worker no longer held the task when it threw (its
     * handler had released it, or its lease had run out and it was removed), in which case nothing is removed.
     */
    public function runNext() : bool
    {
        $expiredTasks = $this->m_taskTable->removeAllExpired($this->m_queueNames);

        if (!$expiredTasks->isEmpty())
        {
            throw new ExceptionTasksExpired($expiredTasks);
        }

        $claimed = $this->m_taskTable->claimNext($this->m_queueNames, $this->m_handledTypes, $this->m_name);

        foreach ($claimed as $claim)
        {
            $task = $claim->getTask();

            try
            {
                $this->m_handlersByType->get($task->getType())->handle($task);
            }
            catch (\Throwable $cause)
            {
                throw $this->createFailure($claim, $cause);
            }

            $this->m_taskTable->complete($claim);
        }

        return !$claimed->isEmpty();
    }


    /**
     * Wait until a task may be ready (the database says tasks were added or finished), or the time is up, whichever is
     * first, e.g. after runNext() found nothing to do. It returns early if the process is sent a signal.
     *
     * @param float $seconds - the longest to wait.
     *
     * @return void
     */
    public function waitForTask(float $seconds) : void
    {
        if (!$this->m_isListening)
        {
            $this->m_taskTable->listen();
            $this->m_isListening = true;
        }

        $this->m_taskTable->waitForNotification($seconds);
    }


    /**
     * Deal with a task whose handler threw: remove it, with its dependents, if the worker still holds it, for an
     * ExceptionTaskFailed. Otherwise (its handler released it, or its lease ran out and it was removed), it's left as
     * it is, and what the handler threw is given back unchanged.
     *
     * @param Claim $claim - the worker's claim on the task.
     *
     * @param \Throwable $cause - what the handler threw.
     *
     * @return \Throwable - what runNext() throws.
     */
    private function createFailure(Claim $claim, \Throwable $cause) : \Throwable
    {
        try
        {
            $removed = $this->m_taskTable->removeFailedClaim($claim);
            $failure = new ExceptionTaskFailed($claim->getTask(), $removed, $cause);
        }
        catch (ExceptionTaskNotFound)
        {
            $failure = $cause;
        }

        return $failure;
    }


    # Accessors
    public function getName() : string { return $this->m_name; }
}
