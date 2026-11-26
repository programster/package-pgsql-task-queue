<?php

/*
 * Thrown when a task can't be changed because a worker has already taken it and is running it (e.g. by
 * TaskQueue::reprioritise(), as a running task's priority no longer means anything). It's still in the queue, so this
 * is kept apart from ExceptionTaskNotFound, which means the task has gone.
 */

declare(strict_types = 1);

namespace Programster\PgsqlTaskQueue\Exceptions;


final class ExceptionTaskAlreadyRunning extends \RuntimeException
{
}
