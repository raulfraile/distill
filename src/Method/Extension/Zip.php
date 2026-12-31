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
use Distill\Method\LocationTrait;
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
    use LocationTrait;
    use OptionsTrait;

    protected const MAX_LINK_SIZE = 65535;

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

        if (null !== $this->options?->password) {
            $archive->setPassword($this->options->password);
        }

        try {
            // before writing anything
            if (!$this->canExtractEntries($archive)) {
                return false;
            }

            $this->getFilesystem()->mkdir($target);

            return $this->extractEntries($archive, $file, $target);
        } finally {
            $archive->close();
        }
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
        // it is fast with small files, but the commands accept more files and restore the exact dates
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

            $this->addEntry($entries, new Entry(
                $stat['name'],
                $this->getType($archive, $i, $stat['name']),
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
     * Checks that the compression methods of the selected files are supported.
     * @param \ZipArchive $archive
     *
     * @return bool
     */
    private function canExtractEntries(\ZipArchive $archive): bool
    {
        // it depends on the version of libzip. It is also checked with each file
        // @phpstan-ignore function.alreadyNarrowedType
        if (!method_exists($archive, 'isCompressionMethodSupported')) {
            return true;
        }

        for ($i = 0; $i < $archive->numFiles; $i++) {
            $stat = $archive->statIndex($i);
            if (false !== $stat && (null === $this->options || $this->options->matches($stat['name']))
                && !\ZipArchive::isCompressionMethodSupported($stat['comp_method'], false)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Extracts the selected files. ZipArchive::extractTo() is not used because it extracts the links as files, does not
     * restore the permissions, and does not know about the limits.
     * @param \ZipArchive $archive
     * @param string      $file    Compressed file, for the exceptions.
     * @param string      $target  Target directory.
     *
     * @throws Exception\IO\Input\FileCorruptedException
     * @throws Exception\IO\Input\LimitExceededException
     * @throws Exception\IO\Input\PasswordException
     *
     * @return bool FALSE if the compression method of a file is not supported.
     */
    protected function extractEntries(\ZipArchive $archive, string $file, string $target): bool
    {
        $directories = [];

        for ($i = 0; $i < $archive->numFiles; $i++) {
            $stat = $archive->statIndex($i);
            if (false === $stat) {
                throw new Exception\IO\Input\FileCorruptedException($file);
            }
            if (null !== $this->options && !$this->options->matches($stat['name'])) {
                continue;
            }

            $type = $this->getType($archive, $i, $stat['name']);
            $location = $this->getLocation($target, $stat['name'], $file);
            if ($location !== $target) {
                $this->guard?->addFile();
            } elseif (Entry::TYPE_DIRECTORY !== $type) {
                // it would replace the target itself
                throw new Exception\IO\Input\FileCorruptedException($file);
            }

            $mode = $this->getMode($archive, $i) & 0o777;
            $fields = ['mode' => 0 === $mode ? null : $mode, 'modification_time' => $stat['mtime']];

            if (Entry::TYPE_DIRECTORY === $type) {
                $this->getFilesystem()->mkdir($location);
                $directories[$location] = $fields;
                continue;
            }

            if (Entry::TYPE_LINK === $type) {
                if (!$this->extractLink($archive, $file, $stat, $location)) {
                    return false;
                }
                continue;
            }

            $this->prepareLocation($location);
            $destination = @fopen($location, 'wb');
            if (false === $destination) {
                throw new \RuntimeException(sprintf('Failed to write "%s"', $location));
            }
            try {
                $isExtracted = $this->copyContents($archive, $file, $stat, $destination);
            } finally {
                fclose($destination);
            }
            if (!$isExtracted) {
                return false;
            }
            $this->restoreAttributes($location, $fields);
        }

        $this->restoreDirectories($directories, $target);

        return true;
    }

    /**
     * Extracts a symbolic link. Its contents are the path it points to.
     * @param \ZipArchive          $archive
     * @param string               $file     Compressed file, for the exceptions.
     * @param array<string, mixed> $stat     Details of the link.
     * @param string               $location Location of the link.
     *
     * @return bool FALSE if the compression method is not supported.
     */
    private function extractLink(\ZipArchive $archive, string $file, array $stat, string $location): bool
    {
        if ($stat['size'] > self::MAX_LINK_SIZE) {
            throw new Exception\IO\Input\FileCorruptedException($file);
        }

        $contents = fopen('php://memory', 'w+b');
        if (!$this->copyContents($archive, $file, $stat, $contents)) {
            return false;
        }
        $origin = stream_get_contents($contents, null, 0);
        if ('' === $origin || str_contains($origin, "\0")) {
            throw new Exception\IO\Input\FileCorruptedException($file);
        }

        $this->prepareLocation($location);
        $this->getFilesystem()->symlink($origin, $location);

        return true;
    }

    /**
     * Uncompresses a file, and checks that its contents are the expected ones.
     * @param \ZipArchive          $archive
     * @param string               $file        Compressed file, for the exceptions.
     * @param array<string, mixed> $stat        Details of the file.
     * @param resource             $destination Destination.
     *
     * @throws Exception\IO\Input\FileCorruptedException
     * @throws Exception\IO\Input\LimitExceededException
     * @throws Exception\IO\Input\PasswordException
     *
     * @return bool FALSE if the compression method is not supported.
     */
    private function copyContents(\ZipArchive $archive, string $file, array $stat, $destination): bool
    {
        $isEncrypted = 0 !== $stat['encryption_method'];
        $stream = $archive->getStreamIndex($stat['index']);
        if (false === $stream && !$isEncrypted) {
            if (\ZipArchive::ER_COMPNOTSUPP === $archive->status) {
                return false;
            }

            throw new Exception\IO\Input\FileCorruptedException($file);
        }

        $size = 0;
        $hash = hash_init('crc32b');
        while (false !== $stream && !feof($stream) && false !== ($data = @fread($stream, 65536)) && '' !== $data) {
            $size += strlen($data);
            $this->guard?->addBytes(strlen($data));
            if ($size > $stat['size']) {
                break;
            }
            hash_update($hash, $data);
            if (strlen($data) !== fwrite($destination, $data)) {
                throw new \RuntimeException('Failed to write the extracted file');
            }
        }
        if (false !== $stream) {
            fclose($stream);
        }

        // a few wrong passwords are only detected by the contents. The checksum is zero in some encrypted files
        $isValid = false !== $stream && $size === $stat['size']
            && (($isEncrypted && 0 === $stat['crc']) || hexdec(hash_final($hash)) === ($stat['crc'] & 0xffffffff));
        if (!$isValid) {
            throw $isEncrypted
                ? new Exception\IO\Input\PasswordException($file, null === $this->options?->password)
                : new Exception\IO\Input\FileCorruptedException($file, Exception\IO\Input\FileCorruptedException::SEVERITY_HIGH);
        }

        return true;
    }

    /**
     * Gets the type of a file.
     */
    private function getType(\ZipArchive $archive, int $index, string $name): string
    {
        return match (true) {
            str_ends_with($name, '/') => Entry::TYPE_DIRECTORY,
            0o120000 === ($this->getMode($archive, $index) & 0o170000) => Entry::TYPE_LINK,
            default => Entry::TYPE_FILE,
        };
    }

    /**
     * Gets the type and permissions of a file, as they are stored on Unix and macOS.
     *
     * @return int Zero if they are not stored.
     */
    private function getMode(\ZipArchive $archive, int $index): int
    {
        $isStored = $archive->getExternalAttributesIndex($index, $system, $attributes)
            && in_array($system, [\ZipArchive::OPSYS_UNIX, \ZipArchive::OPSYS_OS_X], true);

        return $isStored ? ($attributes >> 16) & 0xffff : 0;
    }
}
