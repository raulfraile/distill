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
class Bzip2 extends AbstractCommandMethod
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

        // it does not overwrite files, and with "-f" it would accept files that are not valid
        $this->getFilesystem()->remove($target.DIRECTORY_SEPARATOR.pathinfo($file, PATHINFO_FILENAME));

        $command = sprintf("bzip2 -d %s", escapeshellarg($copiedFile));
        $exitCode = $this->executeCommand($command);

        if (2 === $exitCode) {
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
            $this->supported = $this->existsCommand('bzip2');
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

    public function isFormatSupported(?Format\FormatInterface $format = null): bool
    {
        return $format instanceof Format\Simple\Bz2;
    }
}
