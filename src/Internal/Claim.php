<?php

/*
 * A task a worker has claimed, with the random token recorded on its row when it was claimed, so the worker can tell
 * whether it still holds the claim when it finishes (the handler may have released the task, or its lease may have
 * run out and another worker removed it).
 *
 * @internal - for TaskTable and Worker.
 */

declare(strict_types = 1);

namespace Programster\PgsqlTaskQueue\Internal;


use Programster\PgsqlTaskQueue\Task;


final readonly class Claim
{
    private Task $m_task;
    private string $m_token;


    /**
     * @param Task $task - the task, as given to its handler, holding the same token.
     * @param string $token - the claim token recorded on its row.
     */
    public function __construct(Task $task, string $token)
    {
        $this->m_task = $task;
        $this->m_token = $token;
    }


    # Accessors
    public function getTask() : Task { return $this->m_task; }
    public function getToken() : string { return $this->m_token; }
}
