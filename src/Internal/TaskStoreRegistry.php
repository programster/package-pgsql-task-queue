<?php

/*
 * Every connection's stores, so TaskStore::getInstance() gives the same store for the same connection and schema. It's
 * a WeakMap, keyed by the connection object, so a connection's stores are kept only as long as the connection is.
 *
 * @internal - for TaskStore.
 */

declare(strict_types = 1);

namespace Programster\PgsqlTaskQueue\Internal;


use Programster\PgsqlLib\PgSqlConnection;
use Programster\PgsqlTaskQueue\Internal\Collections\TaskStoreMap;


final class TaskStoreRegistry
{
    /** @var \WeakMap<PgSqlConnection, TaskStoreMap>|null - each connection's stores, made the first time it's used. */
    private static ?\WeakMap $s_storesByConnection = null;


    /**
     * Get a connection's stores, by their schemas, to find one in, or add one to.
     * @param PgSqlConnection $connection
     * @return TaskStoreMap
     */
    public static function getStoresFor(PgSqlConnection $connection) : TaskStoreMap
    {
        if (self::$s_storesByConnection === null)
        {
            self::$s_storesByConnection = new \WeakMap();
        }

        if (!self::$s_storesByConnection->offsetExists($connection))
        {
            self::$s_storesByConnection->offsetSet($connection, new TaskStoreMap());
        }

        return self::$s_storesByConnection->offsetGet($connection);
    }
}
