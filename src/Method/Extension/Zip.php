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

use Distill\Entry;
use Distill\Exception;
use Distill\Format;
use Distill\Method\AbstractMethod;
use Distill\Method\ListMethodInterface;
use Distill\Method\MethodInterface;
use Distill\Method\OptionsMethodInterface;
use Distill\Method\OptionsTrait;

/**
 * Extracts files from zip archives using the zip extension.
 *
 * @author Raul Fraile <raulfraile@gmail.com>
 */
class Zip extends AbstractMethod implements ListMethodInterface, OptionsMethodInterface
{
    use OptionsTrait;

    /**
     * {@inheritdoc}
     */
    public function extract(string $file, string $target, Format\FormatInterface $format): bool
    {
        $this->checkSupport($format);

        $archive = $this->open($file);
        if (null === $archive) {
            return false;
        }

        if (null !== $this->guard) {
            $this->checkLimits($archive);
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

    /**
     * {@inheritdoc}
     */
    public function listEntries(string $file, Format\FormatInterface $format): array
    {
        $archive = $this->open($file) ?? throw new Exception\IO\Input\FileCorruptedException($file);

        $entries = [];
        for ($i = 0; $i < $archive->numFiles; $i++) {
            $stat = $archive->statIndex($i);
            if (false === $stat) {
                throw new Exception\IO\Input\FileCorruptedException($file);
            }

            $type = str_ends_with($stat['name'], '/') ? Entry::TYPE_DIRECTORY : Entry::TYPE_FILE;
            if ($archive->getExternalAttributesIndex($i, $system, $attributes)
                && \ZipArchive::OPSYS_UNIX === $system && 0120000 === (($attributes >> 16) & 0170000)) {
                $type = Entry::TYPE_LINK;
            }

            $entries[] = new Entry(
                $stat['name'],
                $type,
                $stat['size'],
                $stat['comp_size'],
                (new \DateTimeImmutable())->setTimestamp($stat['mtime']),
                0 !== ($stat['encryption_method'] ?? 0)
            );
        }
        $archive->close();

        return $entries;
    }

    /**
     * Opens a file.
     * @param string $file Compressed file.
     *
     * @throws Exception\IO\Input\FileCorruptedException
     *
     * @return \ZipArchive|null
     */
    protected function open(string $file): ?\ZipArchive
    {
        $archive = new \ZipArchive();

        $result = $archive->open($file);
        if (true === $result) {
            return $archive;
        }

        switch ($result) {
            case \ZipArchive::ER_NOZIP:
            case \ZipArchive::ER_INCONS:
            case \ZipArchive::ER_CRC:
                throw new Exception\IO\Input\FileCorruptedException($file, Exception\IO\Input\FileCorruptedException::SEVERITY_HIGH);
        }

        return null;
    }

    /**
     * Uncompresses the files without writing them, as the declared sizes may be false.
     * @param \ZipArchive $archive
     */
    protected function checkLimits(\ZipArchive $archive): void
    {
        for ($i = 0; $i < $archive->numFiles; $i++) {
            $this->guard->addFile();

            if (false === $stream = $archive->getStreamIndex($i)) {
                continue;
            }

            while (!feof($stream) && false !== $data = fread($stream, 65536)) {
                $this->guard->addBytes(strlen($data));
            }
            fclose($stream);
        }
    }
}
