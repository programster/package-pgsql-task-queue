<?php

/*
 * Tests of creating a task (Task::create()): what it keeps, and the mistakes it rejects where they're made.
 */

use Programster\PgsqlTaskQueue\Enums\DependencyFailurePolicy;
use Programster\PgsqlTaskQueue\Task;
use Programster\PgsqlTaskQueue\Collections\TaskIdCollection;
use Programster\PgsqlTaskQueue\Testing\SmokeTest;

/** @var SmokeTest $smoke */


$defaults = function () : void {
    $data = new class implements JsonSerializable {
        /** @return array<string, mixed> */
        public function jsonSerialize() : array
        {
            return ['to' => 'jo@example.com', 'when' => 1.5];
        }
    };

    $task = Task::create('send-email', $data);
    SmokeTest::assertSame('send-email', $task->getType(), "the type");
    $expected = ['to' => 'jo@example.com', 'when' => 1.5];
    SmokeTest::assertSame($expected, $task->getData(), "the data, from a JsonSerializable");
    $getQueue = $task->getQueue(...);
    SmokeTest::expectException(\LogicException::class, $getQueue, "default queue");
    SmokeTest::assertSame(0, $task->getPriority(), "the default priority");
    SmokeTest::assertSame(null, $task->getGroup(), "the default group");
    SmokeTest::assertSame(0, $task->getAvailableAt(), "the default start (straight away)");
    SmokeTest::assertSame(300, $task->getLeaseSeconds(), "the default lease");
    SmokeTest::assertSame(DependencyFailurePolicy::REMOVE, $task->getOnDependencyFailure(), "the default policy");
    assert(!$task->isQueued(), "A new task isn't queued.");

    foreach (['getId', 'getStatus', 'getCreatedAt'] as $method)
    {
        $call = function () use ($task, $method) : void {
            $task->$method();
        };

        SmokeTest::expectException(\LogicException::class, $call, "enqueued");
    }
};

$smoke->run("task: a new task keeps what it's given, with safe defaults, and has no ID yet", $defaults);

$rejected = function () : void {
    $singleValue = new class implements JsonSerializable {
        public function jsonSerialize() : string
        {
            return 'just a string';
        }
    };

    $bracedId = '{019a8f2e-5c1b-7d3a-9e4f-0b6c2d8a1f37}';
    $newlineId = "019a8f2e-5c1b-7d3a-9e4f-0b6c2d8a1f37\n";

    $bad = [
        'an empty type' => function () : void { Task::create('', []); },
        'a type with a space' => function () : void { Task::create('send email', []); },
        'a type starting with a symbol' => function () : void { Task::create('_send-email', []); },
        'a type with a slash' => function () : void { Task::create('send/email', []); },
        'a type with an accent' => function () : void { Task::create('envoyé', []); },
        'an empty group' => function () : void { Task::create('a', [], group: ''); },
        'a blank group' => function () : void { Task::create('a', [], group: ' '); },
        'a long group' => function () : void { Task::create('a', [], group: str_repeat('g', 201)); },
        'a group with a null byte' => function () : void { Task::create('a', [], group: "a\0b"); },
        'a long type' => function () : void { Task::create(str_repeat('a', 201), []); },
        'a big priority' => function () : void { Task::create('a', [], priority: 2147483648); },
        'a negative notBefore' => function () : void { Task::create('a', [], notBefore: -1); },
        'no lease' => function () : void { Task::create('a', [], leaseSeconds: 0); },
        'a long lease' => function () : void { Task::create('a', [], leaseSeconds: 86401); },
        'data that isn\'t JSON' => function () : void { Task::create('a', ['bad' => NAN]); },
        'a single value' => function () use ($singleValue) : void { Task::create('a', $singleValue); },
        'an ID that isn\'t a UUID' => function () : void { new TaskIdCollection('task-1'); },
        'an ID in braces' => function () use ($bracedId) : void { new TaskIdCollection($bracedId); },
        'an ID with a newline' => function () use ($newlineId) : void { new TaskIdCollection($newlineId); },
    ];

    foreach ($bad as $what => $create)
    {
        try
        {
            $create();
            throw new \Exception("A task with {$what} was accepted.");
        }
        catch (\InvalidArgumentException)
        {
            // Expected.
        }
    }
};

$smoke->run("task: names that break their rules, numbers out of range, bad data and bad IDs are rejected", $rejected);

$negativeNotBefore = function () : void {
    $createBeforeEpoch = function () : void {
        Task::create('a', [], notBefore: -1);
    };

    SmokeTest::expectException(\InvalidArgumentException::class, $createBeforeEpoch, "not -1");
    SmokeTest::assertSame(1767268800, Task::create('a', [], notBefore: 1767268800)->getAvailableAt(), "notBefore");
};

$smoke->run("task: notBefore is a Unix timestamp, or 0 for straight away, and can't be negative", $negativeNotBefore);

$names = function () : void {
    // Types are identifiers, and case-sensitive, so camelCase and snake_case are both fine.
    foreach (['sendEmail', 'send_email', 'send-email', 'emails.send:v2', 'SendEmail', str_repeat('t', 200)] as $type)
    {
        SmokeTest::assertSame($type, Task::create($type, [])->getType(), "an accepted type");
    }

    $sendEmail = function () : void {
        Task::create('send email', []);
    };

    SmokeTest::expectException(\InvalidArgumentException::class, $sendEmail, '"send email"');
    SmokeTest::expectException(\InvalidArgumentException::class, $sendEmail, 'starting with a letter or digit');

    // Groups are looser, as they're often made from other values.
    foreach (['run 1', '_run', 'Mitglied ä/42', str_repeat('g', 200)] as $group)
    {
        SmokeTest::assertSame($group, Task::create('a', [], group: $group)->getGroup(), "an accepted group");
    }
};

$smoke->run("task: a type is a case-sensitive identifier, while a group is any name that isn't blank", $names);
