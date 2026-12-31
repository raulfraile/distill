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

        $this->getFilesystem()->mkdir($target);
        $location = $target.DIRECTORY_SEPARATOR.$basename;
        $destination = fopen($location, 'wb');
        if (false === $destination) {
            throw new \RuntimeException(sprintf('Failed to write "%s"', $location));
        }

        $isValid = false;
        try {
            foreach ($this->findStreams($file) as $position) {
                $this->extractStream($file, $position, $destination);
            }
            $isValid = true;
        } finally {
            fclose($destination);
            if (!$isValid) {
                $this->getFilesystem()->remove($location);
            }
        }

        return true;
    }

    /**
     * Extracts one of the streams of a file.
     * @param string   $file        File name.
     * @param int      $position    Position of the stream.
     * @param resource $destination Destination.
     *
     * @throws Exception\IO\Input\FileCorruptedException
     */
    private function extractStream(string $file, int $position, $destination): void
    {
        $handler = fopen($file, 'rb');
        fseek($handler, $position);
        $source = bzopen($handler, 'r');
        if (false === $source) {
            throw new \RuntimeException(sprintf('Failed to read "%s"', $file));
        }

        try {
            $this->copyStream($source, $destination);
            // reading a file that is corrupt or truncated only stops
            if (0 !== bzerrno($source)) {
                throw new Exception\IO\Input\FileCorruptedException($file, Exception\IO\Input\FileCorruptedException::SEVERITY_HIGH);
            }
        } finally {
            bzclose($source);
        }
    }

    /**
     * Finds the streams of a file. There may be several, one after the other, but the extension only reads one.
     * @param string $file File name.
     *
     * @return \Generator<int> Positions.
     */
    private function findStreams(string $file): \Generator
    {
        yield 0;

        $handler = fopen($file, 'rb');
        try {
            $position = 0;
            $data = '';
            while (!feof($handler) && false !== $part = fread($handler, 65536)) {
                $data .= $part;
                // the header, and the start of a block or the end of the stream
                preg_match_all('/BZh[1-9](?:1AY&SY|\x17rE8P\x90)/', $data, $matches, PREG_OFFSET_CAPTURE);
                foreach ($matches[0] as [, $offset]) {
                    if ($position + $offset > 0) {
                        yield $position + $offset;
                    }
                }

                // it may be split between two parts
                $rest = substr($data, -9);
                $position += strlen($data) - strlen($rest);
                $data = $rest;
            }
        } finally {
            fclose($handler);
        }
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
        // there is no need to run a command
        return MethodInterface::SPEED_LEVEL_HIGHEST;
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
