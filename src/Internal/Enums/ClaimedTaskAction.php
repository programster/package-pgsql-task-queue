<?php

/*
 * What can be done to a claimed task by the handler holding its claim, for TaskTable' check that the claim is held,
 * and its messages.
 *
 * @internal - for TaskTable, and Task.
 */

declare(strict_types = 1);

namespace Programster\PgsqlTaskQueue\Internal\Enums;


enum ClaimedTaskAction
{
    case RELEASE;
    case EXTEND_LEASE;


    /**
     * Get what it is, for a message, e.g. "release".
     * @return string
     */
    public function getDescription() : string
    {
        return match ($this) {
            self::RELEASE => "release",
            self::EXTEND_LEASE => "lease extension",
        };
    }
}
