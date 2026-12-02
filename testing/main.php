<?php

/*
 * Runs the smoke tests in testing/tests/ against a throwaway PostgreSQL database (see TestDatabase), after creating
 * the queue's tables in the task_queue_test schema from scratch. This is used by run-all-php-versions.sh and
 * run-all-postgresql-versions.sh, but it can also be run directly:
 * TEST_DB_HOST=... TEST_DB_NAME=... TEST_DB_USER=... TEST_DB_PASSWORD=... \
 *     php --define zend.assertions=1 testing/main.php
 * Exits with 0 if everything passed, or 1 if anything failed.
 */

require_once(__DIR__ . '/../vendor/autoload.php');

use Programster\PgsqlTaskQueue\TaskStore;
use Programster\PgsqlTaskQueue\Testing\SmokeTest;
use Programster\PgsqlTaskQueue\Testing\TestDatabase;


# The tests check things with assert(), which does nothing when zend.assertions is 0 or -1, so every test would pass
# without checking anything. It can be switched from 0 to 1 here, but -1 (the usual production setting) can only be
# changed in php.ini or on the command line.
if (ini_get('zend.assertions') !== '1' && @ini_set('zend.assertions', '1') === false)
{
    $command = "php --define zend.assertions=1 " . __FILE__;
    echo "zend.assertions must be 1 for the tests to check anything. Run: {$command}\n";
    exit(1);
}

ini_set('assert.exception', '1');
$database = TestDatabase::get();
$schema = TestDatabase::SCHEMA;
$database->query("DROP SCHEMA IF EXISTS {$schema} CASCADE");
TaskStore::createTables($database, $schema);

$createTestRunTable = <<<'SQL'
    DROP TABLE IF EXISTS public.test_run;

    CREATE TABLE public.test_run (
        id SERIAL PRIMARY KEY,
        label TEXT NOT NULL,
        worker TEXT NOT NULL,
        -- Unix timestamps, with the fraction of a second, to tell whether tasks ran at the same time.
        started_at DOUBLE PRECISION NOT NULL,
        finished_at DOUBLE PRECISION NULL
    );
    SQL;

$database->query($createTestRunTable);
$smoke = new SmokeTest();
$testFiles = glob(__DIR__ . '/tests/*Test.php');

if ($testFiles === false)
{
    echo "Couldn't list the test files in " . __DIR__ . "/tests.\n";
    exit(1);
}

sort($testFiles);

foreach ($testFiles as $testFile)
{
    require $testFile;
}

$failures = $smoke->getFailures();

# With TASK_QUEUE_TEST_ONLY, a name that matches nothing would otherwise pass without checking anything.
$only = getenv("TASK_QUEUE_TEST_ONLY");

if ($only !== false && $only !== "" && $smoke->getNumPassed() === 0 && count($failures) === 0)
{
    $failures[] = "TASK_QUEUE_TEST_ONLY: no test's name contains \"{$only}\", so nothing was run.";
}

$serverVersion = pg_version($database->getResource())['server'] ?? 'unknown';
$numPassed = $smoke->getNumPassed();
printf("PHP %s, PostgreSQL %s: %d passed, %d failed\n", PHP_VERSION, $serverVersion, $numPassed, count($failures));

foreach ($failures as $failure)
{
    echo "  FAIL {$failure}\n";
}

exit(count($failures) === 0 ? 0 : 1);
