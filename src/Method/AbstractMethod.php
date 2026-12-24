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

namespace Distill\Method;

use Distill\Format\FormatInterface;
use Distill\Exception;
use Symfony\Component\Filesystem\Filesystem;

abstract class AbstractMethod implements MethodInterface
{
    const OS_TYPE_UNIX = 1;
    const OS_TYPE_DARWIN = 2;
    const OS_TYPE_CYGWIN = 3;
    const OS_TYPE_WINDOWS = 4;
    const OS_TYPE_BSD = 5;

    protected ?bool $supported = null;

    protected ?int $osType = null;

    protected function getOsType(): int
    {
        if (null === $this->osType) {
            $this->osType = $this->guessType();
        }

        return $this->osType;
    }

    protected function isExitCodeSuccessful(int $code): bool
    {
        return 0 === $code;
    }

    /**
     * {@inheritdoc}
     */
    public static function getName(): string
    {
        $className = static::getClass();
        $className = str_replace('\\', '', $className);
        $className = preg_replace('/^DistillMethod/', '', $className);
        $className = strtolower($className);

        return $className;
    }

    /**
     * Gets an object to work with the filesystem.
     *
     * @return Filesystem
     */
    protected function getFilesystem(): Filesystem
    {
        return new Filesystem();
    }

    /**
     * Checks whether PHP is running on Windows.
     *
     * @return bool Returns TRUE when running on windows, FALSE otherwise
     */
    protected function isWindows(): bool
    {
        return defined('PHP_WINDOWS_VERSION_BUILD');
    }

    /**
     * Guesses OS type.
     *
     * @return int
     */
    protected function guessType(): int
    {
        $os = strtolower(PHP_OS);
        if (false !== strpos($os, 'cygwin')) {
            return self::OS_TYPE_CYGWIN;
        }
        if (false !== strpos($os, 'darwin')) {
            return self::OS_TYPE_DARWIN;
        }
        if (false !== strpos($os, 'bsd')) {
            return self::OS_TYPE_BSD;
        }
        if (0 === strpos($os, 'win')) {
            return self::OS_TYPE_WINDOWS;
        }

        return self::OS_TYPE_UNIX;
    }

    /**
     * {@inheritdoc}
     */
    public static function getUncompressionSpeedLevel(?FormatInterface $format = null): int
    {
        return MethodInterface::SPEED_LEVEL_MIDDLE;
    }

    protected function checkSupport(FormatInterface $format): void
    {
        if (!$this->isSupported()) {
            throw new Exception\Method\MethodNotSupportedException($this);
        }

        if (false === $this->isFormatSupported($format)) {
            throw new Exception\Method\FormatNotSupportedInMethodException($this, $format);
        }
    }
}
