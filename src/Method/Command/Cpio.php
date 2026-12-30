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
 * Extracts files from cpio archives.
 *
 * @author Raul Fraile <raulfraile@gmail.com>
 */
class Cpio extends AbstractCommandMethod
{
    /**
     * {@inheritdoc}
     */
    public function extract(string $file, string $target, Format\FormatInterface $format): bool
    {
        $this->checkSupport($format);

        $this->getFilesystem()->mkdir($target);

        // GNU cpio writes outside the target directory by default. BSD cpio does not, and lacks the option
        $this->executeCommand('cpio --version', $version);
        $options = str_contains(implode('', $version), 'GNU') ? '--no-absolute-filenames --no-preserve-owner ' : '';

        $command = sprintf('cpio -idvu %s-F %s', $options, $this->escape($file));
        $exitCode = $this->executeCommand($command, $output, $target);

        if ($exitCode > 0) {
            throw new FileCorruptedException($file);
        }

        return 0 === $exitCode;
    }

    /**
     * {@inheritdoc}
     */
    public function isSupported(): bool
    {
        if (null === $this->supported) {
            $this->supported = false;
            if ($this->existsCommand('cpio')) {
                $this->executeCommand('cpio --version', $version);
                // it also reads other formats, and may ask for a password. The Bsdtar method checks the format
                $this->supported = !str_contains(implode('', $version ?? []), 'bsdcpio');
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
        return $format instanceof Format\Simple\Cpio;
    }
}
