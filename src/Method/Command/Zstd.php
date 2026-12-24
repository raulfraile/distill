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
 * Extracts files from Zstandard files.
 *
 * @author Raul Fraile <raulfraile@gmail.com>
 */
class Zstd extends AbstractCommandMethod
{
    /**
     * {@inheritdoc}
     */
    public function extract(string $file, string $target, Format\FormatInterface $format): bool
    {
        $this->checkSupport($format);

        $this->getFilesystem()->mkdir($target);

        $command = sprintf(
            'zstd -d -q -f %s -o %s',
            escapeshellarg($file),
            escapeshellarg($target.DIRECTORY_SEPARATOR.pathinfo($file, PATHINFO_FILENAME))
        );

        $exitCode = $this->executeCommand($command);

        if ($exitCode > 0) {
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
            $this->supported = $this->existsCommand('zstd');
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
        return $format instanceof Format\Simple\Zst;
    }
}
