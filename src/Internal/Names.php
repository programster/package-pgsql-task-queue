<?php

/*
 * The rules for the names the package is given, in one place: task types and queue names are identifiers, and group
 * names are looser, as they're often made from other values (e.g. a UUID, or "member-42").
 *
 * @internal - for the package's own code.
 */

declare(strict_types = 1);

namespace Programster\PgsqlTaskQueue\Internal;


final class Names
{
    public const MAX_LENGTH = 200;

    # Letters of either case, digits, "_", "-", "." and ":", starting with a letter or digit, 1 to 200 characters.
    private const IDENTIFIER_PATTERN = '#^[A-Za-z0-9][A-Za-z0-9_.:\-]{0,199}$#D';

    private const IDENTIFIER_RULE = "1 to 200 letters, digits, \"_\", \"-\", \".\" or \":\", starting with a letter or"
        . " digit, with no spaces";


    /**
     * Check a task's type follows the rule for identifiers (IDENTIFIER_RULE).
     * @param string $type
     * @return void
     * @throws \InvalidArgumentException
     */
    public static function assertValidType(string $type) : void
    {
        if (!self::isValidIdentifier($type))
        {
            $rule = self::IDENTIFIER_RULE;
            throw new \InvalidArgumentException("A task's type must be {$rule}, not \"{$type}\".");
        }
    }


    /**
     * Check a queue's name follows the rule for identifiers (IDENTIFIER_RULE).
     * @param string $name
     * @return void
     * @throws \InvalidArgumentException
     */
    public static function assertValidQueueName(string $name) : void
    {
        if (!self::isValidIdentifier($name))
        {
            $rule = self::IDENTIFIER_RULE;
            throw new \InvalidArgumentException("A queue's name must be {$rule}, not \"{$name}\".");
        }
    }


    /**
     * Check a group's name isn't empty, only whitespace, over 200 characters, or holding a null byte, as an empty one
     * is almost certainly a mistake (e.g. an unset variable).
     *
     * @param string $group
     *
     * @return void
     *
     * @throws \InvalidArgumentException
     */
    public static function assertValidGroup(string $group) : void
    {
        if (trim($group) === '' || mb_strlen($group) > self::MAX_LENGTH || str_contains($group, "\0"))
        {
            $max = self::MAX_LENGTH;

            throw new \InvalidArgumentException(
                "A task's group must be 1 to {$max} characters, not just whitespace, and with no null bytes, not"
                . " \"{$group}\"."
            );
        }
    }


    /**
     * Find out whether a name follows the rule for identifiers (IDENTIFIER_RULE).
     * @param string $name
     * @return bool
     */
    private static function isValidIdentifier(string $name) : bool
    {
        return (preg_match(self::IDENTIFIER_PATTERN, $name) === 1);
    }
}
