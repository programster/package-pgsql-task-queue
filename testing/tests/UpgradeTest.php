<?php

/*
 * Tests of the upgrade SQL in docs/upgrading.md, run as it's written there, so the docs can't drift: it must turn a
 * 1.0.0-alpha7 task table into one the same as createTables() makes now, keeping its tasks' times.
 */

use Programster\PgsqlTaskQueue\TaskStore;
use Programster\PgsqlTaskQueue\Testing\FakeClock;
use Programster\PgsqlTaskQueue\Testing\SmokeTest;
use Programster\PgsqlTaskQueue\Testing\TestDatabase;


/**
 * Get the SQL statements that change the task table, from the 1.0.0-alpha8 section of docs/upgrading.md.
 * @param string $schema - the schema to run them in, in place of task_queue.
 * @return list<string>
 */
function upgradeTestGetAlterStatements(string $schema) : array
{
    $markdown = file_get_contents(dirname(__DIR__, 2) . '/docs/upgrading.md');
    assert(is_string($markdown), "docs/upgrading.md should be readable.");
    $section = explode('## 1.0.0-alpha7', explode('## 1.0.0-alpha8', $markdown)[1])[0];
    preg_match_all('/^```sql\n(ALTER TABLE task_queue\.task.*?)^```/ms', $section, $matches);
    $statements = [];

    foreach ($matches[1] as $statement)
    {
        $statements[] = str_replace('task_queue.task', "{$schema}.task", $statement);
    }

    return $statements;
}


/**
 * Describe a schema's task table: its columns' types and whether they can be null, and its indexes, with the schema's
 * name taken out, so two schemas' tables can be compared.
 *
 * @param string $schema
 *
 * @return array<string, array<int, string|null>>
 */
function upgradeTestDescribeTable(string $schema) : array
{
    $columnsQuery = <<<'SQL'
        SELECT column_name || ' ' || data_type || ' ' || is_nullable FROM information_schema.columns
        WHERE table_schema = $1 AND table_name = 'task'
        ORDER BY column_name
        SQL;

    $indexesQuery = "SELECT replace(indexdef, $1, 'SCHEMA') FROM pg_indexes WHERE schemaname = $1 ORDER BY indexname";
    $database = TestDatabase::get();

    return [
        'columns' => pg_fetch_all_columns($database->query($columnsQuery, [$schema])),
        'indexes' => pg_fetch_all_columns($database->query($indexesQuery, [$schema])),
    ];
}


/** @var SmokeTest $smoke */

$upgradeFromAlpha7 = function () : void {
    $database = TestDatabase::get();
    $schema = 'task_queue_upgrade_test';
    $database->query("DROP SCHEMA IF EXISTS {$schema} CASCADE");

    // The tables as 1.0.0-alpha7 created them.
    $alpha7Tables = <<<SQL
        CREATE SCHEMA {$schema};

        CREATE TABLE {$schema}.task (
            id UUID PRIMARY KEY,
            seq BIGINT GENERATED ALWAYS AS IDENTITY UNIQUE,
            queue TEXT NOT NULL,
            type TEXT NOT NULL,
            data JSONB NOT NULL,
            group_name TEXT NULL,
            priority INT NOT NULL,
            num_unmet_dependencies INT NOT NULL CHECK (num_unmet_dependencies >= 0),
            available_at TIMESTAMPTZ NOT NULL,
            lease_seconds INT NOT NULL CHECK (lease_seconds >= 1),
            lease_expires_at TIMESTAMPTZ NULL,
            worker TEXT NULL,
            on_dependency_failure TEXT NOT NULL CHECK (on_dependency_failure IN ('remove', 'continue')),
            created_at TIMESTAMPTZ NOT NULL
        );

        CREATE TABLE {$schema}.task_dependency (
            task_id UUID NOT NULL REFERENCES {$schema}.task (id) ON DELETE CASCADE,
            depends_on_id UUID NOT NULL REFERENCES {$schema}.task (id) ON DELETE CASCADE,
            PRIMARY KEY (task_id, depends_on_id)
        );

        CREATE INDEX task_dependency_depends_on_idx ON {$schema}.task_dependency (depends_on_id);

        CREATE INDEX task_claim_idx ON {$schema}.task (queue, priority DESC, seq)
            WHERE num_unmet_dependencies = 0 AND lease_expires_at IS NULL;

        CREATE INDEX task_lease_idx ON {$schema}.task (lease_expires_at) WHERE lease_expires_at IS NOT NULL;
        CREATE INDEX task_group_idx ON {$schema}.task (group_name) WHERE group_name IS NOT NULL;
        CREATE INDEX task_data_idx ON {$schema}.task USING GIN (data jsonb_path_ops);
        SQL;

    $database->query($alpha7Tables);

    // A waiting task, and a running one, with times part of the way through a second.
    $insert = <<<SQL
        INSERT INTO {$schema}.task (
            id, queue, type, data, priority, num_unmet_dependencies, available_at, lease_seconds, lease_expires_at,
            worker, on_dependency_failure, created_at
        )
        VALUES
            (
                '0190a1b2-0000-7000-8000-000000000001', 'default', 'job', '{}', 0, 0, '2026-01-01 12:00:00.4+00', 300,
                NULL, NULL, 'remove', '2026-01-01 11:59:59.9+00'
            ),
            (
                '0190a1b2-0000-7000-8000-000000000002', 'default', 'job', '{}', 0, 0, '2026-01-01 12:00:00+00', 300,
                '2026-01-01 12:05:00.2+00', 'a worker', 'remove', '2026-01-01 12:00:00+00'
            )
        SQL;

    $database->query($insert);
    $statements = upgradeTestGetAlterStatements($schema);
    SmokeTest::assertSame(2, count($statements), "the ALTER TABLE statements in docs/upgrading.md");

    foreach ($statements as $statement)
    {
        $database->query($statement);
    }

    $timesQuery = "SELECT available_at, lease_expires_at, created_at FROM {$schema}.task ORDER BY seq";
    $times = pg_fetch_all($database->query($timesQuery));
    $noon = 1767268800; // 2026-01-01 12:00:00 UTC.

    $expected = [
        ['available_at' => (string)($noon + 1), 'lease_expires_at' => null, 'created_at' => (string)($noon - 1)],
        ['available_at' => (string)$noon, 'lease_expires_at' => (string)($noon + 301), 'created_at' => (string)$noon],
    ];

    SmokeTest::assertSame($expected, $times, "the times, rounded up to run no earlier, and created times down");

    $upgraded = upgradeTestDescribeTable($schema);
    $created = upgradeTestDescribeTable(TestDatabase::SCHEMA);
    SmokeTest::assertSame($created, $upgraded, "the upgraded table, against one created now");

    $store = TaskStore::getInstance(TestDatabase::connect(), new FakeClock(), $schema);
    $task = $store->fetch('0190a1b2-0000-7000-8000-000000000001');
    SmokeTest::assertSame($noon + 1, $task->getAvailableAt(), "the upgraded task's available time");
    SmokeTest::assertSame($noon - 1, $task->getCreatedAt(), "the upgraded task's created time");
    $database->query("DROP SCHEMA {$schema} CASCADE");
};

$smoke->run("upgrade: docs/upgrading.md's SQL upgrades a 1.0.0-alpha7 table to this version's", $upgradeFromAlpha7);
