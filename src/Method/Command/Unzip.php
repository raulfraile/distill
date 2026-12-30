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
use Distill\Format;

/**
 * Extracts files from bzip2 archives.
 *
 * @author Raul Fraile <raulfraile@gmail.com>
 */
class Unzip extends AbstractCommandMethod
{
    public const EXIT_CODE_WARNING_ZIPFILE = 1;
    public const EXIT_CODE_GENERIC_ERROR_ZIPFILE = 2;
    public const EXIT_CODE_SEVERE_ERROR_ZIPFILE = 3;
    public const EXIT_CODE_ZIPFILE_NOT_FOUND = 9;

    /**
     * {@inheritdoc}
     */
    public function extract(string $file, string $target, Format\FormatInterface $format): bool
    {
        $this->checkSupport($format);

        $this->getFilesystem()->mkdir($target);
        // with an empty password it does not ask for it
        $command = 'unzip -o -P \'\' '.$this->escape($file).' -d '.$this->escape($target);

        $exitCode = $this->executeCommand($command, $output);
        if (0 !== $exitCode && $this->isPasswordError(implode("\n", $output ?? []))) {
            throw new Exception\IO\Input\PasswordException($file, true);
        }

        switch ($exitCode) {
            case self::EXIT_CODE_WARNING_ZIPFILE:
            case self::EXIT_CODE_GENERIC_ERROR_ZIPFILE:
                throw new Exception\IO\Input\FileCorruptedException($file, Exception\IO\Input\FileCorruptedException::SEVERITY_LOW);
            case self::EXIT_CODE_SEVERE_ERROR_ZIPFILE:
            case self::EXIT_CODE_ZIPFILE_NOT_FOUND:
                throw new Exception\IO\Input\FileCorruptedException($file, Exception\IO\Input\FileCorruptedException::SEVERITY_HIGH);
        }

        return $this->isExitCodeSuccessful($exitCode);
    }

    /**
     * {@inheritdoc}
     */
    public function isSupported(): bool
    {
        if (null === $this->supported) {
            $this->supported = $this->existsCommand('unzip');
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
        return $format instanceof Format\Simple\Zip;
    }
}
