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

use Distill\Entry;
use Distill\Exception;
use Distill\ExtractOptions;
use Distill\Format\FormatInterface;
use Distill\Format\Simple\Zip;
use Distill\Method\AbstractMethod;
use Distill\Method\ListMethodInterface;
use Distill\Method\LocationTrait;
use Distill\Method\MethodInterface;
use Distill\Method\Native\Decoder\Inflater;
use Distill\Method\OptionsMethodInterface;
use Distill\Method\OptionsTrait;

/**
 * Extracts files from zip archives natively from PHP. It does not support encrypted files, or compression methods other
 * than the usual one.
 *
 * The files are the ones of the central directory, at the end of the archive, as the headers before each file may be
 * incomplete or belong to deleted files.
 *
 * @see https://pkware.cachefly.net/webdocs/casestudies/APPNOTE.TXT
 */
class ZipExtractor extends AbstractMethod implements ListMethodInterface, OptionsMethodInterface
{
    use LocationTrait;
    use OptionsTrait;

    protected const SIGNATURE_FILE = "PK\x03\x04";
    protected const SIGNATURE_CENTRAL_FILE = "PK\x01\x02";
    protected const SIGNATURE_END = "PK\x05\x06";
    protected const SIGNATURE_ZIP64_END = "PK\x06\x06";
    protected const SIGNATURE_ZIP64_LOCATOR = "PK\x06\x07";

    protected const COMPRESSION_STORED = 0;
    protected const COMPRESSION_DEFLATE = 8;

    protected const FLAG_ENCRYPTED = 0x01;
    protected const FLAG_UTF8 = 0x800;

    protected const EXTRA_ZIP64 = 0x0001;
    protected const EXTRA_TIMESTAMP = 0x5455;
    protected const EXTRA_UTF8_NAME = 0x7075;

    protected const MAX_LINK_SIZE = 65535;

    /**
     * Characters from 128 to 255 of the code page 437, used by the names that are not in UTF-8.
     */
    protected const CP437 = 'ÇüéâäàåçêëèïîìÄÅÉæÆôöòûùÿÖÜ¢£¥₧ƒáíóúñÑªº¿⌐¬½¼¡«»░▒▓│┤╡╢╖╕╣║╗╝╜╛┐└┴┬├─┼╞╟╚╔╩╦╠═╬╧╨╤╥╙╘╒╓╫╪┘┌█▄▌▐▀αßΓπΣσµτΦΘΩδ∞φε∩≡±≥≤⌠⌡÷≈°∙·√ⁿ²■'."\u{a0}";

    /**
     * {@inheritdoc}
     */
    public function extract(string $file, string $target, FormatInterface $format): bool
    {
        $this->checkSupport($format);

        $fileHandler = $this->open($file);

        try {
            // before writing anything
            if (!$this->canExtractMembers($fileHandler, $file)) {
                return false;
            }

            $this->getFilesystem()->mkdir($target);
            $this->extractMembers($fileHandler, $file, $target);
        } finally {
            fclose($fileHandler);
        }

        return true;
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
        return $format instanceof Zip;
    }

    /**
     * {@inheritdoc}
     */
    public function supportsOptions(FormatInterface $format, ExtractOptions $options): bool
    {
        return null === $options->password;
    }

    /**
     * {@inheritdoc}
     */
    public function listEntries(
        string $file,
        FormatInterface $format,
        #[\SensitiveParameter]
        ?string $password = null
    ): array {
        $fileHandler = $this->open($file);
        $entries = [];

        try {
            foreach ($this->readMembers($fileHandler, $file) as $fields) {
                $date = $fields['modification_time'];

                $this->addEntry($entries, new Entry(
                    $fields['name'],
                    $fields['type'],
                    $fields['size'],
                    $fields['compressed_size'],
                    null === $date ? null : (new \DateTimeImmutable())->setTimestamp($date),
                    $fields['is_encrypted']
                ));
            }
        } finally {
            fclose($fileHandler);
        }

        return $entries;
    }

