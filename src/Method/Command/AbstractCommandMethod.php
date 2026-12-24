<?php

/*
 * This file is part of the Distill package.
 *
 * (c) Raul Fraile <raulfraile@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Distill\Method\Command;

use Distill\Entry;
use Distill\Exception\Method\OperationNotSupportedException;
use Distill\ExtractOptions;
use Distill\Format\FormatInterface;
use Distill\Format\Simple\Arj;
use Distill\Format\Simple\Rar;
use Distill\Format\Simple\X7z;
use Distill\Format\Simple\Zip;
use Distill\Method\AbstractMethod;
use Distill\Method\MethodInterface;
use Distill\Method\OptionsMethodInterface;
use Distill\Method\OptionsTrait;

abstract class AbstractCommandMethod extends AbstractMethod implements OptionsMethodInterface
{
    use OptionsTrait;

    /**
     * Input for the commands executed with options. Passwords go here, as other users can see the parameters.
     * @var string|null
     */
    protected ?string $input = null;

    /**
     * Checks whether the command exists in the system.
     * @param string $command    Command to be checked.
     * @param string $binaryPath Binary path.
     *
     * @return bool Returns TRUE when successful, FALSE otherwise
     */
    protected function existsCommand(string $command, & $binaryPath = null): bool
    {
        if (!function_exists('exec')) {
            return false;
        }

        if ($this->isWindows()) {
            return false;
        }

        exec('command -v '.$command.' 2>&1', $output, $code);

        if (0 != $code) {
            return false;
        }

        $binaryPath = $output[0];

        return 0 === $code;
    }

    /**
     * Executes a command.
     * @param string $command Command.
     * @param array  $output  Command output lines.
     *
     * @return int Exit code.
     */
    protected function executeCommand(string $command, & $output = null, ?string $directory = null): int
    {
        if (null !== $this->guard) {
            return $this->executeGuardedCommand($command, $output, $directory);
        }

        $prefix = null === $directory ? '' : 'cd '.escapeshellarg($directory).' && ';
        exec($prefix.'{ '.$command.'; } 2>&1', $output, $code);

        return $code;
    }

    /**
     * Executes a command, stopping it if the files exceed the limits.
     *
     * No file can exceed the maximum size, but several files together may do it for a moment, as they are checked
     * periodically.
     * @param string      $command   Command
     * @param string[]    $output    Output
     * @param string|null $directory Working directory
     *
     * @return int Exit code.
     */
    protected function executeGuardedCommand(string $command, & $output, ?string $directory): int
    {
        $limit = '';
        if (null !== $this->guard->getMaxSize()) {
            // in blocks of 512 bytes, with one more to be able to know that the limit was exceeded
            $limit = 'ulimit -f '.(intdiv($this->guard->getMaxSize(), 512) + 1).' 2> /dev/null; ';
        }

        // with exec the process is the command itself, instead of a shell that could not stop it
        $process = proc_open(
            $limit.'exec '.$command,
            [null === $this->input ? ['file', '/dev/null', 'r'] : ['pipe', 'r'], ['pipe', 'w'], ['redirect', 1]],
            $pipes,
            $directory
        );
        if (false === $process) {
            throw new \RuntimeException('Failed to execute the command');
        }

        if (null !== $this->input) {
            @fwrite($pipes[0], $this->input);
            fclose($pipes[0]);
        }

        stream_set_blocking($pipes[1], false);
        $contents = '';
        $nextCheck = 0;
        $status = ['running' => true, 'exitcode' => -1];

        try {
            do {
                $status = proc_get_status($process);

                $read = [$pipes[1]];
                $write = $except = null;
                if ($status['running'] && !feof($pipes[1])) {
                    stream_select($read, $write, $except, 0, 10000);
                } elseif ($status['running']) {
                    usleep(10000);
                }

                // it must be read for the command to continue, but there is no need to keep everything
                while ('' !== $data = (string) fread($pipes[1], 65536)) {
                    $contents = substr($contents.$data, 0, 65536);
                }

                $start = microtime(true);
                if ($status['running'] && $start >= $nextCheck) {
                    $this->guard->checkDirectory();
                    // with many files, avoid spending most of the time on this
                    $nextCheck = microtime(true) + max(0.02, 2 * (microtime(true) - $start));
                }
            } while ($status['running']);
        } finally {
            if ($status['running']) {
                proc_terminate($process, 9);
            }
            fclose($pipes[1]);
            proc_close($process);
        }

        $this->guard->checkDirectory();
        if ('' !== $contents) {
            $output = array_merge($output ?? [], explode("\n", rtrim($contents)));
        }

        return $status['exitcode'];
    }

    /**
     * Executes a command that writes the contents of a single file to its output.
     * @param string $command  Command, without the file
     * @param string $file     Compressed file
     * @param string $location Path of the extracted file
     *
     * @return int Exit code.
     */
    protected function executeDecompressor(string $command, string $file, string $location): int
    {
        $code = $this->executeCommand(sprintf('%s %s > %s', $command, escapeshellarg($file), escapeshellarg($location)));

        if (0 === $code) {
            // as these commands do when they write the file themselves
            @touch($location, filemtime($file));
            @chmod($location, fileperms($file) & 0777);
        } else {
            @unlink($location);
        }

        return $code;
    }

    /**
     * Executes a command and gets its whole output, exactly as it is.
     * @param string      $command Command
     * @param string      $output  Output
     * @param string|null $input   Input
     * @param string      $errors  Error output
     *
     * @return int Exit code.
     */
    protected function captureCommand(
        string $command,
        & $output,
        #[\SensitiveParameter] ?string $input = null,
        & $errors = null
    ): int {
        $errorsFile = tmpfile();
        $process = proc_open($command, [
            null === $input ? ['file', '/dev/null', 'r'] : ['pipe', 'r'],
            ['pipe', 'w'],
            $errorsFile,
        ], $pipes);
        if (false === $process) {
            throw new \RuntimeException('Failed to execute the command');
        }

        if (null !== $input) {
            @fwrite($pipes[0], $input);
            fclose($pipes[0]);
        }
        $output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $code = proc_close($process);

        rewind($errorsFile);
        $errors = (string) stream_get_contents($errorsFile);

        return $code;
    }

    /**
     * Checks whether the output of a failed command says that the password is wrong.
     * @param string $output Output
     *
     * @return bool
     */
    protected function isPasswordError(string $output): bool
    {
        return 1 === preg_match('/(wrong|incorrect) password|password is incorrect/i', $output);
    }

    /**
     * Formats a name for a file with a list of names.
     * @param string $name Name.
     *
     * @return string|null Text for the list, NULL if the command would select other files, or none.
     */
    protected function formatName(string $name): ?string
    {
        return 1 === preg_match('/[*?"\r]|^[\s@]|^\/\/|\s$/', $name) ? null : $name;
    }

    /**
     * Writes the names of the selected files, one on each line, for the commands that read them from a file.
     * @param Entry[]         $entries Contents of the file.
     * @param string          $target  Directory where the files will be extracted.
     * @param FormatInterface $format  Format.
     *
     * @throws OperationNotSupportedException If a file cannot be selected without selecting others.
     *
     * @return resource|null Temporary file, NULL if no files are selected.
     */
    protected function createNamesFile(array $entries, string $target, FormatInterface $format)
    {
        $names = '';
        foreach ($entries as $entry) {
            if (!$this->options->matches($entry->name)) {
                continue;
            }

            if (Entry::TYPE_DIRECTORY !== $entry->type) {
                $names .= ($this->formatName($entry->name) ?? throw new OperationNotSupportedException(
                    $format,
                    sprintf('select the file "%s" of', $entry->name)
                ))."\n";
            } elseif (!in_array('..', preg_split('#[/\\\\]#', $entry->name), true)) {
                // the commands would extract everything inside, even what is excluded
                $this->getFilesystem()->mkdir($target.DIRECTORY_SEPARATOR.$entry->name);
            }
        }

        if ('' === $names) {
            return null;
        }

        $namesFile = tmpfile();
        fwrite($namesFile, $names);

        return $namesFile;
    }

    /**
     * {@inheritdoc}
     */
    public function supportsOptions(FormatInterface $format, ExtractOptions $options): bool
    {
        if ($format instanceof Zip || $format instanceof X7z || $format instanceof Rar || $format instanceof Arj) {
            // other formats do not have passwords
            if (null !== $options->password) {
                return false;
            }
        }

        return function_exists('proc_open') && !$options->hasFilters();
    }

    /**
     * {@inheritdoc}
     */
    public static function getUncompressionSpeedLevel(?FormatInterface $format = null): int
    {
        return MethodInterface::SPEED_LEVEL_HIGH;
    }

    /**
     * Parses a size printed by a command.
     * @param string $size Size, or an empty string.
     *
     * @return int|null
     */
    protected function parseSize(string $size): ?int
    {
        return 1 === preg_match('/^\d{1,18}$/', $size) ? (int) $size : null;
    }

    /**
     * Parses a date printed by a command, in UTC.
     * @param string $date Date, which may have decimals, or an empty string.
     *
     * @return \DateTimeImmutable|null
     */
    protected function parseDate(string $date): ?\DateTimeImmutable
    {
        if (1 !== preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d/', $date, $matches)) {
            return null;
        }

        return \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $matches[0], new \DateTimeZone('UTC')) ?: null;
    }
}
