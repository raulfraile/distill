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
use Distill\Exception\IO\Input\FileCorruptedException;
use Distill\Exception\IO\Input\PasswordException;
use Distill\Exception\Method\OperationNotSupportedException;
use Distill\ExtractOptions;
use Distill\Format;
use Distill\Method\ListMethodInterface;
use Distill\Method\MethodInterface;

/**
 * Extracts files with bsdtar, which is the tar command of macOS, Windows and the BSD systems.
 */
class Bsdtar extends AbstractCommandMethod implements ListMethodInterface
{
    private const MINIMUM_VERSION = '3.3';

    /**
     * Pattern for the name that bsdtar gives to each format, and the library that it needs.
     *
     * Zip files are not here because it asks for the password of the encrypted ones, and there is no safe way to avoid it.
     */
    private const FORMATS = [
        Format\Simple\Tar::class => ['tar|pax', null],
        Format\Composed\TarBz2::class => ['tar|pax', 'bz2lib'],
        Format\Composed\TarGz::class => ['tar|pax', 'zlib'],
        Format\Composed\TarLz::class => ['tar|pax', 'liblzma'],
        Format\Composed\TarLzma::class => ['tar|pax', 'liblzma'],
        Format\Composed\TarXz::class => ['tar|pax', 'liblzma'],
        Format\Composed\TarZ::class => ['tar|pax', null],
        Format\Composed\TarZst::class => ['tar|pax', 'libzstd'],
        Format\Simple\Ar::class => ['^ar\b', null],
        Format\Simple\Cab::class => ['^CAB', 'zlib'],
        Format\Simple\Cpio::class => ['cpio', null],
        Format\Simple\Deb::class => ['^ar\b', null],
        Format\Simple\Iso::class => ['^ISO9660', null],
        Format\Simple\Rar::class => ['^RAR', null],
        Format\Simple\X7z::class => ['^7-Zip', 'liblzma'],
    ];

    /**
     * Formats that say which encoding their names have. On Windows, the names of the others are not listed correctly.
     */
    private const FORMATS_WITH_ENCODING = [Format\Simple\Cab::class, Format\Simple\Rar::class, Format\Simple\X7z::class];

    /**
     * Name of the command.
     */
    private string $command = 'bsdtar';

    /**
     * Version of the command and its libraries.
     */
    private string $version = '';

    /**
     * {@inheritdoc}
     */
    public function extract(string $file, string $target, Format\FormatInterface $format): bool
    {
        $this->checkSupport($format);
        $this->checkFormat($file, $format);

        $this->getFilesystem()->mkdir($target);
        // these options are only different for the root user
        $arguments = ['-xf', $file, '-C', $target, '--no-same-owner', '--no-same-permissions'];
        if ($this->isWindows()) {
            // by default, it expects the names to have the encoding of the system
            $arguments[] = '--options=hdrcharset=UTF-8';
        }

        $namesFile = null;
        if ($this->options?->hasFilters()) {
            $namesFile = $this->createNamesFile($this->listSelectedEntries($file, $format), $target, $format);
            if (null === $namesFile) {
                return true;
            }
            array_push($arguments, '-n', '-T', $namesFile);
        }

        try {
            $exitCode = $this->executeCommand($this->createTarCommand($arguments), $output);
        } finally {
            if (null !== $namesFile) {
                @unlink($namesFile);
            }
        }

        if (0 !== $exitCode) {
            throw $this->createException($file, $format, implode("\n", $output ?? []));
        }

        return true;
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
        if (!$this->canList($format)) {
            throw new OperationNotSupportedException($format, 'list');
        }
        $this->checkFormat($file, $format);

        // it converts the file to a text format that is easy to read. The default list depends on the system
        $exitCode = $this->captureCommand($this->createTarCommand([
            '-cf', '-', '--format=mtree', '--options=mtree:!all,mtree:type,mtree:size,mtree:time', '@'.$file,
        ]), $output, null, $errors);
        if (0 !== $exitCode) {
            throw $this->createException($file, $format, $errors);
        }

        $entries = [];
        foreach (explode("\n", $output) as $line) {
            // for example, "./name\040with\040spaces time=1419071910.0 type=file size=11"
            if (1 !== preg_match('#^\.?/(\S+)((?: \w+=\S*)*)$#', $line, $matches) || '.' === $matches[1]) {
                continue;
            }

            preg_match_all('/ (\w+)=(\S*)/', $matches[2], $properties);
            $properties = array_combine($properties[1], $properties[2]);
            $type = match ($properties['type'] ?? '') {
                'dir' => Entry::TYPE_DIRECTORY,
                'link' => Entry::TYPE_LINK,
                default => Entry::TYPE_FILE,
            };
            $time = preg_replace('/\..*$/', '', $properties['time'] ?? '');

            $name = preg_replace_callback('/\\\\([0-7]{3})/', fn(array $code): string => chr(octdec($code[1])), $matches[1]);
            $this->addEntry($entries, new Entry(
                $this->isWindows() ? (string) sapi_windows_cp_conv(sapi_windows_cp_get('ansi'), 65001, $name) : $name,
                $type,
                Entry::TYPE_DIRECTORY === $type ? 0 : $this->parseSize($properties['size'] ?? ''),
                null,
                1 === preg_match('/^-?\d{1,12}$/', $time) ? new \DateTimeImmutable('@'.$time) : null
            ));
        }

        return $entries;
    }

