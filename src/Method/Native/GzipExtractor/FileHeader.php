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

namespace Distill\Method\Native\GzipExtractor;

use Distill\Exception\IO\Input\FileCorruptedException;

class FileHeader
{
    public const MAGIC_NUMBER = 0x1f8b;

    public const COMPRESSION_METHOD_DEFLATE = 8;

    public const FLAGS_TEXT = 0x01;
    public const FLAGS_HCRC = 0x02;
    public const FLAGS_EXTRA = 0x04;
    public const FLAGS_NAME = 0x08;
    public const FLAGS_COMMENT = 0x10;

    /**
     * @var int[]
     */
    protected array $reservedFlags = [0x20, 0x40, 0x80];

    /**
     * Compression method.
     * @var int
     */
    protected ?int $compressionMethod = null;

    /**
     * Flags.
     * @var int
     */
    protected ?int $flags = null;

    /**
     * Extra flags.
     * @var int
     */
    protected ?int $extraFlags = null;

    /**
     * Modification time.
     * @var \DateTime
     */
    protected ?\DateTime $modificationTime = null;

    /**
     * Type of filesystem on which compression took place.
     * @var int
     */
    protected ?int $operatingSystem = null;

    /**
     * CRC16 of the header.
     * @var int
     */
    protected ?int $crc16 = null;

    /**
     * Original filename
     * @var string
     */
    protected ?string $originalFilename = null;

    /**
     * Comment.
     * @var string
     */
    protected ?string $comment = null;

    /**
     * @var array<int, mixed>|null
     */
    protected ?array $extraSubfields = null;

    protected ?string $extraData = null;

    /**
     * Creates an instance from a resource.
     * @param string   $filename    File name.
     * @param resource $fileHandler File handler.
     *
     * @throws FileCorruptedException
     *
     * @return FileHeader
     */
    public static function createFromResource(string $filename, $fileHandler): self
    {
        try {
            return self::readHeader($filename, $fileHandler);
        } catch (\UnexpectedValueException $e) {
            throw new FileCorruptedException($filename, FileCorruptedException::SEVERITY_HIGH, 0, $e);
        }
    }

    /**
     * @param resource $fileHandler File handler.
     */
    private static function readHeader(string $filename, $fileHandler): self
    {
        $header = new FileHeader();

        $rawHeader = self::readBytes($fileHandler, 10);
        $data = unpack("nmagicNumber/C1compressionMethod/C1flags/LmodificationTime/C1extraFlags/C1os", $rawHeader);

        // check magic number and compression method
        if (self::MAGIC_NUMBER !== $data['magicNumber']
            || self::COMPRESSION_METHOD_DEFLATE !== $data['compressionMethod']) {
            throw new FileCorruptedException($filename);
        }

        $header
            ->setCompressionMethod($data['compressionMethod'])
            ->setFlags($data['flags'])
            ->setExtraFlags($data['extraFlags'])
            ->setModificationTimeFromUnixEpoch($data['modificationTime'])
            ->setOperatingSystem($data['os']);

        // if FLG.FEXTRA set
        if (($header->getFlags() & self::FLAGS_EXTRA) === self::FLAGS_EXTRA) {
            $length = unpack('v', self::readBytes($fileHandler, 2))[1];
            $extra = self::readBytes($fileHandler, $length);

            // there may be more subfields, only the first one is kept
            if ($length >= 4) {
                $subfield = unpack('C2id/vlength', $extra);
                $header
                    ->setExtraSubfields($subfield['id1'], $subfield['id2'])
                    ->setExtraData(substr($extra, 4, $subfield['length']));
            }
        }

        // if FLG.FNAME set
        if (($header->getFlags() & self::FLAGS_NAME) === self::FLAGS_NAME) {
            $header->setOriginalFilename(self::readString($fileHandler));
        }

        // if FLG.FCOMMENT set
        if (($header->getFlags() & self::FLAGS_COMMENT) === self::FLAGS_COMMENT) {
            $header->setComment(self::readString($fileHandler));
        }

        // if FLG.FHCRC set
        if (($header->getFlags() & self::FLAGS_HCRC) === self::FLAGS_HCRC) {
            $crcData = unpack('vcrc', self::readBytes($fileHandler, 2));
            $header->setCrc16($crcData['crc']);
        }

        return $header;
    }

