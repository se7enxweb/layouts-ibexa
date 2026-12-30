<?php

declare(strict_types=1);

namespace Netgen\Layouts\Ibexa\Tests\Persistence\Exchange;

use RuntimeException;

use function count;
use function explode;
use function fclose;
use function fwrite;
use function is_array;
use function is_resource;
use function json_decode;
use function json_encode;
use function proc_close;
use function proc_open;
use function rewind;
use function sprintf;
use function stream_get_contents;
use function tmpfile;

use const JSON_THROW_ON_ERROR;
use const PHP_BINARY;

/**
 * Exponential Layouts in an installed Exponential, in a process of its own for each call: nothing it keeps in memory
 * hides what is in the database.
 */
final class ExponentialLayouts
{
    public function __construct(
        private string $directory,
    ) {}

    /**
     * Runs one operation of the script, see tests/_fixtures/exchange/exponential.php.
     */
    public function run(string $operation, mixed ...$arguments): mixed
    {
        $input = tmpfile();
        $output = tmpfile();
        $errors = tmpfile();
        if ($input === false || $output === false || $errors === false) {
            throw new RuntimeException('There is no place for temporary files');
        }

        fwrite($input, json_encode([[$operation, $arguments]], JSON_THROW_ON_ERROR));
        rewind($input);

        $process = proc_open(
            [PHP_BINARY, '-d', 'memory_limit=1G', __DIR__ . '/../../../_fixtures/exchange/exponential.php'],
            [$input, $output, $errors],
            $pipes,
            $this->directory,
        );
        if (!is_resource($process)) {
            throw new RuntimeException('Exponential could not be started');
        }

        $exitCode = proc_close($process);

        rewind($output);
        rewind($errors);
        $text = (string) stream_get_contents($output);
        $errorText = (string) stream_get_contents($errors);
        fclose($input);
        fclose($output);
        fclose($errors);

        $parts = explode("\nRESULT", $text);
        if ($exitCode !== 0 || count($parts) !== 2) {
            throw new RuntimeException(sprintf("Exponential failed with the code %d in \"%s\":\n%s\n%s", $exitCode, $operation, $text, $errorText));
        }

        // Exponential can print messages at its end
        $results = json_decode(explode("\n", $parts[1])[0], true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($results)) {
            throw new RuntimeException('Exponential gave no list of results');
        }

        return $results[0];
    }

    /**
     * @return array<string, mixed>
     */
    public function runForArray(string $operation, mixed ...$arguments): array
    {
        $result = $this->run($operation, ...$arguments);

        return is_array($result) ? $result : throw new RuntimeException(sprintf('"%s" gave no array', $operation));
    }

    public function runForId(string $operation, mixed ...$arguments): int
    {
        return (int) $this->run($operation, ...$arguments);
    }
}
