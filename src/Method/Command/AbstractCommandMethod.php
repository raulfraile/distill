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

use Distill\ExtractOptions;
use Distill\Format\FormatInterface;
use Distill\Method\AbstractMethod;
use Distill\Method\MethodInterface;
use Distill\Method\OptionsMethodInterface;
use Distill\Method\OptionsTrait;

abstract class AbstractCommandMethod extends AbstractMethod implements OptionsMethodInterface
{
    use OptionsTrait;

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
            [['file', '/dev/null', 'r'], ['pipe', 'w'], ['redirect', 1]],
            $pipes,
            $directory
        );
        if (false === $process) {
            throw new \RuntimeException('Failed to execute the command');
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
     * @param string $command Command
     * @param string $output  Output
     *
     * @return int Exit code.
     */
    protected function captureCommand(string $command, & $output): int
    {
        $pipe = popen($command.' 2> /dev/null < /dev/null', 'r');
        if (false === $pipe) {
            throw new \RuntimeException('Failed to execute the command');
        }
        $output = (string) stream_get_contents($pipe);

        return pclose($pipe);
    }

    /**
     * {@inheritdoc}
     */
    public function supportsOptions(FormatInterface $format, ExtractOptions $options): bool
    {
        return function_exists('proc_open');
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
