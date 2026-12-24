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

use Distill\Exception;
use Distill\ExtractOptions;
use Distill\Format;

/**
 * Extracts files from shar archives.
 *
 * These archives are shell scripts, and this method runs them: it must only be used with
 * trusted files. It is disabled by default, see {@see \Distill\Distill::enableMethod()}.
 *
 * @author Raul Fraile <raulfraile@gmail.com>
 */
class Unshar extends AbstractCommandMethod
{
    /**
     * {@inheritdoc}
     */
    public function extract(string $file, string $target, Format\FormatInterface $format): bool
    {
        $this->checkSupport($format);

        $this->getFilesystem()->mkdir($target);

        $command = 'sh '.escapeshellarg($file);

        $exitCode = $this->executeCommand($command, $output, $target);

        if (2 === $exitCode) {
            throw new Exception\IO\Input\FileCorruptedException($file);
        }

        return $this->isExitCodeSuccessful($exitCode);
    }

    /**
     * {@inheritdoc}
     */
    public function isSupported(): bool
    {
        if (null === $this->supported) {
            $this->supported = $this->existsCommand('sh');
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
        return $format instanceof Format\Simple\Shar;
    }

    /**
     * {@inheritdoc}
     */
    public function supportsOptions(Format\FormatInterface $format, ExtractOptions $options): bool
    {
        // the file is a program, which can do anything
        return false;
    }
}
