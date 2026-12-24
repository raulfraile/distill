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

namespace Distill\Method\Native;

use Distill\Exception;
use Distill\Format\FormatInterface;
use Distill\Format\Simple\Tar;
use Distill\Method\AbstractMethod;
use Distill\Method\MethodInterface;

/**
 * Extracts files from tar archives natively from PHP.
 *
 * @author Raul Fraile <raulfraile@gmail.com>
 */
class TarExtractor extends AbstractMethod
{
    const TYPE_FILE = 0;
    const TYPE_HARD_LINK = 1;
    const TYPE_SYMBOLIC_LINK = 2;
    const TYPE_CHARACTER_SPECIAL = 3;
    const TYPE_BLOCK_SPECIAL = 4;
    const TYPE_DIRECTORY = 5;
    const TYPE_FIFO = 6;
    const TYPE_CONTIGUOUS_FILE = 7;

    const SIZE_HEADER_BLOCK = 512;

    /**
     * {@inheritdoc}
     */
    public function extract(string $file, string $target, FormatInterface $format): bool
    {
        $this->checkSupport($format);

        $this->getFilesystem()->mkdir($target);

        return $this->extractTarFile($file, $target);
    }

    /**
     * {@inheritdoc}
     */
    public function isSupported(): bool
    {
        return true;
    }

    /**
     * {@inheritdoc}
     */
    public static function getClass(): string
    {
        return self::class;
    }

    /**
     * Reads a block header and returns an associative array with the headers.
     * @param resource $fileHandler File handler.
     * @param string   $filename    Filename.
     *
     * @throws Exception\IO\Input\FileCorruptedException
     *
     * @return array
     */
    protected function readBlockHeader($fileHandler, string $filename): array
    {
        $data = fread($fileHandler, self::SIZE_HEADER_BLOCK);

        if (strlen($data) !== self::SIZE_HEADER_BLOCK) {
            throw new Exception\IO\Input\FileCorruptedException($filename);
        }

        $headers = [
            'name' => trim(substr($data, 0, 100)),
            'mode' => (int) trim(substr($data, 100, 8)),
            'owner_id' => (int) trim(substr($data, 108, 8)),
            'group_id' => (int) trim(substr($data, 116, 8)),
            'size' => $this->parseOctal(substr($data, 124, 12)),
            'modification_time' => $this->parseOctal(substr($data, 136, 12)),
            'checksum' => trim(substr($data, 148, 8)),
            'type' => (int) trim(substr($data, 156, 1)),
            'link' => trim(substr($data, 157, 100)),
        ];

        // UStar format (Uniform Standard Tape ARchive)
        if (0x00 != ord($data[257]) && substr($data, 257, 5) === 'ustar') {
            $headers['ustar'] = [
                'version' => trim(substr($data, 263, 2)),
                'owner_name' => trim(substr($data, 265, 32)),
                'group_name' => trim(substr($data, 297, 32)),
                'device_major' => trim(substr($data, 329, 8)),
                'device_minor' => trim(substr($data, 237, 8)),
                'filename_prefix' => trim(substr($data, 345, 155)),
            ];
        }

        if (0 === $headers['size'] && '' === $headers['name']) {
            $headers['is_empty'] = true;

            return $headers;
        }

        $headers['is_empty'] = false;

        $computedChecksum = $this->calculateChecksum($data);
        $headers['is_valid_checksum'] = $computedChecksum === $this->parseOctal($headers['checksum']);

        return $headers;
    }

    /**
     * Parses an octal number from a header field.
     * @param string $field Header field.
     *
     * @return int Parsed number, 0 if the field is not a valid octal number.
     */
    protected function parseOctal(string $field): int
    {
        $field = trim($field);

        return 1 === preg_match('/^[0-7]+$/', $field) ? (int) octdec($field) : 0;
    }

    /**
     * Calculates the checksum of the header block.
     *
     * The checksum is calculated by taking the sum of the unsigned byte values of the header
     * record with the eight checksum bytes taken to be ascii spaces (decimal value 32).
     *
     * @param string $headerBlock
     *
     * @return int
     */
    protected function calculateChecksum(string $headerBlock): int
    {
        $checksum = 0;
        for ($i = 0; $i<self::SIZE_HEADER_BLOCK; $i++) {
            if ($i < 148 || $i >= 156) {
                $checksum += ord($headerBlock[$i]);
            } else {
                $checksum += 32;
            }
        }

        return $checksum;
    }

