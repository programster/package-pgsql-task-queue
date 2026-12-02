<?php

/*
 * A handler that runs whatever the test gives it, for tests of what a handler can do with its task (e.g. release it).
 */

declare(strict_types = 1);

namespace Programster\PgsqlTaskQueue\Testing;


use Programster\PgsqlTaskQueue\Task;
use Programster\PgsqlTaskQueue\TaskHandlerInterface;


final readonly class CallbackHandler implements TaskHandlerInterface
{
    private string $m_type;

    /** @var \Closure(Task): void */
    private \Closure $m_handle;


    /**
     * @param string $type - the type of task it handles.
     * @param \Closure(Task): void $handle - what it does with each.
     */
    public function __construct(string $type, \Closure $handle)
    {
        $this->m_type = $type;
        $this->m_handle = $handle;
    }


    public function getType() : string
    {
        return $this->m_type;
    }


    public function handle(Task $task) : void
    {
        ($this->m_handle)($task);
    }
}
