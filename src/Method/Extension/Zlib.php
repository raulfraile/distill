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
use Distill\Method\OptionsMethodInterface;
use Distill\Method\OptionsTrait;

/**
 * Extracts files from gz archives using the zlib extension.
 *
 * @author Raul Fraile <raulfraile@gmail.com>
 */
class Zlib extends AbstractMethod implements OptionsMethodInterface
{
    use OptionsTrait;

    /**
     * {@inheritdoc}
     */
    public function extract(string $file, string $target, Format\FormatInterface $format): bool
    {
        $this->checkSupport($format);

        if (false === $this->isValid($file)) {
            throw new Exception\IO\Input\FileCorruptedException($file, Exception\IO\Input\FileCorruptedException::SEVERITY_HIGH);
        }

        $originalFilename = FileHeader::getFilename($file);
        if (null === $originalFilename) {
            $originalFilename = pathinfo($file, PATHINFO_FILENAME);
        }

        $this->getFilesystem()->mkdir($target);
        $location = $target.DIRECTORY_SEPARATOR.$originalFilename;
        $source = fopen($file, 'rb');
        $destination = fopen($location, 'wb');
        if (false === $source || false === $destination) {
            throw new \RuntimeException(sprintf('Failed to write "%s"', $location));
        }

        $isValid = false;
        try {
            // a file may contain several members, one after the other
            do {
                $this->extractMember($file, $source, $destination);
                $position = ftell($source);
                $isLast = "\x1f\x8b" !== fread($source, 2);
                fseek($source, $position);
            } while (!$isLast);
            $isValid = true;
        } finally {
            fclose($source);
            fclose($destination);
            if (!$isValid) {
                $this->getFilesystem()->remove($location);
            }
        }

        return true;
    }

    /**
     * Extracts a member. gzopen() is not used because it does not report the files that are corrupt or truncated.
     * @param string   $file        File name.
     * @param resource $source      Source, placed at the start of the member. It is left after its end.
     * @param resource $destination Destination.
     *
     * @throws Exception\IO\Input\FileCorruptedException
     */
    private function extractMember(string $file, $source, $destination): void
    {
        $start = ftell($source);
        $context = inflate_init(ZLIB_ENCODING_GZIP);

        do {
            // each byte can become 1 KB, so it is read in small parts
            $data = fread($source, 8192);
            $contents = '' === $data || false === $data ? false : @inflate_add($context, $data);
            if (false === $contents) {
                throw new Exception\IO\Input\FileCorruptedException($file, Exception\IO\Input\FileCorruptedException::SEVERITY_HIGH);
            }

            $this->guard?->addBytes(strlen($contents));
            if (strlen($contents) !== fwrite($destination, $contents)) {
                throw new \RuntimeException('Failed to write the extracted file');
            }
        } while (ZLIB_STREAM_END !== inflate_get_status($context));

        fseek($source, $start + inflate_get_read_len($context));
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
        // there is no need to run a command
        return MethodInterface::SPEED_LEVEL_HIGHEST;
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

        try {
            return FileHeader::createFromResource($file, $fileHandler)->getSafeOriginalFilename();
        } finally {
            fclose($fileHandler);
        }
    }
}
