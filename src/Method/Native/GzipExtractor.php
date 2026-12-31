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
use Distill\Format\Simple\Gz;
use Distill\Method\AbstractMethod;
use Distill\Method\MethodInterface;
use Distill\Method\Native\Decoder\Inflater;
use Distill\Method\Native\GzipExtractor\FileHeader;
use Distill\Method\OptionsMethodInterface;
use Distill\Method\OptionsTrait;

/**
 * Extracts files from gzip archives natively from PHP.
 *
 * @author Raul Fraile <raulfraile@gmail.com>
 */
class GzipExtractor extends AbstractMethod implements OptionsMethodInterface
{
    use OptionsTrait;

    /**
     * {@inheritdoc}
     */
    public function extract(string $file, string $target, FormatInterface $format): bool
    {
        $this->checkSupport($format);

        $this->getFilesystem()->mkdir($target);

        return $this->extractGzipFile($file, $target);
    }

    /**
     * {@inheritdoc}
     */
    public function isSupported(): bool
    {
        // the decoder uses numbers of 64 bits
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
        return $format instanceof Gz;
    }

    /**
     * Extracts the contents from a GZIP file.
     * @param string $filename GZIP file name.
     * @param string $target   Target path.
     *
     * @throws Exception\IO\Input\FileCorruptedException
     *
     * @return bool
     */
    protected function extractGzipFile(string $filename, string $target): bool
    {
        $fileHandler = fopen($filename, 'rb');
        $location = null;
        $destination = null;
        $isValid = false;

        try {
            // a file may contain several members, one after the other
            do {
                $fileHeader = FileHeader::createFromResource($filename, $fileHandler);
                if (null === $destination) {
                    $location = $target.DIRECTORY_SEPARATOR
                        .($fileHeader->getSafeOriginalFilename() ?? pathinfo($filename, PATHINFO_FILENAME));
                    $destination = fopen($location, 'wb');
                    if (false === $destination) {
                        throw new \RuntimeException(sprintf('Failed to write "%s"', $location));
                    }
                }

                $hash = hash_init('crc32b');
                $size = 0;
                (new Inflater($fileHandler, function (string $data) use ($hash, $destination, &$size): void {
                    $size += strlen($data);
                    $this->guard?->addBytes(strlen($data));
                    hash_update($hash, $data);
                    if (strlen($data) !== fwrite($destination, $data)) {
                        throw new \RuntimeException('Failed to write the extracted file');
                    }
                }))->inflate();

                $footer = unpack('Vcrc/Vsize', FileHeader::readBytes($fileHandler, 8));
                if ($footer['crc'] !== hexdec(hash_final($hash)) || $footer['size'] !== ($size & 0xFFFFFFFF)) {
                    throw new Exception\IO\Input\FileCorruptedException($filename);
                }
            } while ($this->hasMoreMembers($fileHandler));
            $isValid = true;
        } catch (\UnexpectedValueException $e) {
            throw new Exception\IO\Input\FileCorruptedException($filename, Exception\IO\Input\FileCorruptedException::SEVERITY_HIGH, 0, $e);
        } finally {
            fclose($fileHandler);
            if (is_resource($destination)) {
                fclose($destination);
                if (!$isValid) {
                    $this->getFilesystem()->remove($location);
                }
            }
        }

        return true;
    }

    /**
     * Checks whether there is another member after the current one.
     * @param resource $fileHandler File handler, placed after a member.
     *
     * @return bool
     */
    protected function hasMoreMembers($fileHandler): bool
    {
        $position = ftell($fileHandler);
        $magicNumber = fread($fileHandler, 2);
        fseek($fileHandler, $position);

        // as gzip does, ignore anything else that may be at the end of the file
        return "\x1f\x8b" === $magicNumber;
    }
}
