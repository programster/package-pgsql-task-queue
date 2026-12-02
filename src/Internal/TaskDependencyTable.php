<?php

/*
 * The only place that knows the SQL for the task_dependency table, which links each task to the tasks it depends on.
 * TaskTable makes it, and it always runs inside TaskTable's transactions, never in one of its own. Where an operation
 * needs both tables in one statement, it gives its part of the SQL (e.g. getSelectDependentIdsSql()), for TaskTable to
 * build the statement with, so neither class has SQL for the other's table. Every value in the SQL it gives is
 * checked or escaped by the method that gives it, so a caller can't get it wrong.
 *
 * @internal - for TaskTable, and TaskStore's getCreateTablesSql().
 */

declare(strict_types = 1);

namespace Programster\PgsqlTaskQueue\Internal;


use Programster\PgsqlLib\PgSqlConnection;


final readonly class TaskDependencyTable
{
    private PgSqlConnection $m_connection;
    private string $m_dependencyTable;


    /**
     * @param PgSqlConnection $connection
     * @param string $schema - the schema the table is in, which TaskTable has checked is a lowercase identifier.
     */
    public function __construct(PgSqlConnection $connection, string $schema)
    {
        $this->m_connection = $connection;
        $this->m_dependencyTable = $connection->escapeIdentifier($schema) . '."task_dependency"';
    }


    /**
     * Get the SQL that creates the table and its index, if they don't exist.
     * @param string $schema - the schema to create it in.
     * @return string - several statements, separated by semicolons.
     * @throws \InvalidArgumentException - if the schema isn't 1 to 63 lowercase letters, digits and underscores.
     */
    public static function getCreateTableSql(string $schema) : string
    {
        $s = TaskTable::getSchemaSql($schema);
        $taskTable = TaskTable::getTableNameSql($schema);

        return <<<SQL
            CREATE TABLE IF NOT EXISTS {$s}.task_dependency (
                task_id UUID NOT NULL REFERENCES {$taskTable} (id) ON DELETE CASCADE,
                depends_on_id UUID NOT NULL REFERENCES {$taskTable} (id) ON DELETE CASCADE,
                PRIMARY KEY (task_id, depends_on_id)
            );

            -- Finding the tasks that wait for one that has just finished.
            CREATE INDEX IF NOT EXISTS task_dependency_depends_on_idx ON {$s}.task_dependency (depends_on_id);
            SQL;
    }


    /**
     * Record the tasks a newly added task depends on.
     * @param string $taskId - the task's ID.
     * @param list<string> $dependencyIds - the IDs of the tasks it depends on.
     * @return void
     */
    public function insertDependencies(string $taskId, array $dependencyIds) : void
    {
        $dependencyQuery = <<<SQL
            INSERT INTO {$this->m_dependencyTable} (task_id, depends_on_id)
            SELECT $1::uuid, unnest($2::uuid[])
            SQL;

        $dependencyParams = [$taskId, SqlValues::formatTextArray($dependencyIds)];
        $this->m_connection->query($dependencyQuery, $dependencyParams);
    }


    /**
     * Get a complete subquery that selects the IDs of the tasks a task depends on, for TaskTable to embed in a query of
     * its own. The ID is escaped here, as a UUID literal, so the SQL is safe whatever it's given: one that isn't a UUID
     * makes the query fail, rather than run.
     *
     * @param string $taskId - the task's ID.
     *
     * @return string
     *
     * @throws \RuntimeException - if the ID can't be escaped.
     */
    public function getSelectDependsOnIdsSql(string $taskId) : string
    {
        $id = $this->escapeUuid($taskId);
        return "SELECT depends_on_id FROM {$this->m_dependencyTable} WHERE task_id = {$id}";
    }


    /**
     * Get a complete subquery that selects the IDs of the tasks that depend on a task, for TaskTable to embed in a
     * query of its own, so a task's dependents are changed in the same statement that finds them. The ID is escaped
     * here, as a UUID literal, so the SQL is safe whatever it's given: one that isn't a UUID makes the query fail,
     * rather than run.
     *
     * @param string $taskId - the task's ID.
     *
     * @return string
     *
     * @throws \RuntimeException - if the ID can't be escaped.
     */
    public function getSelectDependentIdsSql(string $taskId) : string
    {
        $id = $this->escapeUuid($taskId);
        return "SELECT task_id FROM {$this->m_dependencyTable} WHERE depends_on_id = {$id}";
    }


    /**
     * Escape a task's ID as a quoted literal, cast to a UUID, using the connection, for the SQL this gives out.
     * @param string $taskId
     * @return string - e.g. '019a8f2e-5c1b-7d3a-9e4f-0b6c2d8a1f37'::uuid
     * @throws \RuntimeException - if it can't be escaped.
     */
    private function escapeUuid(string $taskId) : string
    {
        $literal = pg_escape_literal($this->m_connection->getResource(), $taskId);

        if ($literal === false)
        {
            throw new \RuntimeException("A task's ID couldn't be escaped for a query.");
        }

        return "{$literal}::uuid";
    }
}
