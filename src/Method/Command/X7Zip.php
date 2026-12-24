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

namespace Distill\Method\Command;

use Distill\Exception;
use Distill\Format;
use Distill\Method\MethodInterface;

/**
 * Extracts compressed files using the 7zip/p7zip tool.
 *
 * @author Raul Fraile <raulfraile@gmail.com>
 */
class X7Zip extends AbstractCommandMethod
{
    const EXIT_CODE_OK = 0;
    const EXIT_CODE_WARNING = 1;
    const EXIT_CODE_FATAL_ERROR = 2;
    const EXIT_CODE_BAD_COMMAND_LINE_ARGUMENTS = 7;
    const EXIT_CODE_NOT_ENOUGH_MEMORY = 8;
    const EXIT_CODE_PROCESS_STOPPED = 255;

    /**
     * Patterns to look for each format, by name and main extension, in the list that the command prints.
     */
    private const FORMATS = [
        Format\Simple\X7z::class => '7z\s+7z',
        Format\Simple\Arj::class => 'Arj\s+arj',
        Format\Simple\Bz2::class => 'bzip2\s+bz2',
        Format\Simple\Cab::class => 'Cab\s+cab',
        Format\Simple\Chm::class => 'Chm\s+chm',
        Format\Simple\Cpio::class => 'Cpio\s+cpio',
        Format\Simple\Deb::class => 'Ar\s+ar|Deb\s+deb',
        Format\Simple\Dmg::class => 'Dmg\s+dmg',
        // self-extracting archives and installers. For other programs, it extracts their sections
        Format\Simple\Exe::class => 'PE\s+exe',
        Format\Simple\Gz::class => 'gzip\s+gz',
        Format\Simple\Hfs::class => 'HFS\s+hfs',
        Format\Simple\Img::class => 'FAT\s+fat',
        Format\Simple\Iso::class => 'Iso\s+iso',
        Format\Simple\Lzh::class => 'Lzh\s+lzh',
        Format\Simple\Lzma::class => 'lzma\s+lzma',
        Format\Simple\Msi::class => 'Compound\s+msi',
        Format\Simple\Qcow2::class => 'QCOW\s+qcow',
        Format\Simple\Rar::class => 'Rar\s+rar',
        Format\Simple\Rpm::class => 'Rpm\s+rpm',
        Format\Simple\Squashfs::class => 'SquashFS\s+squashfs',
        Format\Simple\Tar::class => 'tar\s+tar',
        Format\Simple\Vhd::class => 'VHD\s+vhd',
        Format\Simple\Vmdk::class => 'VMDK\s+vmdk',
        Format\Simple\Wim::class => 'wim\s+wim',
        Format\Simple\Xar::class => 'Xar\s+xar',
        Format\Simple\Xz::class => 'xz\s+xz',
        Format\Simple\Z::class => 'Z\s+z',
        Format\Simple\Zip::class => 'zip\s+zip',
        Format\Simple\Zst::class => 'zstd\s+zst',
    ];

    /**
     * Output of the command that lists the available formats.
     * @var string|null
     */
    protected ?string $availableFormats = null;

    /**
     * Whether rar files can be extracted.
     * @var bool|null
     */
    protected ?bool $rarSupported = null;

    /**
     * {@inheritdoc}
     */
    public function extract(string $file, string $target, Format\FormatInterface $format): bool
    {
        $this->checkSupport($format);

        $this->getFilesystem()->mkdir($target);
        $command = '7z x -y '.escapeshellarg($file).' -o'.escapeshellarg($target);

        $exitCode = $this->executeCommand($command);

        if (self::EXIT_CODE_FATAL_ERROR === $exitCode) {
            throw new Exception\IO\Input\FileCorruptedException($file, Exception\IO\Input\FileCorruptedException::SEVERITY_HIGH);
        }

        return self::EXIT_CODE_OK === $exitCode;
    }

    /**
     * {@inheritdoc}
     */
    public function isSupported(): bool
    {
        if (null === $this->supported) {
            $this->supported = $this->existsCommand('7z');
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
        return MethodInterface::SPEED_LEVEL_HIGHEST;
    }

    /**
     * {@inheritdoc}
     */
    public function isFormatSupported(Format\FormatInterface $format): bool
    {
        foreach (self::FORMATS as $class => $pattern) {
            if ($format instanceof $class) {
                if (!preg_match('/\s(?:'.$pattern.')\b/i', $this->getAvailableFormats())) {
                    return false;
                }

                // the code to extract rar files may not be installed, even if the format is listed
                return !$format instanceof Format\Simple\Rar || $this->isRarSupported();
            }
        }

        return false;
    }

    /**
     * Gets the formats that the installed version supports, which depend on the version and package.
     *
     * @return string Output of the command.
     */
    protected function getAvailableFormats(): string
    {
        if (null === $this->availableFormats) {
            $this->availableFormats = '';
            if ($this->isSupported() && 0 === $this->executeCommand('7z i', $output)) {
                $this->availableFormats = implode("\n", $output);
            }
        }

        return $this->availableFormats;
    }

    /**
     * Checks whether rar files can be extracted, using a sample.
     *
     * @return bool
     */
    protected function isRarSupported(): bool
    {
        return $this->rarSupported ??= $this->checkFormatSupport(new Format\Simple\Rar());
    }

    /**
     * Checks the support for a format.
     * @param Format\FormatInterface $format Format
     *
     * @return bool Returns TRUE if the format is supported, FALSE otherwise.
     */
    protected function checkFormatSupport(Format\FormatInterface $format): bool
    {
        $samples = $format->getSamples();

        if (false === array_key_exists(Format\FormatInterface::SAMPLE_REGULAR, $samples)) {
            return false;
        }

        if (false === file_exists($samples[Format\FormatInterface::SAMPLE_REGULAR])) {
            return false;
        }

        $sample = $samples[Format\FormatInterface::SAMPLE_REGULAR];
        $temporaryFile = null;
        if (str_starts_with($sample, 'phar://')) {
            // commands cannot read the files inside a phar
            $temporaryFile = tempnam(sys_get_temp_dir(), 'distill');
            copy($sample, $temporaryFile);
            $sample = $temporaryFile;
        }

        try {
            $exitCode = $this->executeCommand('7z t '.escapeshellarg($sample));
        } finally {
            if (null !== $temporaryFile) {
                unlink($temporaryFile);
            }
        }

        return 0 === $exitCode;
    }
}
