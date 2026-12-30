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
use Distill\ExtractOptions;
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

        $names = [];
        $isEncrypted = false;
        for ($i = 0; $i < $archive->numFiles; $i++) {
            $stat = $archive->statIndex($i);
            if (false !== $stat && (null === $this->options || $this->options->matches($stat['name']))) {
                $names[$i] = $stat['name'];
                $isEncrypted = $isEncrypted || 0 !== $stat['encryption_method'];
            }
        }

        if (null !== $this->options?->password) {
            $archive->setPassword($this->options->password);
        }

        if (null !== $this->guard || $isEncrypted) {
            $this->checkContents($archive, $file, array_keys($names));
        }

        $this->getFilesystem()->mkdir($target);
        if (null === $this->options || !$this->options->hasFilters()) {
            $success = $archive->extractTo($target);
        } else {
            $success = [] === $names || $archive->extractTo($target, array_values($names));
        }
        $archive->close();

        return $success;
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
    public function listEntries(
        string $file,
        Format\FormatInterface $format,
        #[\SensitiveParameter]
        ?string $password = null
    ): array {
        $archive = $this->open($file) ?? throw new Exception\IO\Input\FileCorruptedException($file);

        $entries = [];
        for ($i = 0; $i < $archive->numFiles; $i++) {
            $stat = $archive->statIndex($i);
            if (false === $stat) {
                throw new Exception\IO\Input\FileCorruptedException($file);
            }

            $type = str_ends_with($stat['name'], '/') ? Entry::TYPE_DIRECTORY : Entry::TYPE_FILE;
            if ($archive->getExternalAttributesIndex($i, $system, $attributes)
                && \ZipArchive::OPSYS_UNIX === $system && 0o120000 === (($attributes >> 16) & 0o170000)) {
                $type = Entry::TYPE_LINK;
            }

            $this->addEntry($entries, new Entry(
                $stat['name'],
                $type,
                $stat['size'],
                $stat['comp_size'],
                (new \DateTimeImmutable())->setTimestamp($stat['mtime']),
                0 !== $stat['encryption_method']
            ));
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
     * {@inheritdoc}
     */
    public function supportsOptions(Format\FormatInterface $format, ExtractOptions $options): bool
    {
        return true;
    }

    /**
     * Uncompresses the files without writing them, as the declared sizes and the password may be wrong.
     * @param \ZipArchive $archive
     * @param string      $file    Compressed file, for the exceptions.
     * @param int[]       $indexes Files to check.
     *
     * @throws Exception\IO\Input\LimitExceededException
     * @throws Exception\IO\Input\PasswordException
     */
    protected function checkContents(\ZipArchive $archive, string $file, array $indexes): void
    {
        foreach ($indexes as $index) {
            $this->guard?->addFile();

            $stat = $archive->statIndex($index);
            $isEncrypted = 0 !== $stat['encryption_method'];
            $size = 0;
            $hash = hash_init('crc32b');

            $stream = $archive->getStreamIndex($index);
            while (false !== $stream && !feof($stream) && false !== $data = @fread($stream, 65536)) {
                $this->guard?->addBytes(strlen($data));
                $size += strlen($data);
                hash_update($hash, $data);
            }
            if (false !== $stream) {
                fclose($stream);
            }

            // a few wrong passwords are only detected by the contents. The checksum is zero in some encrypted files
            $isValid = false !== $stream && $size === $stat['size']
                && (0 === $stat['crc'] || hexdec(hash_final($hash)) === ($stat['crc'] & 0xffffffff));
            if ($isEncrypted && !$isValid) {
                throw new Exception\IO\Input\PasswordException($file, null === $this->options?->password);
            }
        }
    }
}
