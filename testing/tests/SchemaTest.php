<?php

/*
 * Tests of creating the tables (TaskStore::createTables() and getCreateTablesSql()), which main.php has already done
 * once, in the task_queue_test schema, and of the SQL one table's class gives another, which must escape its values.
 */

use Programster\PgsqlLib\Exceptions\ExceptionQueryError;
use Programster\PgsqlTaskQueue\Internal\TaskDependencyTable;
use Programster\PgsqlTaskQueue\Task;
use Programster\PgsqlTaskQueue\Collections\TaskCollection;
use Programster\PgsqlTaskQueue\TaskStore;
use Programster\PgsqlTaskQueue\Testing\SmokeTest;
use Programster\PgsqlTaskQueue\Testing\TestDatabase;

/** @var SmokeTest $smoke */


$tablesInSchema = function () : void {
    $query = <<<'SQL'
        SELECT table_name FROM information_schema.tables
        WHERE table_schema = 'task_queue_test'
        ORDER BY table_name
        SQL;

    $tables = pg_fetch_all_columns(TestDatabase::get()->query($query));
    SmokeTest::assertSame(['task', 'task_dependency'], $tables, "the schema's tables");
};

$smoke->run("schema: the tables go in the queue's own schema", $tablesInSchema);

$createAgain = function () : void {
    TaskStore::createTables(TestDatabase::get(), TestDatabase::SCHEMA);
    $sql = TaskStore::getCreateTablesSql('other_queue');
    assert(str_contains($sql, 'CREATE TABLE IF NOT EXISTS "other_queue".task ('), "The SQL should use the schema.");
    assert(!str_contains($sql, 'task_queue_test'), "The SQL for another schema shouldn't mention this one.");
};

$smoke->run("schema: creating the tables again changes nothing, and the SQL uses the schema given", $createAgain);

$badSchemas = function () : void {
    foreach (['', 'Task_Queue', '1queue', 'task-queue', 'a"b', str_repeat('a', 64)] as $badSchema)
    {
        $getSql = function () use ($badSchema) : void {
            TaskStore::getCreateTablesSql($badSchema);
        };

        SmokeTest::expectException(\InvalidArgumentException::class, $getSql, "schema");

        $createStore = function () use ($badSchema) : void {
            TaskStore::getInstance(TestDatabase::get(), null, $badSchema);
        };

        SmokeTest::expectException(\InvalidArgumentException::class, $createStore, "schema");
    }
};

$smoke->run("schema: a schema name that isn't a lowercase identifier is rejected", $badSchemas);

$escapedIds = function () : void {
    TestDatabase::reset();
    $connection = TestDatabase::get();
    $dependencyTable = new TaskDependencyTable($connection, TestDatabase::SCHEMA);
    $injection = "x' OR '1'='1";
    $subQueries = [$dependencyTable->getSelectDependsOnIdsSql($injection)];
    $subQueries[] = $dependencyTable->getSelectDependentIdsSql($injection);
    $escaped = "'x'' OR ''1''=''1'::uuid";

    // A dependency for the injection to match, if it were run as SQL.
    $first = Task::create('job', []);
    $dependent = Task::create('job', [], dependsOn: new TaskCollection($first));
    $added = TestDatabase::createStore()->enqueue($first, $dependent);

    foreach ($subQueries as $subQuery)
    {
        assert(str_contains($subQuery, $escaped), "The ID is escaped, as a UUID literal: {$subQuery}");

        $runSubquery = function () use ($connection, $subQuery) : void {
            $connection->query("SELECT count(*) FROM ({$subQuery}) AS ids");
        };

        // It isn't a UUID, so the query fails, rather than matching every row.
        SmokeTest::expectException(ExceptionQueryError::class, $runSubquery, "uuid");
    }

    // A real ID still finds the right rows.
    $firstId = $added->first()->getId();
    $query = "SELECT count(*) FROM ({$dependencyTable->getSelectDependentIdsSql($firstId)}) AS ids";
    SmokeTest::assertSame('1', pg_fetch_result($connection->query($query), 0, 0), "the first task's dependents");
    $missingId = '0190a1b2-0000-7000-8000-000000000000';
    $query = "SELECT count(*) FROM ({$dependencyTable->getSelectDependentIdsSql($missingId)}) AS ids";
    SmokeTest::assertSame('0', pg_fetch_result($connection->query($query), 0, 0), "the dependents of a missing ID");
};

$smoke->run("schema: a task ID in SQL given between the table classes is escaped, so it can't inject SQL", $escapedIds);