    /**
     * Reads an exact number of bytes.
     * @param resource $fileHandler File handler.
     * @param int      $length      Number of bytes.
     *
     * @throws \UnexpectedValueException When there are not enough bytes.
     *
     * @return string
     */
    public static function readBytes($fileHandler, int $length): string
    {
        // fread() does not accept a length of zero
        $data = $length > 0 ? fread($fileHandler, $length) : '';
        if (false === $data || strlen($data) !== $length) {
            throw new \UnexpectedValueException('Unexpected end of file');
        }

        return $data;
    }

    /**
     * Reads a zero-terminated string.
     * @param resource $fileHandler File handler.
     *
     * @throws \UnexpectedValueException When the string is not terminated.
     *
     * @return string Zero-terminated string.
     */
    public static function readString($fileHandler): string
    {
        $result = '';
        while ("\0" !== ($char = fread($fileHandler, 1))) {
            if (false === $char || '' === $char) {
                throw new \UnexpectedValueException('Unexpected end of file');
            }

            $result .= $char;
        }

        return $result;
    }

    /**
     * Gets the compression method.
     *
     * @return int Compression method.
     */
    public function getCompressionMethod(): ?int
    {
        return $this->compressionMethod;
    }

    /**
     * Sets the compression method.
     * @param int $compressionMethod Compression method.
     *
     * @return $this
     */
    public function setCompressionMethod(int $compressionMethod): static
    {
        $this->compressionMethod = $compressionMethod;

        return $this;
    }

    /**
     * Gets the flags.
     *
     * @return int Flags.
     */
    public function getFlags(): ?int
    {
        return $this->flags;
    }

    /**
     * Sets the flags.
     * @param int $flags Flags.
     *
     * @return $this
     */
    public function setFlags(int $flags): static
    {
        $this->flags = $flags;

        return $this;
    }

    /**
     * Gets the modification time.
     *
     * It is the most recent modification time of the original file compressed. If the
     * compressed data did not come from a file, it is set to the time at which
     * compression started.
     *
     * @return \DateTime
     */
    public function getModificationTime(): ?\DateTime
    {
        return $this->modificationTime;
    }

    /**
     * Sets the modification time.
     * @param \DateTime $modificationTime Modification time.
     *
     * @return $this
     */
    public function setModificationTime(\DateTime $modificationTime): static
    {
        $this->modificationTime = $modificationTime;

        return $this;
    }

    /**
     * Sets the modification time from Unix Epoch.
     * @param int $modificationTime Seconds since 00:00:00 GMT, Jan. 1, 1970.
     *
     * @return $this
     */
    public function setModificationTimeFromUnixEpoch(int $modificationTime): static
    {
        $this->modificationTime = new \DateTime('@'.$modificationTime);

        return $this;
    }

    /**
     * Gets the type of filesystem on which compression took place.
     *
     * This may be useful in determining end-of-line convention for text files.
     * Currently, defined values are:
     *  - 0 - FAT filesystem (MS-DOS, OS/2, NT/Win32)
     *  - 1 - Amiga
     *  - 2 - VMS (or OpenVMS)
     *  - 3 - Unix
     *  - 4 - VM/CMS
     *  - 5 - Atari TOS
     *  - 6 - HPFS filesystem (OS/2, NT)
     *  - 7 - Macintosh
     *  - 8 - Z-System
     *  - 9 - CP/M
     *  - 10 - TOPS-20
     *  - 11 - NTFS filesystem (NT)
     *  - 12 - QDOS
     *  - 13 - Acorn RISCOS
     *  - 255 - unknown
     *
     * @return int Type of filesystem.
     */
    public function getOperatingSystem(): ?int
    {
        return $this->operatingSystem;
    }

