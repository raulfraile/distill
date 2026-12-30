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
use Distill\Format\Simple\Tar;
use Distill\Method\AbstractMethod;
use Distill\Method\ListMethodInterface;
use Distill\Method\MethodInterface;
use Distill\Method\OptionsMethodInterface;
use Distill\Method\OptionsTrait;

/**
 * Extracts files from tar archives natively from PHP.
 *
 * @author Raul Fraile <raulfraile@gmail.com>
 */
class TarExtractor extends AbstractMethod implements ListMethodInterface, OptionsMethodInterface
{
    use OptionsTrait;

    public const TYPE_FILE = 0;
    public const TYPE_HARD_LINK = 1;
    public const TYPE_SYMBOLIC_LINK = 2;
    public const TYPE_CHARACTER_SPECIAL = 3;
    public const TYPE_BLOCK_SPECIAL = 4;
    public const TYPE_DIRECTORY = 5;
    public const TYPE_FIFO = 6;
    public const TYPE_CONTIGUOUS_FILE = 7;

    // GNU extensions
    public const TYPE_GNU_LONG_NAME = 'L';
    public const TYPE_GNU_LONG_LINK = 'K';
    public const TYPE_GNU_SPARSE = 'S';
    public const TYPE_GNU_MULTI_VOLUME = 'M';
    public const TYPE_GNU_VOLUME_HEADER = 'V';

    // POSIX (pax) extensions
    public const TYPE_PAX_HEADER = 'x';
    public const TYPE_PAX_GLOBAL_HEADER = 'g';

    public const SIZE_HEADER_BLOCK = 512;

