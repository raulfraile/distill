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

use Distill\Exception\IO\Input\FileCorruptedException;
use Distill\Exception\Method\OperationNotSupportedException;
use Distill\Format\FormatInterface;
use Distill\Format\Simple\Xz;
use Distill\Method\AbstractMethod;
use Distill\Method\MethodInterface;
use Distill\Method\Native\Decoder\Crc64;
use Distill\Method\Native\Decoder\Lzma2Decoder;
use Distill\Method\Native\GzipExtractor\FileHeader;
use Distill\Method\OptionsMethodInterface;
use Distill\Method\OptionsTrait;

/**
 * Extracts files from xz archives natively from PHP.
 *
 * A file has one or more streams, and each one has several blocks with the data, and an index with their sizes.
 *
 * @see https://github.com/tukaani-project/xz/blob/master/doc/xz-file-format.txt
 */
class XzExtractor extends AbstractMethod implements OptionsMethodInterface
{
    use OptionsTrait;

    protected const MAGIC_HEADER = "\xfd7zXZ\0";
    protected const MAGIC_FOOTER = 'YZ';

    protected const FILTER_LZMA2 = 0x21;

    protected const CHECK_NONE = 0;
    protected const CHECK_CRC32 = 1;
    protected const CHECK_CRC64 = 4;
    protected const CHECK_SHA256 = 10;

    /**
     * Size of each type of check, also the ones that are not defined yet.
     */
    protected const CHECK_SIZES = [0, 4, 4, 4, 8, 8, 8, 16, 16, 16, 32, 32, 32, 64, 64, 64];

    /**
     * The last data is kept in memory, up to this size. It is the one of the highest compression level.
     */
    protected const MAX_DICTIONARY_SIZE = 67108864;

    /**
     * {@inheritdoc}
     */
    public function extract(string $file, string $target, FormatInterface $format): bool
    {
        $this->checkSupport($format);

        $this->getFilesystem()->mkdir($target);
        $location = $target.DIRECTORY_SEPARATOR.pathinfo($file, PATHINFO_FILENAME);

        $fileHandler = fopen($file, 'rb');
        $destination = fopen($location, 'wb');
        if (false === $fileHandler || false === $destination) {
            throw new \RuntimeException(sprintf('Failed to write "%s"', $location));
        }

        $isValid = false;
        try {
            do {
                $this->extractStream($fileHandler, $destination, $format);
            } while ($this->hasMoreStreams($fileHandler));
            $isValid = true;
        } catch (\UnexpectedValueException $e) {
            throw new FileCorruptedException($file, FileCorruptedException::SEVERITY_HIGH, 0, $e);
        } finally {
            fclose($fileHandler);
            fclose($destination);
            if (!$isValid) {
                $this->getFilesystem()->remove($location);
            }
        }

        return true;
    }