    /**
     * Sets the type of filesystem on which compression took place.
     * @param int $operatingSystem Type of filesystem.
     *
     * @return $this
     */
    public function setOperatingSystem(int $operatingSystem): static
    {
        $this->operatingSystem = $operatingSystem;

        return $this;
    }

    /**
     * Gets the CRC16 value of the header.
     *
     * @return int CRC16 of the header.
     */
    public function getCrc16(): ?int
    {
        return $this->crc16;
    }

    /**
     * Sets the CRC16 value of the header.
     * @param int $crc16 CRC16 value
     *
     * @return $this
     */
    public function setCrc16(int $crc16): static
    {
        $this->crc16 = $crc16;

        return $this;
    }

    /**
     * Gets the original name of the compressed file.
     *
     * @return string Original name.
     */
    public function getOriginalFilename(): ?string
    {
        return $this->originalFilename;
    }

    /**
     * Gets the original filename without any path, so it cannot point outside the target directory.
     *
     * @return string|null Filename, NULL if there is no usable name.
     */
    public function getSafeOriginalFilename(): ?string
    {
        $name = basename((string) $this->originalFilename);

        return in_array($name, ['', '.', '..'], true) ? null : $name;
    }

    /**
     * Sets the original name of the compresses file.
     * @param string $originalFilename Original name.
     *
     * @return $this
     */
    public function setOriginalFilename(string $originalFilename): static
    {
        $this->originalFilename = $originalFilename;

        return $this;
    }

    /**
     * Gets the comment included in the file.
     *
     * @return string Comment.
     */
    public function getComment(): ?string
    {
        return $this->comment;
    }

    /**
     * Sets the comment included in the file.
     * @param string $comment Comment.
     *
     * @return $this
     */
    public function setComment(string $comment): static
    {
        $this->comment = $comment;

        return $this;
    }

    /**
     * Gets the extra flags.
     *
     * @return int Extra flags.
     */
    public function getExtraFlags(): ?int
    {
        return $this->extraFlags;
    }

    /**
     * Sets the extra flags.
     * @param int $extraFlags Extra flags.
     *
     * @return $this
     */
    public function setExtraFlags(int $extraFlags): static
    {
        $this->extraFlags = $extraFlags;

        return $this;
    }

    /**
     * Gets the extra subfields (SI1 and SI2).
     *
     * @return array<int, mixed>|null Extra subfields.
     */
    public function getExtraSubfields(): ?array
    {
        return $this->extraSubfields;
    }

    /**
     * Sets the extra subfields (SI1 and SI2).
     * @param int $si1 SI1 subfield.
     * @param int $si2 SI2 subfield.
     *
     * @return $this
     */
    public function setExtraSubfields(int $si1, int $si2): static
    {
        $this->extraSubfields = [$si1, $si2];

        return $this;
    }

    /**
     * Gets the extra data.
     *
     * @return string Extra data.
     */
    public function getExtraData(): ?string
    {
        return $this->extraData;
    }

    /**
     * Sets extra data.
     * @param string $extraData Extra data
     *
     * @return $this
     */
    public function setExtraData(string $extraData): static
    {
        $this->extraData = $extraData;

        return $this;
    }

    /**
     * Gets the name stored in a file, without any directories.
     * @param string $file File path.
     *
     * @return string|null
     */
    public static function getFilename(string $file): ?string
    {
        $fileHandler = fopen($file, 'rb');
        if (false === $fileHandler) {
            return null;
        }

        try {
            return self::createFromResource($file, $fileHandler)->getSafeOriginalFilename();
        } finally {
            fclose($fileHandler);
        }
    }
}