    /**
     * Metadata, such as long names, is loaded in memory.
     */
    public const MAX_METADATA_SIZE = 8388608;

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
     * @return array<string, mixed>
     */
    protected function readBlockHeader($fileHandler, string $filename): array
    {
        $data = fread($fileHandler, self::SIZE_HEADER_BLOCK);

        if (strlen($data) !== self::SIZE_HEADER_BLOCK) {
            throw new Exception\IO\Input\FileCorruptedException($filename);
        }

        $headers = [
            'name' => $this->parseString(substr($data, 0, 100)),
            'mode' => $this->parseOptionalOctal(substr($data, 100, 8)),
            'owner_id' => $this->parseOctal(substr($data, 108, 8)),
            'group_id' => $this->parseOctal(substr($data, 116, 8)),
            'size' => $this->parseOctal(substr($data, 124, 12)),
            'modification_time' => $this->parseOptionalOctal(substr($data, 136, 12)),
            'checksum' => trim(substr($data, 148, 8)),
            'type' => ctype_alpha($data[156]) ? $data[156] : (int) $data[156],
            'link' => $this->parseString(substr($data, 157, 100)),
        ];

        // UStar format (Uniform Standard Tape ARchive)
        if (0x00 != ord($data[257]) && substr($data, 257, 5) === 'ustar') {
            $headers['ustar'] = [
                'version' => trim(substr($data, 263, 2)),
                'owner_name' => trim(substr($data, 265, 32)),
                'group_name' => trim(substr($data, 297, 32)),
                'device_major' => trim(substr($data, 329, 8)),
                'device_minor' => trim(substr($data, 337, 8)),
                'filename_prefix' => $this->parseString(substr($data, 345, 155)),
            ];
        }

        // the old GNU format, with "ustar  " as magic, uses the prefix field for something else
        if ("ustar\0" === substr($data, 257, 6) && '' !== $headers['ustar']['filename_prefix']) {
            $headers['name'] = $headers['ustar']['filename_prefix'].'/'.$headers['name'];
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
     * Parses a string from a header field, which ends with a NUL character unless it fills the whole field.
     * @param string $field Header field.
     *
     * @return string
     */
    protected function parseString(string $field): string
    {
        return explode("\0", $field, 2)[0];
    }

    /**
     * Parses the records of a pax header. Each one has the format "length key=value\n".
     * @param string $data     Header data.
     * @param string $filename Archive file name.
     *
     * @throws Exception\IO\Input\FileCorruptedException
     *
     * @return string[] Values, by key.
     */
    protected function parsePaxRecords(string $data, string $filename): array
    {
        $records = [];
        while ('' !== $data) {
            if (1 !== preg_match('/^(\d{1,9}) /', $data, $matches)) {
                throw new Exception\IO\Input\FileCorruptedException($filename);
            }

            // the length includes itself, the space and the line break
            $record = substr($data, 0, (int) $matches[1]);
            $parts = explode('=', substr($record, strlen($matches[0]), -1), 2);
            if (strlen($record) !== (int) $matches[1] || !str_ends_with($record, "\n") || 2 !== count($parts)) {
                throw new Exception\IO\Input\FileCorruptedException($filename);
            }

            $records[$parts[0]] = $parts[1];
            $data = substr($data, strlen($record));
        }

        return $records;
    }

    /**
     * Applies the values of the pax headers to a member. An empty value means that the header is ignored.
     * @param array<string, mixed>    $fields   Member fields.
     * @param string[] $records  Pax records.
     * @param string   $filename Archive file name.
     *
     * @throws Exception\IO\Input\FileCorruptedException
     *
     * @return array<string, mixed> Member fields.
     */
    protected function applyPaxRecords(array $fields, array $records, string $filename): array
    {
        foreach (array_keys($records) as $key) {
            if (str_starts_with((string) $key, 'GNU.sparse.')) {
                // extracting it as a regular file would write wrong contents
                throw new Exception\IO\Input\FileCorruptedException($filename);
            }
        }

        if ('' !== ($records['path'] ?? '')) {
            $fields['name'] = $records['path'];
        }

        if ('' !== ($records['linkpath'] ?? '')) {
            $fields['link'] = $records['linkpath'];
        }

        if ('' !== ($records['size'] ?? '')) {
            if (!ctype_digit($records['size'])) {
                throw new Exception\IO\Input\FileCorruptedException($filename);
            }

            $fields['size'] = (int) $records['size'];
        }

        if ('' !== ($records['mtime'] ?? '')) {
            // it may have decimals
            if (!is_numeric($records['mtime'])) {
                throw new Exception\IO\Input\FileCorruptedException($filename);
            }

            $fields['modification_time'] = (int) floor((float) $records['mtime']);
        }

        return $fields;
    }

    /**
     * Parses an octal number from a header field.
     * @param string $field Header field.
     *
     * @return int Parsed number, 0 if the field is not a valid octal number.
     */
    protected function parseOctal(string $field): int
    {
        return $this->parseOptionalOctal($field) ?? 0;
    }

    /**
     * Parses an octal number from a header field that may not have a value.
     * @param string $field Header field.
     *
     * @return int|null Parsed number, NULL if the field is not a valid octal number.
     */
    protected function parseOptionalOctal(string $field): ?int
    {
        $field = trim($field);

        return 1 === preg_match('/^[0-7]+$/', $field) ? (int) octdec($field) : null;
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
        for ($i = 0; $i < self::SIZE_HEADER_BLOCK; $i++) {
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
    protected function readBlockData($fileHandler, int $size, string $filename): string
    {
        if ($size > self::MAX_METADATA_SIZE) {
            throw new Exception\IO\Input\FileCorruptedException($filename);
        }

        // fread() does not accept a length of zero
        $data = $size > 0 ? fread($fileHandler, $size) : '';
        if (false === $data || strlen($data) !== $size) {
            throw new Exception\IO\Input\FileCorruptedException($filename);
        }

        // data is padded to fill whole blocks
        $padding = (self::SIZE_HEADER_BLOCK - ($size % self::SIZE_HEADER_BLOCK)) % self::SIZE_HEADER_BLOCK;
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
        $fileHandler = fopen($filename, 'rb');

        try {
            $this->extractMembers($fileHandler, $filename, $target);
        } finally {
            fclose($fileHandler);
        }

        return true;
    }

    /**
     * Extracts all the members.
     * @param resource $fileHandler File handler.
     * @param string   $filename    Archive file name.
     * @param string   $target      Target directory.
     *
     * @throws Exception\IO\Input\FileCorruptedException
     */
    protected function extractMembers($fileHandler, string $filename, string $target): void
    {
        // files that are not selected, but have links that are
        $linkedFiles = $this->findLinkedFiles($fileHandler, $filename);
        $hardlinks = [];
        $directories = [];

        foreach ($this->readMembers($fileHandler, $filename) as $fields) {
            $name = $fields['name'];
            if (null !== $this->options && !$this->options->matches($name)) {
                if (!isset($linkedFiles[$name]) || !$this->hasData($fields)) {
                    continue;
                }
                $name = $linkedFiles[$name];
            }

            if (self::TYPE_HARD_LINK === $fields['type'] && isset($linkedFiles[$fields['link']])) {
                $fields['link'] = $linkedFiles[$fields['link']];
                if ($fields['link'] === $name) {
                    // already extracted as a file
                    continue;
                }
            }

            $location = $this->getLocation($target, $name, $filename);
            if ($location !== $target) {
                $this->guard?->addFile();
            } elseif (!$this->isDirectory($fields)) {
                // it would replace the target itself
                throw new Exception\IO\Input\FileCorruptedException($filename);
            }

            switch ($fields['type']) {
                case self::TYPE_DIRECTORY:
                    $this->doExtractDir($location);
                    $directories[$location] = $fields;
                    break;
                case self::TYPE_HARD_LINK:
                    $hardlinks[$name] = $fields;
                    break;
                case self::TYPE_SYMBOLIC_LINK:
                    $this->doExtractSymLink($location, $fields);
                    break;
                case self::TYPE_CHARACTER_SPECIAL:
                case self::TYPE_BLOCK_SPECIAL:
                case self::TYPE_FIFO:
                    // not supported, they do not have any data
                    break;
                case self::TYPE_GNU_SPARSE:
                case self::TYPE_GNU_MULTI_VOLUME:
                    // extracting it as a regular file would write wrong contents
                    throw new Exception\IO\Input\FileCorruptedException($filename);
                default:
                    // POSIX: unknown types must be extracted as regular files
                    if (str_ends_with($name, '/')) {
                        // directory in archives older than the directory type
                        $this->doExtractDir($location);
                        $directories[$location] = $fields;
                    } else {
                        $this->doExtractFile($location, $fileHandler, $fields['size'], $filename);
                        $this->restoreAttributes($location, $fields);
                    }
            }
        }

        // This should be done after extract all the files
        foreach ($hardlinks as $name => $fields) {
            $this->doExtractHardLink(
                $this->getLocation($target, (string) $name, $filename),
                $this->getLocation($target, $fields['link'], $filename)
            );
        }

        // Extracting files changes the date of their directories, and needs permission to write in them. The
        // children go first, as the parents may not be accessible afterwards
        krsort($directories, SORT_STRING);
        foreach ($directories as $location => $fields) {
            // the target directory itself belongs to the user
            if ($location !== $target) {
                $this->restoreAttributes($location, $fields);
            }
        }
    }

    /**
     * Finds the files that are not selected, but have hard links that are. Their contents are only in the first one.
     * @param resource $fileHandler File handler.
     * @param string   $filename    File name.
     *
     * @return string[] Name of the first selected link for each file.
     */
    protected function findLinkedFiles($fileHandler, string $filename): array
    {
        if (null === $this->options || !$this->options->hasFilters()) {
            return [];
        }

        $files = [];
        foreach ($this->readMembers($fileHandler, $filename) as $fields) {
            if (self::TYPE_HARD_LINK === $fields['type'] && $this->options->matches($fields['name'])
                && !$this->options->matches($fields['link'])) {
                $files[$fields['link']] ??= $fields['name'];
            }
        }
        rewind($fileHandler);

        return $files;
    }

    /**
     * Reads the members of the file, without the metadata ones. The data can be read after getting each member.
     * @param resource $fileHandler File handler.
     * @param string   $filename    File name.
     *
     * @return \Generator Fields of each member.
     */
    protected function readMembers($fileHandler, string $filename): \Generator
    {
        $fileSize = fstat($fileHandler)['size'];
        $globalRecords = [];
        // values for the next member, set by the metadata members before it
        $records = [];

        while (false === $this->isEof($fileHandler)) {
            $fields = $this->readBlockHeader($fileHandler, $filename);

            // deal with empty blocks in sparse files
            if (true === $fields['is_empty']) {
                continue;
            }

            if (false === $fields['is_valid_checksum']) {
                throw new Exception\IO\Input\FileCorruptedException($filename);
            }

            // metadata members
            switch ($fields['type']) {
                case self::TYPE_GNU_LONG_NAME:
                    $records['path'] = $this->parseString($this->readBlockData($fileHandler, $fields['size'], $filename));
                    continue 2;
                case self::TYPE_GNU_LONG_LINK:
                    $records['linkpath'] = $this->parseString($this->readBlockData($fileHandler, $fields['size'], $filename));
                    continue 2;
                case self::TYPE_PAX_HEADER:
                    $data = $this->readBlockData($fileHandler, $fields['size'], $filename);
                    $records = array_replace($records, $this->parsePaxRecords($data, $filename));
                    continue 2;
                case self::TYPE_PAX_GLOBAL_HEADER:
                    $data = $this->readBlockData($fileHandler, $fields['size'], $filename);
                    $globalRecords = array_replace($globalRecords, $this->parsePaxRecords($data, $filename));
                    continue 2;
                case self::TYPE_GNU_VOLUME_HEADER:
                    continue 2;
            }

            $fields = $this->applyPaxRecords($fields, array_replace($globalRecords, $records), $filename);
            $records = [];

            $dataSize = $this->hasData($fields) ? $fields['size'] : 0;
            $position = ftell($fileHandler);
            if ($dataSize < 0 || $dataSize > $fileSize - $position) {
                throw new Exception\IO\Input\FileCorruptedException($filename);
            }

            yield $fields;

            // data is padded to fill whole blocks
            $blocks = intdiv($dataSize + self::SIZE_HEADER_BLOCK - 1, self::SIZE_HEADER_BLOCK);
            fseek($fileHandler, $position + $blocks * self::SIZE_HEADER_BLOCK);
        }
    }

    /**
     * Checks whether there is data after the header of a member.
     * @param array<string, mixed> $fields Fields of the member.
     *
     * @return bool
     */
    protected function hasData(array $fields): bool
    {
        return !$this->isDirectory($fields) && !in_array($fields['type'], [
            self::TYPE_HARD_LINK,
            self::TYPE_SYMBOLIC_LINK,
            self::TYPE_CHARACTER_SPECIAL,
            self::TYPE_BLOCK_SPECIAL,
            self::TYPE_FIFO,
        ], true);
    }

    /**
     * Checks whether a member is a directory.
     * @param array<string, mixed> $fields Fields of the member.
     *
     * @return bool
     */
    protected function isDirectory(array $fields): bool
    {
        if (self::TYPE_DIRECTORY === $fields['type']) {
            return true;
        }

        // archives older than the directory type
        return str_ends_with($fields['name'], '/') && !in_array($fields['type'], [
            self::TYPE_HARD_LINK,
            self::TYPE_SYMBOLIC_LINK,
            self::TYPE_CHARACTER_SPECIAL,
            self::TYPE_BLOCK_SPECIAL,
            self::TYPE_FIFO,
        ], true);
    }

    /**
     * {@inheritdoc}
     */
    public function supportsOptions(FormatInterface $format, ExtractOptions $options): bool
    {
        return true;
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
        $fileHandler = fopen($file, 'rb');
        $entries = [];

        try {
            foreach ($this->readMembers($fileHandler, $file) as $fields) {
                $size = $this->hasData($fields) ? $fields['size'] : 0;
                $date = $fields['modification_time'];

                $this->addEntry($entries, new Entry(
                    $fields['name'],
                    match (true) {
                        $this->isDirectory($fields) => Entry::TYPE_DIRECTORY,
                        in_array($fields['type'], [self::TYPE_HARD_LINK, self::TYPE_SYMBOLIC_LINK], true) => Entry::TYPE_LINK,
                        default => Entry::TYPE_FILE,
                    },
                    $size,
                    $size,
                    null === $date ? null : (new \DateTimeImmutable())->setTimestamp($date)
                ));
            }
        } finally {
            fclose($fileHandler);
        }

        return $entries;
    }

    /**
     * Gets the location of an archive member, making sure that it is inside the target directory.
     * @param string $target   Target directory.
     * @param string $name     Name of the member.
     * @param string $filename Archive file name.
     *
     * @throws Exception\IO\Input\FileCorruptedException When it is outside the target directory.
     *
     * @return string
     */
    protected function getLocation(string $target, string $name, string $filename): string
    {
        $parts = preg_split('\\' === DIRECTORY_SEPARATOR ? '#[/\\\\]#' : '#/#', $name);
        $location = $target;

        foreach (array_values(array_diff($parts, ['', '.'])) as $i => $part) {
            // a previous link could point anywhere, so it cannot be used as a directory
            if ('..' === $part || ($i > 0 && is_link($location))) {
                throw new Exception\IO\Input\FileCorruptedException($filename);
            }

            $location .= DIRECTORY_SEPARATOR.$part;
        }

        return $location;
    }

    /**
     * Creates the parent directory and removes any previous file or link, so it is replaced
     * instead of writing to the file that it links to.
     * @param string $location Location of a file or link.
     */
    protected function prepareLocation(string $location): void
    {
        $this->getFilesystem()->mkdir(dirname($location));

        if (is_link($location) || is_file($location)) {
            $this->getFilesystem()->remove($location);
        }
    }

    /**
     * @param resource $fileHandler File handler.
     */
    protected function doExtractFile(string $location, $fileHandler, int $size, string $filename): void
    {
        $this->guard?->addBytes($size);
        $this->prepareLocation($location);

        $destination = fopen($location, 'wb');
        if (false === $destination) {
            throw new \RuntimeException(sprintf('Failed to write "%s"', $location));
        }

        try {
            if ($size > 0 && $size !== stream_copy_to_stream($fileHandler, $destination, $size)) {
                throw new Exception\IO\Input\FileCorruptedException($filename);
            }
        } finally {
            fclose($destination);
        }
    }

    /**
     * Restores the permissions, limited by the umask, and the modification date.
     * @param string $location Location of a file or directory.
     * @param array<string, mixed>  $fields   Member fields.
     */
    protected function restoreAttributes(string $location, array $fields): void
    {
        // never change what a link points to
        if (is_link($location)) {
            return;
        }

        if (null !== $fields['modification_time']) {
            @touch($location, $fields['modification_time']);
        }

        if (null !== $fields['mode']) {
            // without the setuid, setgid and sticky bits
            @chmod($location, $fields['mode'] & 0o777 & ~umask());
        }

        // touch() does not always clear the cached date
        clearstatcache(true, $location);
    }

    protected function doExtractDir(string $location): void
    {
        $this->getFilesystem()->mkdir($location);
    }

    protected function doExtractHardLink(string $location, string $origin): void
    {
        $this->prepareLocation($location);

        $onWindows = strtoupper(substr(php_uname('s'), 0, 3)) === 'WIN';
        if ($onWindows) {
            $this->getFilesystem()->copy($origin, $location);
            return;
        }

        if (true !== @link($origin, $location)) {
            throw new \RuntimeException(
                sprintf(
                    'Failed to create link from "%s" to "%s".',
                    $origin,
                    $location
                )
            );
        }
    }

    /**
     * @param array<string, mixed> $fields Member fields.
     */
    protected function doExtractSymLink(string $location, array $fields): void
    {
        $this->prepareLocation($location);
        $this->getFilesystem()->symlink($fields['link'], $location);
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