    /**
     * Reads a block of data.
     * @param resource $fileHandler File handler.
     * @param int      $size        Size in bytes.
     *
     * @return string Block contents.
     */
    protected function readBlockData($fileHandler, int $size): string
    {
        // data is padded to fill whole blocks
        $padding = (self::SIZE_HEADER_BLOCK - ($size % self::SIZE_HEADER_BLOCK)) % self::SIZE_HEADER_BLOCK;
        $data = fread($fileHandler, $size);
        fseek($fileHandler, $padding, SEEK_CUR);

        return $data;
    }

    /**
     * Checks for end-of-file on a file pointer.
     * @param resource $fileHandler File handler.
     *
     * @return bool TRUE if it is end-of-file, FALSE otherwise.
     */
    protected function isEof($fileHandler): bool
    {
        $currentPosition = ftell($fileHandler);

        if (feof($fileHandler)) {
            return true;
        }

        $data = fread($fileHandler, 2);
        if (0 === strlen($data)) {
            return true;
        }

        fseek($fileHandler, $currentPosition, SEEK_SET);

        return false;
    }

    /**
     * Extracts the contents from a TAR file.
     * @param string $filename TAR file name.
     * @param string $target   Target path.
     *
     * @throws Exception\IO\Input\FileCorruptedException
     *
     * @return bool
     */
    protected function extractTarFile(string $filename, string $target): bool
    {
        $fileHandler = fopen($filename, 'r');
        $hardlinks = [];

        while (false === $this->isEof($fileHandler)) {
            $fields = $this->readBlockHeader($fileHandler, $filename);

            // deal with empty blocks in sparse files
            if (true === $fields['is_empty']) {
                continue;
            }

            if (false === $fields['is_valid_checksum']) {
                throw new Exception\IO\Input\FileCorruptedException($filename);
            }

            $name = $fields['name'];
            $type = $fields['type'];

            $location = $target . DIRECTORY_SEPARATOR . $name;
            switch ($type) {
                case self::TYPE_FILE:
                    $this->doExtractFile($location, $fields, $fileHandler);
                    break;
                case self::TYPE_DIRECTORY:
                    $this->doExtractDir($location);
                    break;
                case self::TYPE_HARD_LINK:
                    $hardlinks[$location] = $fields;
                    break;
                case self::TYPE_SYMBOLIC_LINK:
                    $this->doExtractSymLink($location, $fields);
                    break;
            }
        }

        // This should be done after extract all the files
        foreach ($hardlinks as $location => $fields) {
            $this->doExtractHardLink($location, $fields, $target);
        }

        fclose($fileHandler);

        return true;
    }

    protected function doExtractFile(string $location, array $fields, $fileHandler): void
    {
        $this->getFilesystem()->mkdir(dirname($location));

        $size = $fields['size'];
        if (0 !== $size) {
            file_put_contents($location, $this->readBlockData($fileHandler, $size));
        } else {
            $this->getFilesystem()->touch($location);
        }
    }

    protected function doExtractDir(string $location): void
    {
        $this->getFilesystem()->mkdir($location);
    }

    protected function doExtractHardLink(string $location, array $fields, string $target): void
    {
        $origin = $target . DIRECTORY_SEPARATOR . $fields['link'];

        $onWindows = strtoupper(substr(php_uname('s'), 0, 3)) === 'WIN';
        if ($onWindows) {
            $this->getFilesystem()->copy($origin, $location);
            return;
        }

        if (true !== @link($origin, $location)) {
            throw new \RuntimeException(sprintf(
                'Failed to create link from "%s" to "%s".', $origin, $location)
            );
        }
    }

    protected function doExtractSymLink(string $location, array $fields): void
    {
        $this->getFilesystem()->symlink($fields['link'], $location, true);
    }

    /**
     * {@inheritdoc}
     */
    public static function getUncompressionSpeedLevel(?FormatInterface $format = null): int
    {
        return MethodInterface::SPEED_LEVEL_LOWEST;
    }

    /**
     * {@inheritdoc}
     */
    public function isFormatSupported(FormatInterface $format): bool
    {
        return $format instanceof Tar;
    }
}
