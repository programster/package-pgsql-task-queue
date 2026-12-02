<?php

/*
 * The rule for a task's priority, in one place: it must fit in the INT column it's stored in.
 *
 * @internal - for the package's own code.
 */

declare(strict_types = 1);

namespace Programster\PgsqlTaskQueue\Internal;


final class Priorities
{
    private const MIN = -2147483648;
    private const MAX = 2147483647;


    /**
     * Check a priority fits in 32 bits, as Task::create() and TaskStore::reprioritise() need it to.
     * @param int $priority
     * @return void
     * @throws \InvalidArgumentException - if it doesn't.
     */
    public static function assertValid(int $priority) : void
    {
        if ($priority < self::MIN || $priority > self::MAX)
        {
            throw new \InvalidArgumentException("A task's priority must fit in 32 bits, not {$priority}.");
        }
    }
}
