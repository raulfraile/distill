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

namespace Distill\Method\Extension;

use Distill\Exception;
use Distill\Format;
use Distill\Method\AbstractMethod;
use Distill\Method\MethodInterface;

/**
 * Extracts files from zip archives using the zip extension.
 *
 * @author Raul Fraile <raulfraile@gmail.com>
 */
class Zip extends AbstractMethod
{
    /**
     * {@inheritdoc}
     */
    public function extract(string $file, string $target, Format\FormatInterface $format): bool
    {
        $this->checkSupport($format);

        $archive = new \ZipArchive();

        if (true !== $response = $archive->open($file)) {
            switch ($response) {
                case \ZipArchive::ER_NOZIP:
                case \ZipArchive::ER_INCONS:
                case \ZipArchive::ER_CRC:
                    throw new Exception\IO\Input\FileCorruptedException($file, Exception\IO\Input\FileCorruptedException::SEVERITY_HIGH);
            }

            return false;
        }

        $archive->extractTo($target);
        $archive->close();

        return true;
    }

    /**
     * {@inheritdoc}
     */
    public function isSupported(): bool
    {
        if (null === $this->supported) {
            $this->supported = extension_loaded('zip');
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
    public static function getUncompressionSpeedLevel(?Format\FormatInterface $format = null): int
    {
        return MethodInterface::SPEED_LEVEL_MIDDLE;
    }

    /**
     * {@inheritdoc}
     */
    public function isFormatSupported(Format\FormatInterface $format): bool
    {
        return $format instanceof Format\Simple\Zip;
    }
}
