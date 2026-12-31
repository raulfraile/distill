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

use Distill\Exception\IO\Input\FileCorruptedException;
use Distill\Format;
use Distill\Method\AbstractMethod;
use Distill\Method\MethodInterface;

/**
 * Extracts files from bzip2 archives.
 *
 * @author Raul Fraile <raulfraile@gmail.com>
 */
class PharData extends AbstractMethod
{
    /**
     * {@inheritdoc}
     */
    public function extract(string $file, string $target, Format\FormatInterface $format): bool
    {
        $this->checkSupport($format);

        try {
            $archive = new \PharData($file);
            $archive->extractTo($target, null, true);
        } catch (\Exception $e) {
            throw new FileCorruptedException($file);
        }

        return true;
    }

    /**
     * {@inheritdoc}
     */
    public function isSupported(): bool
    {
        if (null === $this->supported) {
            $this->supported = extension_loaded('Phar');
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
        // it is fast, but the links are extracted as files, and the dates are lost
        return MethodInterface::SPEED_LEVEL_LOWEST;
    }

    /**
     * {@inheritdoc}
     */
    public function isFormatSupported(Format\FormatInterface $format): bool
    {
        return $format instanceof Format\Simple\Tar
            || $format instanceof Format\Composed\TarBz2
            || $format instanceof Format\Composed\TarGz;
    }
}
