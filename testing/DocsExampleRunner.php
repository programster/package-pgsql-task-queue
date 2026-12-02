<?php

/*
 * Turns a document's examples into a script and runs it, so the docs can't drift from what the code does:
 *
 * - its php code blocks run in order, as one script, in a separate PHP process (so each document can declare its own
 *   classes). Each block runs in a namespace block of its own, so it only has the use statements it gives itself, and
 *   one that's missing fails the test, as it would for a reader who copied the example. Variables carry over from
 *   one block to the next, as an example can say that it uses one from above.
 *
 * - a php block whose first line is "// Throws SomeException" must throw that exception (which can be given by its
 *   short name, for the package's own exceptions).
 *
 * - a line that connects to the database (e.g. $connection = PgSqlConnection::create(...)) connects to the test
 *   database instead (see TestDatabase), and the document starts with the default "task_queue" schema dropped, so each
 *   document's examples start with an empty queue.
 */

namespace Programster\PgsqlTaskQueue\Testing;


final readonly class DocsExampleRunner
{
    private string $m_repositoryDirectory;


    /**
     * @param string $repositoryDirectory - the package's root folder, which holds vendor/autoload.php.
     */
    public function __construct(string $repositoryDirectory)
    {
        $this->m_repositoryDirectory = $repositoryDirectory;
    }


    /**
     * Count the php code blocks in a document, so a test can tell whether there's anything to run.
     * @param string $documentPath - the Markdown file.
     * @return int
     */
    public function countExamples(string $documentPath): int
    {
        return count($this->getPhpBlocks($documentPath));
    }


    /**
     * Run a document's examples, and throw if they fail.
     * @param string $documentPath - the Markdown file.
     * @return void
     * @throws \Exception - if the script fails, with its output.
     */
    public function run(string $documentPath): void
    {
        $script = $this->buildScript($this->getPhpBlocks($documentPath));
        $scriptPath = tempnam(sys_get_temp_dir(), 'pgsql-task-queue-docs-');

        if ($scriptPath === false)
        {
            throw new \Exception("Couldn't create a temporary file for the examples in {$documentPath}.");
        }

        file_put_contents($scriptPath, $script);

        $command = escapeshellarg(PHP_BINARY) . ' --define zend.assertions=1 --define assert.exception=1 '
            . escapeshellarg($scriptPath) . ' 2>&1';

        exec($command, $outputLines, $exitCode);
        unlink($scriptPath);

        if ($exitCode !== 0)
        {
            $output = implode("\n", array_slice($outputLines, -20));
            $name = basename($documentPath);
            throw new \Exception("The examples in {$name} failed (exit code {$exitCode}):\n{$output}");
        }
    }


    /**
     * Get the contents of a document's php code blocks, in order.
     * @param string $documentPath - the Markdown file.
     * @return list<string>
     * @throws \Exception - if the document can't be read.
     */
    private function getPhpBlocks(string $documentPath): array
    {
        $markdown = file_get_contents($documentPath);

        if ($markdown === false)
        {
            throw new \Exception("Couldn't read {$documentPath}.");
        }

        preg_match_all('/^```php\n(.*?)^```/ms', $markdown, $matches);
        return $matches[1];
    }


    /**
     * Build the script for a document's examples, with each block in a global namespace block of its own, so each has
     * only the use statements it gives itself.
     *
     * @param list<string> $blocks - the php code blocks.
     *
     * @return string
     */
    private function buildScript(array $blocks): string
    {
        $autoloader = var_export($this->m_repositoryDirectory . '/vendor/autoload.php', true);

        $script = "<?php\n\nnamespace\n{\nrequire_once({$autoloader});\n"
            . "\\Programster\\PgsqlTaskQueue\\Testing\\TestDatabase::get()"
            . "->query('DROP SCHEMA IF EXISTS task_queue CASCADE');\n}\n\n";

        foreach ($blocks as $block)
        {
            $script .= "namespace\n{\n" . $this->prepareBlock($block) . "\n}\n\n";
        }

        return $script;
    }


    /**
     * Prepare one block to go in the script: remove what the script already has (the opening tag and the autoloader),
     * move its use statements to the top (as the check below wraps the rest), connect to the test database, and if it
     * should throw, check that it does.
     *
     * @param string $block - the block's code.
     *
     * @return string
     */
    private function prepareBlock(string $block): string
    {
        $useLines = [];
        $keptLines = [];

        foreach (explode("\n", $block) as $line)
        {
            $isOpeningTag = (trim($line) === '<?php');
            $isAutoloader = str_contains($line, 'vendor/autoload.php');

            if (preg_match('#^(\s*)(\$\w+) = PgSqlConnection::create\(#', $line, $matches) === 1)
            {
                $connect = '\\Programster\\PgsqlTaskQueue\\Testing\\TestDatabase::connect()';
                $keptLines[] = "{$matches[1]}{$matches[2]} = {$connect};";
            }
            elseif (preg_match('#^use [^(]#', $line) === 1)
            {
                $useLines[] = $line;
            }
            elseif (!$isOpeningTag && !$isAutoloader)
            {
                $keptLines[] = $line;
            }
        }

        $code = implode("\n", $keptLines);

        if (preg_match('#^\s*// Throws (\S+)#', $code, $matches) === 1)
        {
            $exception = var_export($matches[1], true);

            $code = "\$threw = false;\ntry\n{\n{$code}\n}\ncatch (\\Throwable \$e)\n{\n"
                . "    \$expected = class_exists({$exception}) ? {$exception} "
                . ": 'Programster\\\\PgsqlTaskQueue\\\\Exceptions\\\\' . {$exception};\n"
                . "    if (!(\$e instanceof \$expected)) { throw \$e; }\n"
                . "    \$threw = true;\n}\n"
                . "if (!\$threw) { throw new \\Exception('Expected ' . {$exception} . ' to be thrown.'); }";
        }

        return implode("\n", $useLines) . "\n" . $code;
    }
}
