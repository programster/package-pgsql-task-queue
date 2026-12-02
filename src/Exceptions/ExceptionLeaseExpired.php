<?php

/*
 * Thrown by Task::release() and Task::extendLease() when the handler's task still holds its claim, but its lease has
 * run out, by the store's clock. It's still in the queue, until it's removed as expired the next time a worker checks
 * (see Worker::runNext()), so this is kept apart from ExceptionTaskNotFound, which means the task has gone.
 */

declare(strict_types = 1);

namespace Programster\PgsqlTaskQueue\Exceptions;


final class ExceptionLeaseExpired extends \RuntimeException
{
}
