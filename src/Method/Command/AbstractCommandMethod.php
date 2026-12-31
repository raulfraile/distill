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
use Distill\Method\ListMethodInterface;
use Distill\Method\MethodInterface;
use Distill\Method\OptionsMethodInterface;
use Distill\Method\OptionsTrait;

abstract class AbstractCommandMethod extends AbstractMethod implements OptionsMethodInterface
{
    use OptionsTrait;

    /**
     * Paths of the commands, or FALSE if they are not installed, for each value of the PATH variable. They are shared by all
     * the objects, as each search runs a process.
     * @var array<string, array<string, string|false>>
     */
    private static array $commands = [];

    /**
     * Commands supported on Windows, and their directories inside the one for programs.
     */
    private const WINDOWS_DIRECTORIES = [
        '7z' => '7-Zip',
        'unrar' => 'WinRAR',
    ];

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
        if ($this->isWindows()) {
            $binaryPath = $this->findWindowsCommand($command);

            return null !== $binaryPath && function_exists('proc_open');
        }

        if (!function_exists('exec')) {
            return false;
        }

        $path = self::$commands[(string) getenv('PATH')][$command] ??= $this->findCommand($command);
        if (false === $path) {
            return false;
        }

        $binaryPath = $path;

        return true;
    }

    /**
     * Finds a command.
     * @param string $command Command.
     *
     * @return string|false Path, FALSE if it is not installed.
     */
    private function findCommand(string $command): string|false
    {
        exec('command -v '.$command.' 2>&1', $output, $code);

        return 0 === $code ? $output[0] : false;
    }

    /**
     * Finds a command on Windows. The programs there do not usually add themselves to the PATH.
     * @param string $command Command.
     *
     * @return string|null Path, NULL if it is not installed or not supported on Windows.
     */
    protected function findWindowsCommand(string $command): ?string
    {
        if ('bsdtar' === $command) {
            // it is part of Windows. The tar command of the PATH may be a different one
            $path = getenv('SystemRoot').'\\System32\\tar.exe';

            return '' !== (string) getenv('SystemRoot') && @is_file($path) ? $path : null;
        }

        if (!isset(self::WINDOWS_DIRECTORIES[$command])) {
            return null;
        }

        $directories = [];
        // first, as the ones in the PATH may be wrappers that leave the real command running when they are stopped
        foreach (['ProgramW6432', 'ProgramFiles', 'ProgramFiles(x86)'] as $variable) {
            if ('' !== (string) getenv($variable)) {
                $directories[] = getenv($variable).'\\'.self::WINDOWS_DIRECTORIES[$command];
            }
        }
        foreach (explode(';', (string) getenv('PATH')) as $directory) {
            // only absolute paths, to never run a program from the current directory
            if (1 === preg_match('#^([a-z]:)?[/\\\\]#i', $directory = trim($directory, ' "'))) {
                $directories[] = $directory;
            }
        }

        foreach ($directories as $directory) {
            $path = rtrim($directory, '/\\').'\\'.$command.'.exe';
            if (@is_file($path)) {
                return $path;
            }
        }

        return null;
    }

    /**
     * Escapes an argument for the shell. escapeshellarg() removes the bytes that are not valid in the current locale, so
     * the command could use a different file.
     * @param string $argument Argument.
     *
     * @return string
     */
    protected function escape(string $argument): string
    {
        if (str_contains($argument, "\0")) {
            throw new \ValueError('The arguments of a command cannot have null bytes');
        }

        return "'".str_replace("'", "'\\''", $argument)."'";
    }

    /**
     * Creates a command with its arguments.
     * @param string   $command   Command.
     * @param string[] $arguments Arguments, without escaping them.
     *
     * @return string|string[] Escaped command, or a list on Windows. It is executed without a shell there, as it is
     *                         not possible to escape all the characters.
     */
    protected function createCommand(string $command, array $arguments): string|array
    {
        if ($this->isWindows()) {
            return [$this->findWindowsCommand($command) ?? $command, ...$arguments];
        }

        return implode(' ', array_map($this->escape(...), [$command, ...$arguments]));
    }

    /**
     * Executes a command.
     * @param string|string[] $command   Command. A list is executed without a shell.
     * @param string[]|null   $output    Command output lines.
     * @param string|null     $directory Working directory.
     *
     * @return int Exit code.
     */
    protected function executeCommand(string|array $command, & $output = null, ?string $directory = null): int
    {
        if (null !== $this->guard || is_array($command)) {
            return $this->executeProcess($command, $output, $directory);
        }

        $prefix = null === $directory ? '' : 'cd '.$this->escape($directory).' && ';
        exec($prefix.'{ '.$command.'; } 2>&1', $output, $code);

        return $code;
    }

    /**
     * Executes a command, stopping it if the files exceed the limits.
     *
     * No file can exceed the maximum size, except on Windows, but several files together may do it for a moment, as
     * they are checked periodically.
     * @param string|string[] $command   Command
     * @param string[]|null   $output    Output
     * @param string|null     $directory Working directory
     *
     * @return int Exit code.
     */
    protected function executeProcess(string|array $command, & $output, ?string $directory): int
    {
        if (is_string($command)) {
            // with exec the process is the command itself, instead of a shell that could not stop it
            $command = 'exec '.$command;
            if (null !== $this->guard?->getMaxSize()) {
                // in blocks of 512 bytes, with one more to be able to know that the limit was exceeded
                $command = 'ulimit -f '.(intdiv($this->guard->getMaxSize(), 512) + 1).' 2> /dev/null; '.$command;
            }
        }

        // on Windows it is not possible to read from a pipe without waiting
        $outputFile = $this->isWindows() ? tmpfile() : null;
        if (false === $outputFile) {
            throw new \RuntimeException('Failed to create a temporary file');
        }
        $process = proc_open(
            $command,
            // @phpstan-ignore argument.type (it does not know the redirections)
            [$this->getInputDescriptor($this->input), $outputFile ?? ['pipe', 'w'], ['redirect', 1]],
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

        if (null === $outputFile) {
            stream_set_blocking($pipes[1], false);
        }
        $contents = '';
        $nextCheck = 0;
        $status = ['running' => true, 'exitcode' => -1];

        try {
            do {
                $status = proc_get_status($process);

                if ($status['running']) {
                    $read = [$pipes[1] ?? null];
                    $write = $except = null;
                    if (null === $outputFile && !feof($pipes[1])) {
                        stream_select($read, $write, $except, 0, 10000);
                    } else {
                        usleep(10000);
                    }
                }

                // it must be read for the command to continue, but there is no need to keep everything
                while (null === $outputFile && '' !== $data = (string) fread($pipes[1], 65536)) {
                    $contents = substr($contents.$data, 0, 65536);
                }

                $start = microtime(true);
                if ($status['running'] && $start >= $nextCheck) {
                    $this->guard?->checkDirectory();
                    // with many files, avoid spending most of the time on this
                    $nextCheck = microtime(true) + max(0.02, 2 * (microtime(true) - $start));
                }
            } while ($status['running']);
        } finally {
            if ($status['running']) {
                proc_terminate($process, 9);
            }
            if (null === $outputFile) {
                fclose($pipes[1]);
            }
            proc_close($process);
        }

        $this->guard?->checkDirectory();
        if (null !== $outputFile) {
            $contents = str_replace("\r\n", "\n", $this->readFromStart($outputFile, 65536));
        }
        if ('' !== $contents) {
            $output = array_merge($output ?? [], explode("\n", rtrim($contents)));
        }

        return $status['exitcode'];
    }

    /**
     * Reads a file that was written by a process.
     * @param resource $file   File handler.
     * @param int|null $length Maximum length.
     *
     * @return string
     */
    private function readFromStart($file, ?int $length = null): string
    {
        // the position is shared with the process, and PHP does not know that it has changed
        rewind($file);

        return (string) stream_get_contents($file, $length);
    }

    /**
     * Gets the descriptor for the input of a process.
     * @param string|null $input Input, NULL if there is not any.
     *
     * @return list<string>
     */
    private function getInputDescriptor(#[\SensitiveParameter] ?string $input): array
    {
        if (null !== $input) {
            return ['pipe', 'r'];
        }

        return ['file', $this->isWindows() ? 'NUL' : '/dev/null', 'r'];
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
        $code = $this->executeCommand(sprintf('%s %s > %s', $command, $this->escape($file), $this->escape($location)));

        if (0 === $code) {
            // as these commands do when they write the file themselves
            @touch($location, filemtime($file));
            @chmod($location, fileperms($file) & 0o777);
        } else {
            @unlink($location);
        }

        return $code;
    }

    /**
     * Executes a command and gets its whole output. Dates are printed in UTC, except on Windows.
     * @param string|string[] $command Command
     * @param string          $output  Output
     * @param string|null     $input   Input
     * @param string          $errors  Error output
     *
     * @return int Exit code.
     */
    protected function captureCommand(
        string|array $command,
        & $output,
        #[\SensitiveParameter]
        ?string $input = null,
        & $errors = null
    ): int {
        [$code, $outputFile, $errors] = $this->captureToFile($command, $input);
        $output = $this->readFromStart($outputFile);
        if ($this->isWindows()) {
            $output = str_replace("\r\n", "\n", $output);
        }

        return $code;
    }

    /**
     * Executes a command and saves its output to a temporary file, as it may be very long.
     * @param string|string[] $command Command
     * @param string|null     $input   Input
     *
     * @return array{0: int, 1: resource, 2: string} Exit code, file handler of the output, and error output.
     */
    protected function captureToFile(string|array $command, #[\SensitiveParameter] ?string $input = null): array
    {
        if (is_string($command)) {
            // if there is a limit of files, a list of 256 MB is not reasonable
            $limit = null === $this->entryFilter ? '' : 'ulimit -f 524288 2> /dev/null; ';
            $command = 'export TZ=UTC; '.$limit.'exec '.$command;
        }

        $outputFile = tmpfile();
        $errorsFile = tmpfile();
        $process = proc_open($command, [$this->getInputDescriptor($input), $outputFile, $errorsFile], $pipes);
        if (false === $process) {
            throw new \RuntimeException('Failed to execute the command');
        }

        if (null !== $input) {
            @fwrite($pipes[0], $input);
            fclose($pipes[0]);
        }
        $code = proc_close($process);
        rewind($outputFile);

        return [$code, $outputFile, $this->readFromStart($errorsFile)];
    }

    /**
     * Reads the blocks of a list, one by one.
     * @param resource $file   File handler, at the start of the list.
     * @param string   $prefix Text at the start of the first line of each block.
     * @param string   $ignore Pattern for the text to ignore at the start of a line.
     *
     * @return \Generator<string> Blocks, without the prefix.
     */
    protected function readBlocks($file, string $prefix, string $ignore = ''): \Generator
    {
        $block = null;
        while (false !== $line = fgets($file)) {
            if ($this->isWindows()) {
                $line = str_replace("\r\n", "\n", $line);
            }
            if ('' !== $ignore) {
                $line = preg_replace($ignore, '', $line);
            }

            if (str_starts_with($line, $prefix)) {
                if (null !== $block) {
                    yield $block;
                }
                $block = substr($line, strlen($prefix));
            } elseif (null !== $block) {
                $block .= $line;
            }
        }

        if (null !== $block) {
            yield $block;
        }
    }

    /**
     * Normalizes a name printed by a command, as they use the separator of the system.
     * @param string $name Name.
     *
     * @return string
     */
    protected function normalizeName(string $name): string
    {
        return $this->isWindows() ? str_replace('\\', '/', $name) : $name;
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
     * Lists only the files selected by the options.
     * @param string          $file   Compressed file.
     * @param FormatInterface $format Format.
     *
     * @return Entry[]
     */
    protected function listSelectedEntries(string $file, FormatInterface $format): array
    {
        \assert($this instanceof ListMethodInterface);
        $this->setEntryFilter(fn(Entry $entry): bool => $this->options->matches($entry->name));
        try {
            return $this->listEntries($file, $format, $this->options->password);
        } finally {
            $this->setEntryFilter(null);
        }
    }

    /**
     * Writes the names of the selected files, one on each line, for the commands that read them from a file.
     * @param Entry[]         $entries Contents of the file.
     * @param string          $target  Directory where the files will be extracted.
     * @param FormatInterface $format  Format.
     *
     * @throws OperationNotSupportedException If a file cannot be selected without selecting others.
     *
     * @return string|null Path of the file, which must be deleted. NULL if no files are selected.
     */
    protected function createNamesFile(array $entries, string $target, FormatInterface $format): ?string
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

        $namesFile = tempnam(sys_get_temp_dir(), 'distill');
        file_put_contents($namesFile, $names);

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
     * Parses a date printed by a command, in UTC. On Windows they are in the local time of the system, which PHP does
     * not know.
     * @param string $date Date, which may have decimals, or an empty string.
     *
     * @return \DateTimeImmutable|null
     */
    protected function parseDate(string $date): ?\DateTimeImmutable
    {
        if ($this->isWindows() || 1 !== preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d/', $date, $matches)) {
            return null;
        }

        return \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $matches[0], new \DateTimeZone('UTC')) ?: null;
    }
}
