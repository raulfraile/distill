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
 * Extracts files from xz and lzma files.
 *
 * @author Raul Fraile <raulfraile@gmail.com>
 */
class Xz extends AbstractCommandMethod
{
    /**
     * {@inheritdoc}
     */
    public function extract(string $file, string $target, Format\FormatInterface $format): bool
    {
        $this->checkSupport($format);

        $this->getFilesystem()->mkdir($target);

        $copiedFile = $target.DIRECTORY_SEPARATOR.basename($file);
        $this->getFilesystem()->copy($file, $copiedFile);

        $command = sprintf("xz -d -f %s", escapeshellarg($copiedFile));

        $exitCode = $this->executeCommand($command);

        if (1 === $exitCode) {
            throw new FileCorruptedException($file);
        }

        return $this->isExitCodeSuccessful($exitCode);
    }

    /**
     * {@inheritdoc}
     */
    public function isSupported(): bool
    {
        if (null === $this->supported) {
            $this->supported = $this->existsCommand('xz');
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
        return $format instanceof Format\Simple\Xz
        || $format instanceof Format\Simple\Lzma;
    }
}