    /**
     * Opens a file.
     * @param string $filename Archive file name.
     *
     * @return resource
     */
    protected function open(string $filename)
    {
        $fileHandler = fopen($filename, 'rb');

        return false === $fileHandler ? throw new Exception\IO\Input\FileNotReadableException($filename) : $fileHandler;
    }

    /**
     * Checks that all the selected members can be extracted.
     * @param resource $fileHandler File handler.
     * @param string   $filename    Archive file name.
     *
     * @throws Exception\IO\Input\FileCorruptedException
     * @throws Exception\IO\Input\PasswordException
     *
     * @return bool
     */
    protected function canExtractMembers($fileHandler, string $filename): bool
    {
        foreach ($this->readMembers($fileHandler, $filename) as $fields) {
            if (null !== $this->options && !$this->options->matches($fields['name'])) {
                continue;
            }

            if ($fields['is_encrypted']) {
                throw new Exception\IO\Input\PasswordException($filename, true);
            }

            if (!in_array($fields['compression'], [self::COMPRESSION_STORED, self::COMPRESSION_DEFLATE], true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Extracts the selected members.
     * @param resource $fileHandler File handler.
     * @param string   $filename    Archive file name.
     * @param string   $target      Target directory.
     *
     * @throws Exception\IO\Input\FileCorruptedException
     */
    protected function extractMembers($fileHandler, string $filename, string $target): void
    {
        $directories = [];

        foreach ($this->readMembers($fileHandler, $filename) as $fields) {
            if (null !== $this->options && !$this->options->matches($fields['name'])) {
                continue;
            }

            $location = $this->getLocation($target, $fields['name'], $filename);
            if ($location !== $target) {
                $this->guard?->addFile();
            } elseif (Entry::TYPE_DIRECTORY !== $fields['type']) {
                // it would replace the target itself
                throw new Exception\IO\Input\FileCorruptedException($filename);
            }

            switch ($fields['type']) {
                case Entry::TYPE_DIRECTORY:
                    $this->getFilesystem()->mkdir($location);
                    $directories[$location] = $fields;
                    break;
                case Entry::TYPE_LINK:
                    $this->extractLink($fileHandler, $filename, $location, $fields);
                    break;
                default:
                    $this->extractFile($fileHandler, $filename, $location, $fields);
                    $this->restoreAttributes($location, $fields);
            }
        }

        $this->restoreDirectories($directories, $target);
    }

    /**
     * Extracts a file.
     * @param resource             $fileHandler File handler.
     * @param string               $filename    Archive file name.
     * @param string               $location    Location of the file.
     * @param array<string, mixed> $fields      Member fields.
     */
    protected function extractFile($fileHandler, string $filename, string $location, array $fields): void
    {
        $this->prepareLocation($location);

        $destination = fopen($location, 'wb');
        if (false === $destination) {
            throw new \RuntimeException(sprintf('Failed to write "%s"', $location));
        }

        try {
            $this->readContents($fileHandler, $filename, $fields, function (string $data) use ($destination): void {
                if (strlen($data) !== fwrite($destination, $data)) {
                    throw new \RuntimeException('Failed to write the extracted file');
                }
            });
        } finally {
            fclose($destination);
        }
    }

    /**
     * Extracts a symbolic link. Its contents are the path it points to.
     * @param resource             $fileHandler File handler.
     * @param string               $filename    Archive file name.
     * @param string               $location    Location of the link.
     * @param array<string, mixed> $fields      Member fields.
     */
    protected function extractLink($fileHandler, string $filename, string $location, array $fields): void
    {
        if ($fields['size'] > self::MAX_LINK_SIZE) {
            throw new Exception\IO\Input\FileCorruptedException($filename);
        }

        $origin = '';
        $this->readContents($fileHandler, $filename, $fields, function (string $data) use (&$origin): void {
            $origin .= $data;
        });
        if ('' === $origin || str_contains($origin, "\0")) {
            throw new Exception\IO\Input\FileCorruptedException($filename);
        }

        $this->prepareLocation($location);
        $this->getFilesystem()->symlink($origin, $location);
    }

    /**
     * Uncompresses the contents of a member, and checks that they are the expected ones.
     * @param resource               $fileHandler File handler.
     * @param string                 $filename    Archive file name.
     * @param array<string, mixed>   $fields      Member fields.
     * @param \Closure(string): void $write       Function that receives the contents, in several parts.
     *
     * @throws Exception\IO\Input\FileCorruptedException
     */
    protected function readContents($fileHandler, string $filename, array $fields, \Closure $write): void
    {
        $size = 0;
        $hash = hash_init('crc32b');
        $checkAndWrite = function (string $data) use ($write, $fields, $hash, &$size): void {
            $size += strlen($data);
            $this->guard?->addBytes(strlen($data));
            if ($size > $fields['size']) {
                throw new \UnexpectedValueException('Invalid size');
            }
            hash_update($hash, $data);
            $write($data);
        };

        try {
            fseek($fileHandler, $fields['offset']);
            $header = $this->readBytes($fileHandler, 30);
            if (!str_starts_with($header, self::SIGNATURE_FILE)) {
                throw new \UnexpectedValueException('Invalid header');
            }
            $lengths = unpack('vname/vextra', $header, 26);
            $start = $fields['offset'] + 30 + $lengths['name'] + $lengths['extra'];
            if ($start + $fields['compressed_size'] > fstat($fileHandler)['size']) {
                throw new \UnexpectedValueException('Unexpected end of file');
            }
            fseek($fileHandler, $start);

            if (self::COMPRESSION_DEFLATE === $fields['compression']) {
                (new Inflater($fileHandler, $checkAndWrite))->inflate();
            } else {
                for ($pending = $fields['compressed_size']; $pending > 0; $pending -= strlen($data)) {
                    $data = $this->readBytes($fileHandler, min($pending, 65536));
                    $checkAndWrite($data);
                }
            }

            if ($size !== $fields['size'] || ftell($fileHandler) !== $start + $fields['compressed_size']
                || hexdec(hash_final($hash)) !== $fields['crc']) {
                throw new \UnexpectedValueException('Invalid contents');
            }
        } catch (\UnexpectedValueException $e) {
            throw new Exception\IO\Input\FileCorruptedException($filename, Exception\IO\Input\FileCorruptedException::SEVERITY_HIGH, 0, $e);
        }
    }

    /**
     * Reads the members of the central directory.
     * @param resource $fileHandler File handler. It can be moved after getting each member.
     * @param string   $filename    Archive file name.
     *
     * @throws Exception\IO\Input\FileCorruptedException
     *
     * @return \Generator<array<string, mixed>> Fields of each member.
     */
    protected function readMembers($fileHandler, string $filename): \Generator
    {
        try {
            [$position, $end, $shift] = $this->findCentralDirectory($fileHandler);

            while ($position < $end) {
                fseek($fileHandler, $position);
                $header = $this->readBytes($fileHandler, 46);
                if (!str_starts_with($header, self::SIGNATURE_CENTRAL_FILE)) {
                    throw new \UnexpectedValueException('Invalid header');
                }

                $fields = unpack(
                    'vversion/vneeded/vflags/vcompression/vtime/vdate/Vcrc/Vcompressed_size/Vsize/vname_length/vextra_length/'
                        .'vcomment_length/vdisk/vinternal/Vattributes/Voffset',
                    $header,
                    4
                );
                $name = $this->readBytes($fileHandler, $fields['name_length']);
                $extra = $this->readBytes($fileHandler, $fields['extra_length']);
                $position += 46 + $fields['name_length'] + $fields['extra_length'] + $fields['comment_length'];

                yield $this->createMember($fields, $name, $this->parseExtraFields($extra), $shift);
            }
        } catch (\UnexpectedValueException $e) {
            throw new Exception\IO\Input\FileCorruptedException($filename, Exception\IO\Input\FileCorruptedException::SEVERITY_HIGH, 0, $e);
        }
    }

    /**
     * Finds the central directory.
     * @param resource $fileHandler File handler.
     *
     * @throws \UnexpectedValueException
     *
     * @return array{0: int, 1: int, 2: int} Start, end, and number of bytes before the archive, as in self-extracting ones.
     */
    protected function findCentralDirectory($fileHandler): array
    {
        // it is followed by a comment with a variable length
        $fileSize = fstat($fileHandler)['size'];
        $start = max(0, $fileSize - 22 - 65535);
        fseek($fileHandler, $start);
        $data = $this->readBytes($fileHandler, $fileSize - $start);

        $index = strlen($data);
        do {
            $index = $index > 0 ? strrpos(substr($data, 0, $index + 3), self::SIGNATURE_END) : false;
            if (false === $index) {
                throw new \UnexpectedValueException('The central directory is missing');
            }
            // the signature may also be part of the comment
            $isValid = strlen($data) >= $index + 22
                && strlen($data) >= $index + 22 + unpack('v', $data, $index + 20)[1];
        } while (!$isValid);

        $fields = unpack('vdisk/vdirectory_disk/vdisk_files/vfiles/Vsize/Voffset', $data, $index + 4);
        $end = $start + $index;

        if ($index >= 20 && self::SIGNATURE_ZIP64_LOCATOR === substr($data, $index - 20, 4)) {
            // big archives have another one, with larger numbers
            $offset = unpack('P', $data, $index - 20 + 8)[1];
            foreach ([$offset, $end - 20 - 56] as $position) {
                if ($position < 0 || $position + 56 > $end) {
                    continue;
                }
                fseek($fileHandler, $position);
                $header = $this->readBytes($fileHandler, 56);
                if (str_starts_with($header, self::SIGNATURE_ZIP64_END)) {
                    $fields = unpack('Vdisk/Vdirectory_disk/Pdisk_files/Pfiles/Psize/Poffset', $header, 16);
                    $end = $position;
                    break;
                }
            }
        }

        $shift = $end - $fields['size'] - $fields['offset'];
        if (0 !== $fields['disk'] || $fields['size'] < 0 || $fields['offset'] < 0 || $shift < 0) {
            throw new \UnexpectedValueException('Invalid central directory');
        }

        // there may be other data before the end, or before the archive
        fseek($fileHandler, $fields['offset']);
        if ($shift > 0 && self::SIGNATURE_CENTRAL_FILE === fread($fileHandler, 4)) {
            $shift = 0;
        }
        $position = $fields['offset'] + $shift;

        return [$position, $position + $fields['size'], $shift];
    }

    /**
     * Gets the values of a member.
     * @param array<string, int>    $fields Fields of the header.
     * @param string                $name   Name, as it is stored.
     * @param array<int, string>    $extra  Extra fields.
     * @param int                   $shift  Number of bytes before the archive.
     *
     * @throws \UnexpectedValueException
     *
     * @return array<string, mixed>
     */
    protected function createMember(array $fields, string $name, array $extra, int $shift): array
    {
        // the numbers that do not fit in the header are in an extra field, in this order
        $position = 0;
        foreach (['size', 'compressed_size', 'offset'] as $key) {
            if (0xffffffff === $fields[$key] && isset($extra[self::EXTRA_ZIP64])) {
                if (strlen($extra[self::EXTRA_ZIP64]) < $position + 8) {
                    throw new \UnexpectedValueException('Invalid size');
                }
                $fields[$key] = unpack('P', $extra[self::EXTRA_ZIP64], $position)[1];
                $position += 8;
            }
            // also the ones that are too big to add them
            if ($fields[$key] < 0 || $fields[$key] > 1 << 62) {
                throw new \UnexpectedValueException('Invalid size');
            }
        }

        $name = $this->decodeName($name, 0 !== ($fields['flags'] & self::FLAG_UTF8), $extra[self::EXTRA_UTF8_NAME] ?? '');
        if ('' === $name || str_contains($name, "\0")) {
            throw new \UnexpectedValueException('Invalid name');
        }

        // Unix and macOS
        $mode = in_array($fields['version'] >> 8, [3, 19], true) ? $fields['attributes'] >> 16 : 0;

        return [
            'name' => $name,
            'type' => match (true) {
                str_ends_with($name, '/') => Entry::TYPE_DIRECTORY,
                0o120000 === ($mode & 0o170000) => Entry::TYPE_LINK,
                default => Entry::TYPE_FILE,
            },
            'size' => $fields['size'],
            'compressed_size' => $fields['compressed_size'],
            'compression' => $fields['compression'],
            'crc' => $fields['crc'],
            'offset' => $fields['offset'] + $shift,
            'is_encrypted' => 0 !== ($fields['flags'] & self::FLAG_ENCRYPTED),
            'mode' => 0 === ($mode & 0o777) ? null : $mode & 0o777,
            'modification_time' => $this->getModificationTime($fields['date'], $fields['time'], $extra[self::EXTRA_TIMESTAMP] ?? ''),
        ];
    }

    /**
     * Splits the extra fields of a member.
     * @param string $data
     *
     * @return array<int, string> Values, by identifier.
     */
    protected function parseExtraFields(string $data): array
    {
        $extra = [];
        $position = 0;
        while ($position + 4 <= strlen($data)) {
            $header = unpack('vid/vlength', $data, $position);
            $extra[$header['id']] ??= substr($data, $position + 4, $header['length']);
            $position += 4 + $header['length'];
        }

        return $extra;
    }

    /**
     * Converts a name to UTF-8, as other programs do.
     * @param string $name   Name, as it is stored.
     * @param bool   $isUtf8 Whether it is declared as UTF-8.
     * @param string $extra  Extra field with the name in UTF-8, and the checksum of the other one.
     *
     * @return string
     */
    protected function decodeName(string $name, bool $isUtf8, string $extra): string
    {
        if (strlen($extra) > 5 && "\1" === $extra[0] && unpack('V', $extra, 1)[1] === crc32($name)) {
            return substr($extra, 5);
        }

        // many programs do not declare it
        if ($isUtf8 || 1 === preg_match('//u', $name)) {
            return $name;
        }

        $characters = preg_split('//u', self::CP437, -1, PREG_SPLIT_NO_EMPTY);

        return preg_replace_callback('/[\x80-\xff]/', fn(array $match): string => $characters[ord($match[0]) - 128], $name);
    }

    /**
     * Gets the modification date.
     * @param int    $date      Date in the MS-DOS format, in local time.
     * @param int    $time      Time in the MS-DOS format.
     * @param string $timestamp Extra field with the exact time.
     *
     * @return int|null Timestamp, NULL if it is unknown.
     */
    protected function getModificationTime(int $date, int $time, string $timestamp): ?int
    {
        if (strlen($timestamp) >= 5 && 0 !== (ord($timestamp[0]) & 1)) {
            // it is signed, for dates before 1970
            $value = unpack('V', $timestamp, 1)[1];

            return $value > 0x7fffffff ? $value - 0x100000000 : $value;
        }

        if (!checkdate($date >> 5 & 15, $date & 31, 1980 + ($date >> 9))) {
            return null;
        }

        $value = mktime($time >> 11, $time >> 5 & 63, ($time & 31) * 2, $date >> 5 & 15, $date & 31, 1980 + ($date >> 9));

        return false === $value ? null : $value;
    }

    /**
     * Reads a number of bytes.
     * @param resource $fileHandler File handler.
     * @param int      $length      Number of bytes.
     *
     * @throws \UnexpectedValueException
     *
     * @return string
     */
    protected function readBytes($fileHandler, int $length): string
    {
        // fread() does not accept a length of zero
        $data = $length > 0 ? fread($fileHandler, $length) : '';
        if (false === $data || strlen($data) !== $length) {
            throw new \UnexpectedValueException('Unexpected end of file');
        }

        return $data;
    }
}
