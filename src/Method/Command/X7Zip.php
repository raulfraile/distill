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

use Distill\Entry;
use Distill\Exception;
use Distill\ExtractOptions;
use Distill\Format;
use Distill\Method\ListMethodInterface;
use Distill\Method\MethodInterface;

/**
 * Extracts compressed files using the 7zip/p7zip tool.
 *
 * @author Raul Fraile <raulfraile@gmail.com>
 */
class X7Zip extends AbstractCommandMethod implements ListMethodInterface
{
    public const EXIT_CODE_OK = 0;
    public const EXIT_CODE_WARNING = 1;
    public const EXIT_CODE_FATAL_ERROR = 2;
    public const EXIT_CODE_BAD_COMMAND_LINE_ARGUMENTS = 7;
    public const EXIT_CODE_NOT_ENOUGH_MEMORY = 8;
    public const EXIT_CODE_PROCESS_STOPPED = 255;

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
     * Name of the command.
     */
    private string $command = '7z';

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
        // an empty password avoids being asked for it
        $arguments = ['x', '-y', '-sccUTF-8', $file, '-o'.$target];
        if (null === $this->options?->password) {
            $arguments[] = '-p';
        }

        $namesFile = null;
        if ($this->options?->hasFilters()) {
            $entries = $this->listSelectedEntries($file, $format);
            $namesFile = $this->createNamesFile($entries, $target, $format);
            if (null === $namesFile) {
                return true;
            }
            array_push($arguments, '-spd', '-scsUTF-8', '-i@'.$namesFile);
        }

        $this->input = null === $this->options?->password ? null : $this->options->password."\n";
        try {
            $exitCode = $this->executeCommand($this->createCommand($this->command, $arguments), $output);
        } finally {
            $this->input = null;
            if (null !== $namesFile) {
                @unlink($namesFile);
            }
        }

        if (self::EXIT_CODE_FATAL_ERROR === $exitCode) {
            if ($this->isPasswordError(implode("\n", $output ?? []))) {
                throw new Exception\IO\Input\PasswordException($file, null === $this->options?->password);
            }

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
            $this->supported = false;
            // the official version for Linux is "7zz", and "7za" is a smaller one
            foreach (['7z', '7zz', '7za'] as $command) {
                if ($this->existsCommand($command)) {
                    $this->command = $command;
                    $this->supported = true;
                    break;
                }
            }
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
        // it supports many formats, but there are faster methods for these ones
        return $format instanceof Format\Simple\Tar
            || $format instanceof Format\Simple\Gz
            || $format instanceof Format\Simple\Bz2
            || $format instanceof Format\Simple\Xz
            || $format instanceof Format\Simple\Lzma
            || $format instanceof Format\Simple\Zst
            || $format instanceof Format\Simple\Z
            ? MethodInterface::SPEED_LEVEL_MIDDLE
            : MethodInterface::SPEED_LEVEL_HIGHEST;
    }

    /**
     * {@inheritdoc}
     */
    public function isFormatSupported(Format\FormatInterface $format): bool
    {
        foreach (self::FORMATS as $class => $pattern) {
            if ($format instanceof $class) {
                if (!$this->isSupported() || !preg_match('/\s(?:'.$pattern.')\b/i', $this->getAvailableFormats())) {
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
            if ($this->isSupported() && 0 === $this->executeCommand($this->createCommand($this->command, ['i']), $output)) {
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
            $exitCode = $this->executeCommand($this->createCommand($this->command, ['t', $sample]));
        } finally {
            if (null !== $temporaryFile) {
                unlink($temporaryFile);
            }
        }

        return 0 === $exitCode;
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
        [$exitCode, $list, $errors] = $this->captureToFile(
            $this->createCommand($this->command, ['l', '-slt', '-ba', '-sccUTF-8', ...(null === $password ? ['-p'] : []), $file]),
            null === $password ? null : $password."\n"
        );
        if (!in_array($exitCode, [self::EXIT_CODE_OK, self::EXIT_CODE_WARNING], true)) {
            if ($this->isPasswordError(fread($list, 65536).$errors)) {
                throw new Exception\IO\Input\PasswordException($file, null === $password);
            }

            throw new Exception\IO\Input\FileCorruptedException($file);
        }

        $entries = [];
        foreach ($this->readBlocks($list, 'Path = ') as $block) {
            [$name, $properties] = explode("\n", $block, 2) + [1 => ''];
            preg_match_all('/^([A-Z][A-Za-z ]*) = (.*)$/m', $properties, $matches);
            $properties = array_combine($matches[1], $matches[2]);
            // for example, "D drwxr-xr-x" or "-rw-r--r--"
            $mode = ($properties['Attributes'] ?? '').' '.($properties['Mode'] ?? '');

            $type = Entry::TYPE_FILE;
            if ('' !== ($properties['Symbolic Link'] ?? '') || preg_match('/(^| )l[r-][w-]/', $mode)) {
                $type = Entry::TYPE_LINK;
            } elseif ('+' === ($properties['Folder'] ?? '') || str_starts_with($mode, 'D') || preg_match('/(^| )d[r-][w-]/', $mode)) {
                $type = Entry::TYPE_DIRECTORY;
            }

            $this->addEntry($entries, new Entry(
                $this->normalizeName($name),
                $type,
                $this->parseSize($properties['Size'] ?? ''),
                $this->parseSize($properties['Packed Size'] ?? ''),
                $this->parseDate($properties['Modified'] ?? ''),
                '+' === ($properties['Encrypted'] ?? '')
            ));
        }

        return $entries;
    }

    /**
     * {@inheritdoc}
     */
    public function supportsOptions(Format\FormatInterface $format, ExtractOptions $options): bool
    {
        return function_exists('proc_open');
    }

    /**
     * {@inheritdoc}
     */
    protected function formatName(string $name): ?string
    {
        // it ignores the spaces around the names, unless they are quoted
        if (1 !== preg_match('/^[\s"]|\s$/', $name)) {
            return $name;
        }

        return str_contains($name, '"') ? null : '"'.$name.'"';
    }
}
