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

use Distill\Exception\IO\Input\FileCorruptedException;
use Distill\Format;

/**
 * Extracts files from bzip2 archives.
 *
 * @author Raul Fraile <raulfraile@gmail.com>
 */
class GnuTar extends AbstractCommandMethod
{
    public const EXIT_CODE_OK = 0;
    public const EXIT_CODE_SOME_FILES_DIFFER = 1;
    public const EXIT_CODE_FATAL_ERROR = 2;

    /**
     * Option for each compression, and the commands that GNU tar can use to decompress it.
     */
    private const COMPRESSIONS = [
        Format\Composed\TarBz2::class => ['-j', ['bzip2', 'lbzip2']],
        Format\Composed\TarGz::class => ['-z', ['gzip']],
        Format\Composed\TarXz::class => ['-J', ['xz']],
        Format\Composed\TarZst::class => ['--zstd', ['zstd']],
        Format\Composed\TarLzma::class => ['--lzma', ['lzma', 'xz']],
        Format\Composed\TarLz::class => ['--lzip', ['lzip']],
        // gzip can read them, and it is more common than the compress command that -Z needs
        Format\Composed\TarZ::class => ['--use-compress-program=gzip', ['gzip']],
    ];

    /**
     * Whether it is GNU tar, instead of the one in BusyBox.
     */
    private bool $isGnu = false;

    /**
     * Whether each compression is supported.
     * @var bool[]
     */
    protected array $supportedCompressions = [];

    /**
     * {@inheritdoc}
     */
    public function extract(string $file, string $target, Format\FormatInterface $format): bool
    {
        $this->checkSupport($format);

        $this->getFilesystem()->mkdir($target);

        $command = sprintf(
            'tar %s %s -xvf %s -C %s',
            self::COMPRESSIONS[$format::getClass()][0] ?? '',
            // these options are only different for the root user
            $this->isGnu ? '--no-same-owner --no-same-permissions' : '',
            $this->escape($file),
            $this->escape($target)
        );

        $exitCode = $this->executeCommand($command);

        if (self::EXIT_CODE_FATAL_ERROR === $exitCode || self::EXIT_CODE_SOME_FILES_DIFFER === $exitCode) {
            throw new FileCorruptedException($file, FileCorruptedException::SEVERITY_HIGH);
        }

        return self::EXIT_CODE_OK === $exitCode;
    }

    /**
     * {@inheritdoc}
     */
    public function isSupported(): bool
    {
        if (null === $this->supported) {
            $this->supported = false;
            if ($this->existsCommand('tar')) {
                $this->executeCommand('tar --version', $version);
                // there is another method for it
                $this->supported = !str_contains(implode('', $version ?? []), 'bsdtar');
                $this->isGnu = str_contains(implode('', $version ?? []), 'GNU tar');
            }
        }

        return $this->supported;
    }

    /**
     * {@inheritdoc}
     */
    public static function getClass(): string
    {
        return self::class;
    }

    /**
     * {@inheritdoc}
     */
    public function isFormatSupported(?Format\FormatInterface $format = null): bool
    {
        $class = null === $format ? '' : $format::getClass();
        if ((!$format instanceof Format\Simple\Tar && !isset(self::COMPRESSIONS[$class])) || !$this->isSupported()) {
            return false;
        }

        if (isset(self::COMPRESSIONS[$class])) {
            return $this->supportedCompressions[$class] ??= $this->isCompressionSupported($class);
        }

        return true;
    }

    /**
     * Checks whether tar can decompress a format.
     * @param string $class Format class.
     *
     * @return bool
     */
    protected function isCompressionSupported(string $class): bool
    {
        $this->executeCommand('tar --version', $version);
        if (!str_contains(implode('', $version), 'GNU tar')) {
            // busybox does not need other commands for the most common ones
            return in_array($class, [
                Format\Composed\TarBz2::class,
                Format\Composed\TarGz::class,
                Format\Composed\TarXz::class,
            ], true);
        }

        foreach (self::COMPRESSIONS[$class][1] as $command) {
            if ($this->existsCommand($command)) {
                return true;
            }
        }

        return false;
    }
}