    /**
     * {@inheritdoc}
     */
    public function isSupported(): bool
    {
        return PHP_INT_SIZE >= 8;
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
    public static function getUncompressionSpeedLevel(?FormatInterface $format = null): int
    {
        return MethodInterface::SPEED_LEVEL_LOWEST;
    }

    /**
     * {@inheritdoc}
     */
    public function isFormatSupported(FormatInterface $format): bool
    {
        return $format instanceof Xz;
    }

    /**
     * Extracts a stream.
     * @param resource        $fileHandler File handler.
     * @param resource        $destination File handler of the extracted file.
     * @param FormatInterface $format      Format.
     *
     * @throws \UnexpectedValueException When the data is not valid.
     * @throws OperationNotSupportedException
     */
    protected function extractStream($fileHandler, $destination, FormatInterface $format): void
    {
        $header = FileHeader::readBytes($fileHandler, 12);
        $flags = substr($header, 6, 2);
        if (!str_starts_with($header, self::MAGIC_HEADER) || pack('V', crc32($flags)) !== substr($header, 8)
            || "\0" !== $flags[0] || ord($flags[1]) > 15) {
            throw new \UnexpectedValueException('Invalid header');
        }
        $check = ord($flags[1]);

        // the sizes of the blocks are compared with the ones of the index, without keeping all of them
        $sizes = hash_init('sha256');
        $blocks = 0;
        while (0 !== $headerSize = ord(FileHeader::readBytes($fileHandler, 1))) {
            [$unpaddedSize, $size] = $this->extractBlock($fileHandler, $destination, ($headerSize + 1) * 4, $check, $format);
            hash_update($sizes, pack('PP', $unpaddedSize, $size));
            $blocks++;
        }

        $indexSize = $this->checkIndex($fileHandler, $blocks, hash_final($sizes));

        $footer = FileHeader::readBytes($fileHandler, 12);
        if (pack('V', crc32(substr($footer, 4, 6))) !== substr($footer, 0, 4) || $flags !== substr($footer, 8, 2)
            || self::MAGIC_FOOTER !== substr($footer, 10) || (unpack('V', $footer, 4)[1] + 1) * 4 !== $indexSize) {
            throw new \UnexpectedValueException('Invalid footer');
        }
    }

    /**
     * Extracts a block.
     * @param resource        $fileHandler File handler, placed after the size of the header.
     * @param resource        $destination File handler of the extracted file.
     * @param int             $headerSize  Size of the header.
     * @param int             $check       Type of check.
     * @param FormatInterface $format      Format.
     *
     * @return array{0: int, 1: int} Size of the block without padding, and size of the uncompressed data.
     */
    protected function extractBlock($fileHandler, $destination, int $headerSize, int $check, FormatInterface $format): array
    {
        $header = chr(intdiv($headerSize, 4) - 1).FileHeader::readBytes($fileHandler, $headerSize - 1);
        if (pack('V', crc32(substr($header, 0, -4))) !== substr($header, -4)) {
            throw new \UnexpectedValueException('Invalid block header');
        }
        [$dictionarySize, $expectedCompressedSize, $expectedSize] = $this->parseBlockHeader(substr($header, 0, -4), $format);

        $size = 0;
        $hash = match ($check) {
            self::CHECK_CRC32 => hash_init('crc32b'),
            self::CHECK_SHA256 => hash_init('sha256'),
            self::CHECK_CRC64 => new Crc64(),
            default => null,
        };
        $write = function (string $data) use ($destination, $hash, &$size): void {
            $this->guard?->addBytes(strlen($data));
            $size += strlen($data);
            if ($hash instanceof Crc64) {
                $hash->update($data);
            } elseif (null !== $hash) {
                hash_update($hash, $data);
            }
            if (strlen($data) !== fwrite($destination, $data)) {
                throw new \RuntimeException('Failed to write the extracted file');
            }
        };

        $start = ftell($fileHandler);
        (new Lzma2Decoder($fileHandler, $dictionarySize, $write))->decode();
        $compressedSize = ftell($fileHandler) - $start;

        $padding = -$compressedSize & 3;
        $isValid = str_repeat("\0", $padding) === FileHeader::readBytes($fileHandler, $padding)
            && $size === ($expectedSize ?? $size) && $compressedSize === ($expectedCompressedSize ?? $compressedSize);
        $storedCheck = FileHeader::readBytes($fileHandler, self::CHECK_SIZES[$check]);
        if (null !== $hash) {
            // the CRC-32 is stored from the lowest byte
            $isValid = $isValid && $storedCheck === match (true) {
                $hash instanceof Crc64 => $hash->finish(),
                self::CHECK_CRC32 === $check => strrev(hash_final($hash, true)),
                default => hash_final($hash, true),
            };
        }
        if (!$isValid) {
            throw new \UnexpectedValueException('Invalid block');
        }

        return [$headerSize + $compressedSize + self::CHECK_SIZES[$check], $size];
    }

    /**
     * Parses the header of a block.
     * @param string          $header Header, without the checksum.
     * @param FormatInterface $format Format.
     *
     * @throws \UnexpectedValueException When the data is not valid.
     * @throws OperationNotSupportedException
     *
     * @return array{0: int, 1: int|null, 2: int|null} Size of the dictionary, of the compressed data and of the uncompressed
     *                                                 data. The last two are optional.
     */
    protected function parseBlockHeader(string $header, FormatInterface $format): array
    {
        $flags = ord($header[1]);
        $position = 2;
        $compressedSize = 0 !== ($flags & 0x40) ? $this->parseNumber($header, $position) : null;
        $size = 0 !== ($flags & 0x80) ? $this->parseNumber($header, $position) : null;

        $filter = $this->parseNumber($header, $position);
        if (0 !== ($flags & 0x3f) || self::FILTER_LZMA2 !== $filter) {
            // there may be filters for programs, or new ones in the future
            throw new OperationNotSupportedException($format, 'use the filters of the');
        }

        $properties = substr($header, $position);
        $dictionary = ord($properties[1] ?? "\xff");
        if ("\1" !== ($properties[0] ?? '') || $dictionary > 40 || '' !== trim(substr($properties, 2), "\0")) {
            throw new \UnexpectedValueException('Invalid block header');
        }

        $dictionarySize = 40 === $dictionary ? 0xffffffff : (2 | $dictionary & 1) << ($dictionary >> 1) + 11;
        if ($dictionarySize > self::MAX_DICTIONARY_SIZE) {
            throw new OperationNotSupportedException($format, 'use the dictionary, bigger than 64 MB, of the');
        }

        return [$dictionarySize, $compressedSize, $size];
    }

    /**
     * Parses a number with a variable length: 7 bits in each byte, starting from the lowest ones.
     * @param string $data
     * @param int    $position Position of the number. It is moved after it.
     *
     * @throws \UnexpectedValueException When the number is not valid.
     *
     * @return int
     */
    protected function parseNumber(string $data, int &$position): int
    {
        $number = 0;
        for ($i = 0; $i < 9 && isset($data[$position]); $i++) {
            $byte = ord($data[$position++]);
            $number |= ($byte & 0x7f) << 7 * $i;
            if ($byte < 0x80) {
                if (0 === $byte && $i > 0) {
                    break;
                }

                return $number;
            }
        }

        throw new \UnexpectedValueException('Invalid number');
    }

    /**
     * Checks that the index has the sizes of the blocks.
     * @param resource $fileHandler File handler, placed after the first byte of the index.
     * @param int      $blocks      Number of blocks.
     * @param string   $sizes       Hash of the sizes of the blocks.
     *
     * @throws \UnexpectedValueException When the index is not valid.
     *
     * @return int Size of the index.
     */
    protected function checkIndex($fileHandler, int $blocks, string $sizes): int
    {
        $size = 1;
        $checksum = hash_init('crc32b');
        hash_update($checksum, "\0");
        $read = function (int $length) use ($fileHandler, $checksum, &$size): string {
            $data = FileHeader::readBytes($fileHandler, $length);
            hash_update($checksum, $data);
            $size += $length;

            return $data;
        };
        $readNumber = function () use ($read): int {
            $data = '';
            do {
                $data .= $byte = $read(1);
            } while (ord($byte) >= 0x80 && strlen($data) < 9);
            $position = 0;

            return $this->parseNumber($data, $position);
        };

        if ($blocks !== $readNumber()) {
            throw new \UnexpectedValueException('Invalid index');
        }
        $hash = hash_init('sha256');
        for ($i = 0; $i < $blocks; $i++) {
            hash_update($hash, pack('PP', $readNumber(), $readNumber()));
        }

        $padding = -$size & 3;
        if ($sizes !== hash_final($hash) || str_repeat("\0", $padding) !== $read($padding)
            || strrev(hash_final($checksum, true)) !== FileHeader::readBytes($fileHandler, 4)) {
            throw new \UnexpectedValueException('Invalid index');
        }

        return $size + 4;
    }

    /**
     * Checks whether there is another stream after the current one. There may be zeros between them.
     * @param resource $fileHandler File handler, placed after a stream. It is moved to the beginning of the next one.
     *
     * @throws \UnexpectedValueException When there is anything else.
     *
     * @return bool
     */
    protected function hasMoreStreams($fileHandler): bool
    {
        while (true) {
            $data = fread($fileHandler, 4);
            if (false === $data || '' === $data) {
                return false;
            }
            if ("\0\0\0\0" !== $data) {
                fseek($fileHandler, -strlen($data), SEEK_CUR);

                return true;
            }
        }
    }
}
