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

namespace Distill\Extractor;

use Distill\Entry;
use Distill\Exception\IO\Input\EntryNotFoundException;
use Distill\Exception\IO\Input\FileCorruptedException;
use Distill\Exception\IO\Input\FileFormatNotSupportedException;
use Distill\Exception\IO\Input\LimitExceededException;
use Distill\Exception\IO\Input\PasswordException;
use Distill\Exception\Method\OperationNotSupportedException;
use Distill\ExtractOptions;
use Distill\Extractor\Util\Filesystem;
use Distill\Format\ComposedFormatInterface;
use Distill\Format\FormatChain;
use Distill\Format\FormatChainInterface;
use Distill\Format\FormatInterface;
use Distill\Format\Simple\Bz2;
use Distill\Format\Simple\Gz;
use Distill\Format\Simple\Lz;
use Distill\Format\Simple\Lzma;
use Distill\Format\Simple\Tar;
use Distill\Format\Simple\Xz;
use Distill\Format\Simple\Z;
use Distill\Format\Simple\Zst;
use Distill\Method\AbstractMethod;
use Distill\Method\Command\AbstractCommandMethod;
use Distill\Method\Command\Bsdtar;
use Distill\Method\Extension\PharData;
use Distill\Method\ListMethodInterface;
use Distill\Method\MethodInterface;
use Distill\Method\Native\GzipExtractor;
use Distill\Method\Native\GzipExtractor\FileHeader;
use Distill\Method\Native\XzExtractor;
use Distill\Method\Native\ZipExtractor;
use Distill\Method\OptionsMethodInterface;
use Distill\SignatureDetector;
use Distill\SupportCheckerInterface;

class Extractor implements ExtractorInterface
{
    /**
     * @var MethodInterface[]
     */
    protected array $methods;

    /**
     * @var SupportCheckerInterface $supportChecker
     */
    protected SupportCheckerInterface $supportChecker;

    /**
     * @var Filesystem $filesystem
     */
    protected Filesystem $filesystem;

    /**
     * File of the current operation, as it was given by the user.
     */
    protected string $source = '';

    /**
     * Options of the current operation, NULL if there are not any.
     */
    protected ?ExtractOptions $options = null;

    /**
     * Maximum size of the extracted files in the current operation, NULL if there is no limit.
     */
    protected ?int $maxSize = null;

    /**
     * Directory for the temporary files, NULL to use the target.
     */
    protected ?string $workDirectory = null;

    /**
     * Constructor.
     * @param MethodInterface[]       $methods
     * @param SupportCheckerInterface $supportChecker
     */
    public function __construct(array $methods, SupportCheckerInterface $supportChecker)
    {
        $this->methods = $methods;
        $this->supportChecker = $supportChecker;
        $this->filesystem = new Filesystem();
    }

    /**
     * {@inheritdoc}
     *
     * @param ExtractOptions|null $options Options.
     *
     * @throws LimitExceededException
     * @throws PasswordException
     * @throws OperationNotSupportedException
     */
    public function extract(
        string $source,
        string $target,
        FormatChainInterface $chainFormat,
        ?ExtractOptions $options = null
    ): bool {
        $formats = $chainFormat->getChainFormats();
        $this->checkFormats($source, $formats);

        return $this->run($source, $options, function (string $source) use ($target, $formats): bool {
            return $this->extractToTarget($target, fn(string $target): bool => $this->extractChain($source, $target, $formats));
        });
    }

    /**
     * Extracts a file whose format was detected from its contents. If it is a compressed tar file, its files
     * are extracted.
     * @param string              $source  Source file.
     * @param string              $target  Target directory.
     * @param FormatInterface     $format  Detected format.
     * @param ExtractOptions|null $options Options.
     *
     * @throws FileCorruptedException
     * @throws FileFormatNotSupportedException
     * @throws LimitExceededException
     * @throws PasswordException
     * @throws OperationNotSupportedException
     *
     * @return bool
     */
    public function extractDetected(
        string $source,
        string $target,
        FormatInterface $format,
        ?ExtractOptions $options = null
    ): bool {
        $this->checkFormats($source, [$format]);

        return $this->run($source, $options, function (string $source) use ($target, $format): bool {
            return $this->extractToTarget($target, fn(string $target): bool => $this->extractDetectedFormat($source, $target, $format));
        });
    }

