<?php

/*
 * The claims made by one attempt to claim a task: one, or none when nothing was ready.
 *
 * @internal - for TaskTable and Worker.
 */

declare(strict_types = 1);

namespace Programster\PgsqlTaskQueue\Internal\Collections;


use Programster\Collections\AbstractReadonlyCollection;
use Programster\PgsqlTaskQueue\Internal\Claim;


/**
 * @extends AbstractReadonlyCollection<Claim>
 */
final readonly class ClaimCollection extends AbstractReadonlyCollection
{
    public function __construct(Claim ...$claims)
    {
        parent::__construct(...$claims);
    }
}