    /**
     * {@inheritdoc}
     */
    public function isSupported(): bool
    {
        if (null === $this->supported) {
            $this->supported = false;
            foreach (['bsdtar', 'tar'] as $command) {
                if (!$this->existsCommand($command)) {
                    continue;
                }

                $this->command = $command;
                $version = null;
                $this->executeCommand($this->createCommand($command, ['--version']), $version);
                $this->version = implode("\n", $version ?? []);
                if (1 === preg_match('/^bsdtar (\d+\.\d+)/', $this->version, $matches)) {
                    $this->supported = version_compare($matches[1], self::MINIMUM_VERSION, '>=');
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
    public function isFormatSupported(?Format\FormatInterface $format = null): bool
    {
        if (null === $format || !isset(self::FORMATS[$format::getClass()]) || !$this->isSupported()) {
            return false;
        }

        if ($this->isWindows() && $this->isTarSupportedByOthers($format)) {
            return false;
        }

        $library = self::FORMATS[$format::getClass()][1];

        return null === $library || str_contains($this->version, $library.'/');
    }

    /**
     * {@inheritdoc}
     */
    public static function getUncompressionSpeedLevel(?Format\FormatInterface $format = null): int
    {
        // the commands for a single format are preferred, as they support all its features
        return MethodInterface::SPEED_LEVEL_MIDDLE;
    }

    /**
     * {@inheritdoc}
     */
    public function supportsOptions(Format\FormatInterface $format, ExtractOptions $options): bool
    {
        // it uncompresses everything to list the files, which the filters need, and there is no way to limit that
        return parent::supportsOptions($format, $options->withoutFilters())
            && !($options->hasFilters() && ($options->hasLimits() || !$this->canList($format)));
    }

    /**
     * Checks whether a format is a tar file that PHP or 7zip can extract. They are preferred on Windows, as bsdtar only
     * supports there the names with characters of the language of the system.
     * @param Format\FormatInterface $format Format.
     *
     * @return bool
     */
    private function isTarSupportedByOthers(Format\FormatInterface $format): bool
    {
        return $format instanceof Format\Simple\Tar
            || $format instanceof Format\Composed\TarGz
            || $format instanceof Format\Composed\TarBz2
            || ($format instanceof Format\ComposedFormatInterface && null !== $this->findWindowsCommand('7z'));
    }

    /**
     * Checks whether the names of the files can be listed.
     * @param Format\FormatInterface $format Format.
     *
     * @return bool
     */
    private function canList(Format\FormatInterface $format): bool
    {
        return !$this->isWindows() || in_array($format::getClass(), self::FORMATS_WITH_ENCODING, true);
    }

    /**
     * Checks that a file has the expected format.
     *
     * The command detects the format from the contents, and also reads others that should not be used here: it would
     * wait for the password of an encrypted zip file, and mtree files may refer to other files of the system.
     * @param string                 $file   Compressed file.
     * @param Format\FormatInterface $format Format.
     *
     * @throws FileCorruptedException
     */
    private function checkFormat(string $file, Format\FormatInterface $format): void
    {
        // it stops after the first file. The exit code is not useful, as it is an error if there are no files
        $this->captureCommand($this->createTarCommand(['--passphrase', 'none', '-tvvqf', $file, '*']), $output);

        preg_match_all('/^Archive Format: (.*),  Compression: /m', $output, $matches);
        if (1 !== preg_match('/'.self::FORMATS[$format::getClass()][0].'/i', (string) end($matches[1]))) {
            throw new FileCorruptedException($file);
        }
    }

    /**
     * Creates a command. Some formats need a locale with UTF-8 to read the names that are not in English.
     * @param string[] $arguments Arguments.
     *
     * @return string|string[]
     */
    private function createTarCommand(array $arguments): string|array
    {
        if ($this->isWindows()) {
            return $this->createCommand($this->command, $arguments);
        }

        $locale = 'Darwin' === PHP_OS_FAMILY ? 'en_US.UTF-8' : 'C.UTF-8';

        return $this->createCommand('env', ['LC_ALL='.$locale, $this->command, ...$arguments]);
    }

    /**
     * Creates the exception for a file that cannot be read.
     * @param string                 $file   Compressed file.
     * @param Format\FormatInterface $format Format.
     * @param string                 $errors Errors of the command.
     *
     * @return FileCorruptedException|OperationNotSupportedException|PasswordException
     */
    private function createException(
        string $file,
        Format\FormatInterface $format,
        string $errors
    ): FileCorruptedException|OperationNotSupportedException|PasswordException {
        if (1 === preg_match('/unreadable filename|cannot be converted/i', $errors)) {
            return new OperationNotSupportedException($format, 'read some of the names in the');
        }

        return 1 === preg_match('/encrypt(ed|ion)\b.* not supported/i', $errors)
            ? new PasswordException($file, true)
            : new FileCorruptedException($file);
    }

    /**
     * {@inheritdoc}
     */
    protected function formatName(string $name): ?string
    {
        // there is one on each line
        if (str_contains($name, "\n")) {
            return null;
        }

        if ($this->isWindows()) {
            // it reads them with the encoding of the system
            $name = sapi_windows_cp_conv(65001, sapi_windows_cp_get('ansi'), $name);
            if (null === $name) {
                return null;
            }
        }

        // they are patterns. With the prefix, the ones that start with "-" are not options
        return './'.addcslashes($name, '*?[]\\');
    }
}