    /**
     * Lists the contents of a file.
     * @param string               $source      Source file.
     * @param FormatChainInterface $chainFormat Formats.
     * @param bool                 $isDetected  Whether the format was detected from the contents.
     * @param ExtractOptions|null  $options     Limits for the temporary files that some formats need, filters and password.
     *
     * @throws FileCorruptedException
     * @throws FileFormatNotSupportedException
     * @throws LimitExceededException
     * @throws PasswordException
     * @throws OperationNotSupportedException
     *
     * @return Entry[]
     */
    public function listEntries(
        string $source,
        FormatChainInterface $chainFormat,
        bool $isDetected = false,
        ?ExtractOptions $options = null
    ): array {
        $formats = $chainFormat->getChainFormats();
        $this->checkFormats($source, $formats);

        return $this->run($source, $options, function (string $source) use ($formats, $isDetected): array {
            $this->workDirectory = $this->filesystem->createPrivateDirectory(sys_get_temp_dir());

            try {
                $lastFormat = array_pop($formats);
                foreach ($formats as $format) {
                    $source = $this->extractIntermediate($source, $this->createTemporaryDirectory(), $format);
                }

                $entries = $isDetected
                    ? $this->listDetectedFormat($source, $lastFormat)
                    : $this->listFormat($source, $lastFormat);

                return null === $this->options
                    ? $entries
                    : array_values(array_filter($entries, fn(Entry $entry): bool => $this->options->matches($entry->name)));
            } finally {
                $this->filesystem->removeTemporaryDirectory($this->workDirectory);
            }
        });
    }

    /**
     * Opens a single file of a compressed file.
     * @param string               $source      Source file.
     * @param string               $name        Name of the file to open.
     * @param FormatChainInterface $chainFormat Formats.
     * @param bool                 $isDetected  Whether the format was detected from the contents.
     * @param ExtractOptions       $options     Options that only select that file.
     *
     * @throws EntryNotFoundException
     * @throws FileCorruptedException
     * @throws FileFormatNotSupportedException
     * @throws LimitExceededException
     * @throws PasswordException
     * @throws OperationNotSupportedException
     *
     * @return resource
     */
    public function openEntry(
        string $source,
        string $name,
        FormatChainInterface $chainFormat,
        bool $isDetected,
        ExtractOptions $options
    ) {
        $directory = $this->filesystem->createPrivateDirectory(sys_get_temp_dir());
        $target = $directory.DIRECTORY_SEPARATOR.'entry';

        try {
            $success = $isDetected
                ? $this->extractDetected($source, $target, $chainFormat->getChainFormats()[0], $options)
                : $this->extract($source, $target, $chainFormat, $options);
            if (!$success) {
                throw new FileCorruptedException($source);
            }

            $file = $this->findOnlyFile($target) ?? throw new EntryNotFoundException($source, $name);

            return $this->openTemporaryFile($file);
        } finally {
            $this->filesystem->removeTemporaryDirectory($directory);
        }
    }

