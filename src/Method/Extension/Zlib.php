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
use Distill\Method\Native\GzipExtractor\FileHeader;

/**
 * Extracts files from gz archives using the zlib extension.
 *
 * @author Raul Fraile <raulfraile@gmail.com>
 */
class Zlib extends AbstractMethod
{
    /**
     * {@inheritdoc}
     */
    public function extract(string $file, string $target, Format\FormatInterface $format): bool
    {
        $this->checkSupport($format);

        if (false === $this->isValid($file)) {
            throw new Exception\IO\Input\FileCorruptedException($file, Exception\IO\Input\FileCorruptedException::SEVERITY_HIGH);
        }

        $originalFilename = $this->getOriginalFilename($file);
        if (null === $originalFilename) {
            $originalFilename = pathinfo($file, PATHINFO_FILENAME);
        }

        $source = gzopen($file, 'rb');

        $this->getFilesystem()->mkdir($target);
        $destination = fopen($target . DIRECTORY_SEPARATOR . $originalFilename, 'w');

        $bytes = stream_copy_to_stream($source, $destination);

        gzclose($source);
        fclose($destination);

        return $bytes > 0;
    }

    /**
     * {@inheritdoc}
     */
    public function isSupported(): bool
    {
        if (null === $this->supported) {
            $this->supported = extension_loaded('zlib');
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
        return $format instanceof Format\Simple\Gz;
    }

    protected function isValid(string $file): bool
    {
        $fileHandler = fopen($file, 'rb');
        if (false === $fileHandler) {
            return false;
        }

        $magicNumber = bin2hex(fread($fileHandler, 2));
        fclose($fileHandler);

        return '1f8b' === $magicNumber;
    }

    protected function getOriginalFilename(string $file): ?string
    {
        $fileHandler = fopen($file, 'rb');
        if (false === $fileHandler) {
            return null;
        }

        fseek($fileHandler, 3);
        $flags = fread($fileHandler, 1);

        $name = '';

        try {
            if ('' !== $flags && 0 !== (ord($flags) & FileHeader::FLAGS_NAME)) {
                fseek($fileHandler, 6, SEEK_CUR);
                $name = FileHeader::readString($fileHandler);
            }
        } catch (\UnexpectedValueException $e) {
            throw new Exception\IO\Input\FileCorruptedException($file, Exception\IO\Input\FileCorruptedException::SEVERITY_HIGH, 0, $e);
        } finally {
            fclose($fileHandler);
        }

        // the stored name must not be able to point outside the target directory
        $name = basename($name);

        return '' === $name ? null : $name;
    }
}
