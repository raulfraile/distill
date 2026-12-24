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
use Distill\Method\OptionsMethodInterface;
use Distill\Method\OptionsTrait;

/**
 * Extracts files from bz2 archives using the bzip2 extension.
 *
 * @author Raul Fraile <raulfraile@gmail.com>
 */
class Bzip2 extends AbstractMethod implements OptionsMethodInterface
{
    use OptionsTrait;

    /**
     * {@inheritdoc}
     */
    public function extract(string $file, string $target, Format\FormatInterface $format): bool
    {
        $this->checkSupport($format);

        $basename = pathinfo($file, PATHINFO_FILENAME);

        if (false === $this->isValid($file)) {
            throw new Exception\IO\Input\FileCorruptedException($file, Exception\IO\Input\FileCorruptedException::SEVERITY_HIGH);
        }

        $source = bzopen($file, 'r');

        $this->getFilesystem()->mkdir($target);
        $destination = fopen($target.DIRECTORY_SEPARATOR.$basename, 'w');

        $bytes = $this->copyStream($source, $destination);

        bzclose($source);
        fclose($destination);

        return $bytes > 0;
    }

    /**
     * {@inheritdoc}
     */
    public function isSupported(): bool
    {
        if (null === $this->supported) {
            $this->supported = extension_loaded('bz2');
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
        return MethodInterface::SPEED_LEVEL_LOW;
    }

    public function isFormatSupported(Format\FormatInterface $format): bool
    {
        return $format instanceof Format\Simple\Bz2;
    }

    protected function isValid(string $file): bool
    {
        $fileHandler = fopen($file, 'rb');
        if (false === $fileHandler) {
            return false;
        }

        $magicNumber = bin2hex(fread($fileHandler, 2));
        fclose($fileHandler);

        return '425a' === $magicNumber;
    }
}