    /**
     * Finds the only regular file of a directory and its subdirectories. Its name may not be the original one, as some
     * systems do not allow all the characters.
     * @param string $directory
     *
     * @return string|null NULL if there is none, or more than one.
     */
    private function findOnlyFile(string $directory): ?string
    {
        $found = null;
        // links are not followed, as they could point to any file of the system
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS)
        );
        /** @var \SplFileInfo $file */
        foreach ($iterator as $file) {
            if ($file->isLink() || !$file->isFile()) {
                continue;
            }
            if (null !== $found) {
                return null;
            }
            $found = $file->getPathname();
        }

        return $found;
    }

    /**
     * Opens a file that is going to be deleted.
     * @param string $file
     *
     * @return resource
     */
    private function openTemporaryFile(string $file)
    {
        // the original permissions may not allow to read it
        @chmod($file, 0o600);
        $stream = fopen($file, 'rb');
        if (false === $stream) {
            throw new \RuntimeException('Failed to open the extracted file');
        }

        if ('\\' !== DIRECTORY_SEPARATOR) {
            // the contents are available until it is closed, although the file is deleted
            return $stream;
        }

        // Windows does not delete open files
        $copy = tmpfile();
        if (false === $copy || false === stream_copy_to_stream($stream, $copy)) {
            throw new \RuntimeException('Failed to copy the extracted file');
        }
        fclose($stream);
        rewind($copy);

        return $copy;
    }

    /**
     * Checks that all the formats are supported.
     * @param string            $source
     * @param FormatInterface[] $formats
     *
     * @throws FileFormatNotSupportedException
     */
    protected function checkFormats(string $source, array $formats): void
    {
        foreach ($formats as $format) {
            if (false === $this->supportChecker->isFormatSupported($format)) {
                throw new FileFormatNotSupportedException($source, $format);
            }
        }
    }

    /**
     * Runs an operation with the given options.
     * @param string              $source    Source file.
     * @param ExtractOptions|null $options   Options.
     * @param \Closure            $operation Operation, which receives the absolute path of the file.
     *
     * @return mixed
     */
    protected function run(string $source, ?ExtractOptions $options, \Closure $operation): mixed
    {
        // some commands run in the target directory, so relative paths cannot be used
        $path = $this->getAbsolutePath($source);

        $this->source = $source;
        // the checksum has already been checked, and it does not depend on the methods
        $needsOptions = null !== $options
            && ($options->hasLimits() || $options->hasFilters() || null !== $options->password);
        $this->options = $needsOptions ? $options : null;
        $this->maxSize = $this->options?->getMaxExtractedSize(filesize($path));

        try {
            return $operation($path);
        } catch (FileCorruptedException $e) {
            if ($source === $e->getFilename()) {
                throw $e;
            }

            // it may be a temporary file, unknown for the user
            throw new FileCorruptedException($source, $e->getSeverity(), 0, $e);
        } catch (PasswordException $e) {
            throw $source === $e->getFilename() ? $e : new PasswordException($source, $e->isMissing(), 0, $e);
        } finally {
            $this->options = null;
            $this->workDirectory = null;
        }
    }

    /**
     * Extracts to the target directory. If there are options, the files are moved there when everything is right,
     * to not leave the files of a rejected one.
     * @param string   $target  Target directory.
     * @param \Closure $extract Function that extracts the files to the given directory.
     *
     * @return bool
     */
    protected function extractToTarget(string $target, \Closure $extract): bool
    {
        $target = $this->getAbsolutePath($target);
        $isNewTarget = !file_exists($target);
        $success = false;
        $stageDirectory = null;

        try {
            $this->filesystem->mkdir($target);
            // inside the target, as it may be the only directory with write permissions
            $stageDirectory = $this->filesystem->createPrivateDirectory($target);
            $outputDirectory = $stageDirectory.DIRECTORY_SEPARATOR.'output';
            $this->workDirectory = $stageDirectory.DIRECTORY_SEPARATOR.'work';
            $this->filesystem->mkdir($outputDirectory);
            $this->filesystem->mkdir($this->workDirectory);

            $success = $extract($outputDirectory);
            if ($success) {
                $this->filesystem->secureContents(
                    $outputDirectory,
                    true === $this->options?->hasFilters() ? $this->options->isExcluded(...) : null
                );
                $this->filesystem->moveContents($outputDirectory, $target);
            }

            return $success;
        } finally {
            if (null !== $stageDirectory) {
                $this->filesystem->removeTemporaryDirectory($stageDirectory);
            }
            if (!$success && $isNewTarget) {
                @rmdir($target);
            }
        }
    }

    /**
     * Extracts a compressed file of a given format.
     * @param string          $source
     * @param string          $target
     * @param FormatInterface $format
     * @param bool            $isFinal Whether these are the files that the user wants.
     *
     * @return bool
     */
    protected function extractFormat(string $source, string $target, FormatInterface $format, bool $isFinal = true): bool
    {
        if (null !== $this->options) {
            return $this->extractFormatWithOptions($source, $target, $format, $isFinal);
        }

        $success = false;
        foreach ($this->getMethodsByLevel($format) as $method) {
            if (!$method->isFormatSupported($format) || !$method->isSupported()) {
                continue;
            }

            if ($method instanceof PharData && $format instanceof ComposedFormatInterface
                && $this->supportChecker->isFormatChainSupported(new FormatChain($format->getComposedFormats()))) {
                // it does not keep the links, and the methods for each part may do it
                continue;
            }

            $success = $method->extract($source, $target, $format);
            if ($success) {
                break;
            }
            $this->removeAttempt($target);
        }

        if (false === $success && $format instanceof ComposedFormatInterface) {
            // there is no method for the whole format, but there may be for each part
            $success = $this->extractChain($source, $target, $format->getComposedFormats(), $isFinal);
        }

        return $success;
    }

    /**
     * Extracts a compressed file of a given format, with the options.
     * @param string          $source
     * @param string          $target
     * @param FormatInterface $format
     * @param bool            $isFinal
     *
     * @throws LimitExceededException
     * @throws PasswordException
     * @throws OperationNotSupportedException
     *
     * @return bool
     */
    protected function extractFormatWithOptions(string $source, string $target, FormatInterface $format, bool $isFinal): bool
    {
        $options = $this->options;
        $isCompressor = $this->isCompressor($format);
        if (!$isFinal || $isCompressor) {
            // there is a single file, which is checked afterwards
            $options = $options->withoutFilters();
        }

        $isAnyMethod = false;
        foreach ($this->getExactMethodsFirst($format) as $method) {
            if (!$method instanceof OptionsMethodInterface || !$method->isFormatSupported($format)
                || !$method->isSupported() || !$method->supportsOptions($format, $options)) {
                continue;
            }

            $isAnyMethod = true;
            $guard = $this->createGuard($target, $isFinal);

            // bsdtar would uncompress everything without any limit
            if ($method instanceof ListMethodInterface && $options->hasLimits() && !$isCompressor && !$method instanceof Bsdtar) {
                // reject it before writing anything if it is already known that it exceeds the limits
                $entries = $this->listWithOptions($method, $source, $format, $options);
                $size = array_sum(array_map(fn(Entry $entry): int => $entry->size ?? 0, $entries));
                $files = array_filter($entries, fn(Entry $entry): bool => !$this->isRoot($entry));
                $guard->check($size, count($files));
                if (null !== $options->maxFiles) {
                    $guard->check($size, $this->countPaths($entries, $options->maxFiles));
                }
            }

            if ($method->extractWithOptions($source, $target, $format, $options, $guard)) {
                $guard->checkDirectory();
                if ($isFinal && $isCompressor) {
                    $this->removeUnselectedFile($target);
                }

                return true;
            }
            $this->removeAttempt($target);
        }

        if ($format instanceof ComposedFormatInterface) {
            return $this->extractChain($source, $target, $format->getComposedFormats(), $isFinal);
        }

        if (!$isAnyMethod) {
            throw new OperationNotSupportedException($format, 'extract with options');
        }

        return false;
    }

    /**
     * Removes the files that a method left before failing. If there were links, the next method could write in the places
     * they point to.
     * @param string $target Private directory.
     */
    private function removeAttempt(string $target): void
    {
        if (is_dir($target)) {
            $this->filesystem->removeTemporaryDirectory($target);
            $this->filesystem->mkdir($target);
        }
    }

    /**
     * Counts the files and directories that are needed for some entries. A long name may need thousands of directories,
     * although they are not in the list.
     * @param Entry[] $entries
     * @param int     $maxFiles Number to stop at when it is exceeded.
     *
     * @return int
     */
    private function countPaths(array $entries, int $maxFiles): int
    {
        $paths = [];
        foreach ($entries as $entry) {
            // a hash instead of the path, as the paths of all the parents may need a lot of memory
            $path = '';
            foreach (preg_split('\\' === DIRECTORY_SEPARATOR ? '#[/\\\\]#' : '#/#', $entry->name) as $part) {
                if ('' === $part || '.' === $part) {
                    continue;
                }
                $path = hash('xxh128', $path.'/'.$part, true);
                $paths[$path] = true;
                if (count($paths) > $maxFiles) {
                    return count($paths);
                }
            }
        }

        return count($paths);
    }

    /**
     * Removes the file extracted from a format that only contains one, unless it matches the filters.
     * @param string $directory Directory.
     */
    protected function removeUnselectedFile(string $directory): void
    {
        $file = $this->findExtractedFile($directory);
        if (null !== $file && !$this->options->matches(basename($file))) {
            $this->filesystem->remove($file);
        }
    }

    /**
     * Gets the methods, starting with the ones that run in PHP: they check the limits before writing and do not need
     * to parse the output of a command.
     *
     * @return MethodInterface[]
     */
    protected function getExactMethodsFirst(FormatInterface $format): array
    {
        $methods = $this->getMethodsByLevel($format);
        // the native methods that uncompress are exact too, but slower than the commands
        $getOrder = fn(MethodInterface $method): int => match (true) {
            $method instanceof AbstractCommandMethod => 1,
            $method instanceof GzipExtractor, $method instanceof XzExtractor, $method instanceof ZipExtractor => 2,
            default => 0,
        };
        usort($methods, fn(MethodInterface $a, MethodInterface $b): int => $getOrder($a) <=> $getOrder($b));

        return $methods;
    }

    /**
     * Gets the methods, starting from the ones with the highest level for a format.
     * @param FormatInterface $format
     *
     * @return MethodInterface[]
     */
    private function getMethodsByLevel(FormatInterface $format): array
    {
        $methods = $this->methods;
        usort($methods, fn(MethodInterface $a, MethodInterface $b): int => $b::getUncompressionSpeedLevel($format) <=> $a::getUncompressionSpeedLevel($format));

        return $methods;
    }

    /**
     * Creates a guard to check the limits.
     * @param string $directory Directory where the files are extracted.
     * @param bool   $isFinal   Whether these are the files that the user wants.
     *
     * @return LimitGuard
     */
    protected function createGuard(string $directory, bool $isFinal): LimitGuard
    {
        $maxSize = $this->maxSize;
        if (!$isFinal && null !== $maxSize) {
            // a tar file is bigger than its contents, up to 10 KB if they are empty and 1 KB more for each file
            $maxSize = $maxSize > intdiv(PHP_INT_MAX, 4) ? null : 2 * $maxSize + 1048576;
        }

        return new LimitGuard($this->source, $directory, $maxSize, $this->options->maxFiles);
    }

    /**
     * Extracts a file compressed several times.
     * @param string            $source  Source file.
     * @param string            $target  Target directory.
     * @param FormatInterface[] $formats Formats, starting from the outermost.
     * @param bool              $isFinal Whether these are the files that the user wants.
     *
     * @return bool
     */
    protected function extractChain(string $source, string $target, array $formats, bool $isFinal = true): bool
    {
        $lastFormat = array_pop($formats);
        $tempDirectories = [];

        try {
            foreach ($formats as $format) {
                $tempDirectories[] = $tempDirectory = $this->createTemporaryDirectory($target);
                $source = $this->extractIntermediate($source, $tempDirectory, $format);
            }

            return $this->extractFormat($source, $target, $lastFormat, $isFinal);
        } finally {
            foreach ($tempDirectories as $directory) {
                $this->filesystem->removeTemporaryDirectory($directory);
            }
        }
    }

    /**
     * Extracts a file that contains another compressed file.
     * @param string          $source    Source file.
     * @param string          $directory Temporary directory.
     * @param FormatInterface $format    Format.
     *
     * @throws FileCorruptedException
     *
     * @return string Path of the extracted file.
     */
    protected function extractIntermediate(string $source, string $directory, FormatInterface $format): string
    {
        if (!$this->extractFormat($source, $directory, $format, false)) {
            throw new FileCorruptedException($source);
        }

        return $this->findExtractedFile($directory) ?? throw new FileCorruptedException($source);
    }

    /**
     * Extracts a file whose format was detected from its contents.
     * @param string          $source Source file.
     * @param string          $target Target directory.
     * @param FormatInterface $format Detected format.
     *
     * @return bool
     */
    protected function extractDetectedFormat(string $source, string $target, FormatInterface $format): bool
    {
        $tempDirectory = $this->createTemporaryDirectory($target);

        try {
            $source = $this->linkWithExtension($source, $tempDirectory, $format);
            if (!$this->isCompressor($format)) {
                return $this->extractFormat($source, $target, $format);
            }

            $file = $this->extractIntermediate($source, $tempDirectory.DIRECTORY_SEPARATOR.'output', $format);
            if ((new SignatureDetector())->detect($file) instanceof Tar) {
                $tar = new Tar();
                $this->checkFormats($this->source, [$tar]);

                return $this->extractFormat($this->linkWithExtension($file, $tempDirectory, $tar), $target, $tar);
            }

            if (null !== $this->options) {
                $this->createGuard(dirname($file), true)->checkDirectory();
            }
            $this->filesystem->mkdir($target);
            if (null !== $this->options && !$this->options->matches(basename($file))) {
                return true;
            }
            $this->filesystem->rename($file, $target.DIRECTORY_SEPARATOR.basename($file));

            return true;
        } finally {
            $this->filesystem->removeTemporaryDirectory($tempDirectory);
        }
    }

    /**
     * Lists the contents of a file of a given format.
     * @param string          $source
     * @param FormatInterface $format
     *
     * @throws OperationNotSupportedException
     *
     * @return Entry[]
     */
    protected function listFormat(string $source, FormatInterface $format): array
    {
        if ($this->isCompressor($format)) {
            $name = $format instanceof Gz ? FileHeader::getFilename($source) : null;

            // these formats do not store the size, or not always
            return [new Entry($name ?? pathinfo($source, PATHINFO_FILENAME), Entry::TYPE_FILE, null, filesize($source))];
        }

        foreach ($this->getExactMethodsFirst($format) as $method) {
            if ($method instanceof Bsdtar && $this->options?->hasLimits()) {
                // it uncompresses everything, and there is no way to limit that
                continue;
            }

            if ($method instanceof ListMethodInterface && $method->isFormatSupported($format) && $method->isSupported()) {
                return null === $this->options
                    ? $method->listEntries($source, $format)
                    : $this->listWithOptions($method, $source, $format, $this->options);
            }
        }

        if ($format instanceof ComposedFormatInterface) {
            $formats = $format->getComposedFormats();
            $lastFormat = array_pop($formats);
            foreach ($formats as $part) {
                $source = $this->extractIntermediate($source, $this->createTemporaryDirectory(), $part);
            }

            return $this->listFormat($source, $lastFormat);
        }

        throw new OperationNotSupportedException($format, 'list');
    }

    /**
     * Lists the selected files, without keeping the others in memory. It stops if there are too many.
     * @param ListMethodInterface $method
     * @param string              $source
     * @param FormatInterface     $format
     * @param ExtractOptions      $options
     *
     * @throws LimitExceededException
     *
     * @return Entry[]
     */
    private function listWithOptions(
        ListMethodInterface $method,
        string $source,
        FormatInterface $format,
        ExtractOptions $options
    ): array {
        $files = 0;
        $filter = function (Entry $entry) use ($options, &$files): bool {
            if (!$options->matches($entry->name)) {
                return false;
            }
            if (null !== $options->maxFiles && !$this->isRoot($entry) && ++$files > $options->maxFiles) {
                throw new LimitExceededException($this->source, $options->maxFiles, 'files');
            }

            return true;
        };

        if (!$method instanceof AbstractMethod) {
            return array_values(array_filter($method->listEntries($source, $format, $options->password), $filter));
        }

        $method->setEntryFilter($filter);
        try {
            return $method->listEntries($source, $format, $options->password);
        } finally {
            $method->setEntryFilter(null);
        }
    }

    /**
     * Checks whether an entry is the root directory itself, which many files have.
     * @param Entry $entry
     *
     * @return bool
     */
    private function isRoot(Entry $entry): bool
    {
        return in_array($entry->name, ['.', './', '/'], true);
    }

    /**
     * Lists the contents of a file whose format was detected from its contents.
     * @param string          $source
     * @param FormatInterface $format
     *
     * @return Entry[]
     */
    protected function listDetectedFormat(string $source, FormatInterface $format): array
    {
        $compressedSize = filesize($source);
        $source = $this->linkWithExtension($source, $this->workDirectory, $format);
        if (!$this->isCompressor($format)) {
            return $this->listFormat($source, $format);
        }

        $file = $this->extractIntermediate($source, $this->createTemporaryDirectory(), $format);
        if ((new SignatureDetector())->detect($file) instanceof Tar) {
            return $this->listFormat($file, new Tar());
        }

        return [new Entry(basename($file), Entry::TYPE_FILE, filesize($file), $compressedSize)];
    }

    /**
     * Gets a path for a temporary directory. The caller must delete it, except inside the work directory.
     * @param string|null $target Directory to use if there is not any work directory.
     *
     * @return string
     */
    protected function createTemporaryDirectory(?string $target = null): string
    {
        return ($this->workDirectory ?? $target).DIRECTORY_SEPARATOR.uniqid('.distill-', true);
    }

    /**
     * Links a file, or copies it if links are not supported, adding the extension of its format. Many commands and
     * extensions need it.
     * @param string          $file      File.
     * @param string          $directory Directory for the link.
     * @param FormatInterface $format    Format.
     *
     * @return string Path of the link.
     */
    protected function linkWithExtension(string $file, string $directory, FormatInterface $format): string
    {
        $this->filesystem->mkdir($directory);
        $link = $directory.DIRECTORY_SEPARATOR.basename($file).'.'.$format->getExtensions()[0];
        if (!@symlink($file, $link)) {
            $this->filesystem->copy($file, $link);
        }

        return $link;
    }

    /**
     * Checks whether a format compresses a single file.
     * @param FormatInterface $format Format.
     *
     * @return bool
     */
    protected function isCompressor(FormatInterface $format): bool
    {
        foreach ([Bz2::class, Gz::class, Lz::class, Lzma::class, Xz::class, Z::class, Zst::class] as $class) {
            if ($format instanceof $class) {
                return true;
            }
        }

        return false;
    }

    /**
     * Finds the file extracted to a temporary directory.
     * @param string $directory Directory.
     *
     * @return string|null
     */
    protected function findExtractedFile(string $directory): ?string
    {
        foreach (new \FilesystemIterator($directory, \FilesystemIterator::SKIP_DOTS) as $file) {
            // a link could point to any file of the system
            if ($file->isFile() && !$file->isLink()) {
                return $file->getPathname();
            }
        }

        return null;
    }

    /**
     * Gets the absolute path of a file, without resolving links as the name may be needed.
     * @param string $path Path.
     *
     * @return string
     */
    protected function getAbsolutePath(string $path): string
    {
        if (preg_match('#^([a-z]:)?[/\\\\]|^[a-z][a-z0-9.+-]*://#i', $path) || false === $directory = getcwd()) {
            return $path;
        }

        return $directory.DIRECTORY_SEPARATOR.$path;
    }
}
