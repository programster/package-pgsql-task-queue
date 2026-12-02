<?php

/*
 * Thrown by Task::release() and Task::extendLease() when they're called on a task whose claim the caller doesn't hold:
 * a copy that never had one (e.g. fetched from the store), or the handler's own task once it has been released (and
 * perhaps taken by another worker since). Only the task a worker gives its handler can do these, until it's released
 * or its lease runs out.
 */

declare(strict_types = 1);

namespace Programster\PgsqlTaskQueue\Exceptions;


final class ExceptionClaimNotHeld extends \RuntimeException
{
}
