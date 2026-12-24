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

namespace Distill\Method\Extension\Pear;

use Distill\Exception\IO\Input\FileCorruptedException;
use Distill\Format;
use Distill\Method\AbstractMethod;
use Distill\Method\MethodInterface;

/**
 * Extracts files from tar archives using PEAR Archive_Tar.
 *
 * @author Raul Fraile <raulfraile@gmail.com>
 */
class ArchiveTar extends AbstractMethod
{
    /**
     * {@inheritdoc}
     */
    public function extract(string $file, string $target, Format\FormatInterface $format): bool
    {
        $this->checkSupport($format);

        // the compression is guessed from the contents
        $tar = new \Archive_Tar($file);
        if (true !== $tar->extract($target)) {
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
            $this->supported = class_exists('\\Archive_Tar');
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
        return $format instanceof Format\Simple\Tar
        || $format instanceof Format\Composed\TarBz2
        || $format instanceof Format\Composed\TarGz;
    }
}
