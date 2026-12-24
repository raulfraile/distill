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

use Distill\Format\FormatInterface;
use Distill\Method\MethodInterface;
use Distill\Method\AbstractMethod;

abstract class AbstractCommandMethod extends AbstractMethod
{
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
    protected function executeCommand(string $command, & $output = null): int
    {
        exec($command.' 2>&1', $output, $code);

        return $code;
    }

    /**
     * {@inheritdoc}
     */
    public static function getUncompressionSpeedLevel(?FormatInterface $format = null): int
    {
        return MethodInterface::SPEED_LEVEL_HIGH;
    }
}
