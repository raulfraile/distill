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

namespace Distill;

use Distill\Exception\IO\Output\TargetDirectoryNotWritableException;
use Distill\Extractor\Util\Filesystem;
use Distill\Format\FormatChain;
use Distill\Format\FormatChainInterface;
use Distill\Format\FormatInterface;

class Distill
{
    /**
     * Container.
     * @var Container
     */
    protected Container $container;

    /**
     * Whether or not the container has been initialized.
     * @var bool
     */
    protected bool $initialized;

    /**
     * Disabled methods.
     * @var string[]
     */
    protected array $disabledMethods;

    /**
     * Disabled formats.
     * @var string[]
     */
    protected array $disabledFormats;

    /**
     * Filesystem object to perform fs operations.
     * @var Filesystem
     */
    protected Filesystem $filesystem;

    /**
     * Constructor.
     */
    public function __construct()
    {
        $this->initialized = false;
        // shar files are shell scripts: extracting them runs whatever they contain
        $this->disabledMethods = [Method\Command\Unshar::getName()];
        $this->disabledFormats = [];

        $this->filesystem = new Filesystem();
    }

    /**
     * Initializes the container.
     */
    protected function initialize(): void
    {
        $this->container = new Container($this->disabledMethods, $this->disabledFormats);
        $this->initialized = true;
    }

    /**
     * Initialize the DIC if it has not been initialized already.
     */
    protected function initializeIfNotInitialized(): void
    {
        if (false === $this->initialized) {
            $this->initialize();
        }
    }

    /**
     * Extracts the compressed file into the given path.
     * @param string                 $source Compressed file
     * @param string                 $target Destination path
     * @param Format\FormatInterface $format
     *
     * @throws Exception\IO\Input\ChecksumException
     * @throws Exception\IO\Input\FileEmptyException
     * @throws Exception\IO\Input\FileFormatNotSupportedException
     * @throws Exception\IO\Input\FileNotFoundException
     * @throws Exception\IO\Input\FileNotReadableException
     * @throws Exception\IO\Input\FileUnknownFormatException
     * @throws Exception\IO\Input\LimitExceededException
     * @throws Exception\IO\Input\PasswordException
     * @throws Exception\IO\Output\TargetDirectoryNotWritableException
     * @throws Exception\Method\OperationNotSupportedException There is no available method for the options.
     *
     * @return bool
     */
    public function extract(
        string $source,
        string $target,
        ?FormatInterface $format = null,
        ?ExtractOptions $options = null
    ): bool {
        $this->checkChecksum($source, $options);
        [$formatChain, $isDetected] = $this->getFormatChain($source, $format);

        if (true === file_exists($target) && false === is_writable($target)) {
            throw new Exception\IO\Output\TargetDirectoryNotWritableException($target);
        }

        $extractor = $this->container->createExtractor();

        return $isDetected
            ? $extractor->extractDetected($source, $target, $formatChain->getChainFormats()[0], $options)
            : $extractor->extract($source, $target, $formatChain, $options);
    }

    /**
     * Lists the contents of a compressed file, without extracting it.
     *
     * Files such as tar.xz have to be uncompressed to a temporary directory. The options can limit
     * their size.
     * @param string               $source  Compressed file.
     * @param FormatInterface|null $format  Format, NULL to guess it.
     * @param ExtractOptions|null  $options Options.
     *
     * @throws Exception\IO\Input\FileCorruptedException
     * @throws Exception\IO\Input\ChecksumException
     * @throws Exception\IO\Input\FileEmptyException
     * @throws Exception\IO\Input\FileFormatNotSupportedException
     * @throws Exception\IO\Input\FileNotFoundException
     * @throws Exception\IO\Input\FileNotReadableException
     * @throws Exception\IO\Input\FileUnknownFormatException
     * @throws Exception\IO\Input\LimitExceededException
     * @throws Exception\IO\Input\PasswordException
     * @throws Exception\Method\OperationNotSupportedException There is no available method to list the format.
     *
     * @return Entry[]
     */
    public function listEntries(string $source, ?FormatInterface $format = null, ?ExtractOptions $options = null): array
    {
        $this->checkChecksum($source, $options);
        [$formatChain, $isDetected] = $this->getFormatChain($source, $format);

        return $this->container->createExtractor()->listEntries($source, $formatChain, $isDetected, $options);
    }

    /**
     * Reads a single file of a compressed file, without extracting the others. Use readStream() if it may be big.
     * @param string               $source  Compressed file.
     * @param string               $name    Name of the file, as in listEntries(). It is not a pattern.
     * @param FormatInterface|null $format  Format, NULL to guess it.
     * @param ExtractOptions|null  $options Options. The maximum number of files is ignored.
     *
     * @throws Exception\IO\Input\ChecksumException
     * @throws Exception\IO\Input\EntryNotFoundException
     * @throws Exception\IO\Input\FileCorruptedException
     * @throws Exception\IO\Input\FileEmptyException
     * @throws Exception\IO\Input\FileFormatNotSupportedException
     * @throws Exception\IO\Input\FileNotFoundException
     * @throws Exception\IO\Input\FileNotReadableException
     * @throws Exception\IO\Input\FileUnknownFormatException
     * @throws Exception\IO\Input\LimitExceededException
     * @throws Exception\IO\Input\PasswordException
     * @throws Exception\Method\OperationNotSupportedException There is no available method to select a file.
     *
     * @return string Contents of the file.
     */
    public function read(
        string $source,
        string $name,
        ?FormatInterface $format = null,
        ?ExtractOptions $options = null
    ): string {
        $stream = $this->readStream($source, $name, $format, $options);

        try {
            $contents = stream_get_contents($stream);
        } finally {
            fclose($stream);
        }

        return false === $contents ? throw new \RuntimeException('Failed to read the extracted file') : $contents;
    }

    /**
     * Opens a single file of a compressed file, without extracting the others. The contents are not kept in memory.
     * @param string               $source  Compressed file.
     * @param string               $name    Name of the file, as in listEntries(). It is not a pattern.
     * @param FormatInterface|null $format  Format, NULL to guess it.
     * @param ExtractOptions|null  $options Options. The maximum number of files is ignored.
     *
     * @throws Exception\IO\Input\ChecksumException
     * @throws Exception\IO\Input\EntryNotFoundException
     * @throws Exception\IO\Input\FileCorruptedException
     * @throws Exception\IO\Input\FileEmptyException
     * @throws Exception\IO\Input\FileFormatNotSupportedException
     * @throws Exception\IO\Input\FileNotFoundException
     * @throws Exception\IO\Input\FileNotReadableException
     * @throws Exception\IO\Input\FileUnknownFormatException
     * @throws Exception\IO\Input\LimitExceededException
     * @throws Exception\IO\Input\PasswordException
     * @throws Exception\Method\OperationNotSupportedException There is no available method to select a file.
     *
     * @return resource Stream to read the file. There is nothing to delete after closing it.
     */
    public function readStream(
        string $source,
        string $name,
        ?FormatInterface $format = null,
        ?ExtractOptions $options = null
    ) {
        $entryOptions = ($options ?? new ExtractOptions())->forEntry($name);
        $this->checkChecksum($source, $options);
        [$formatChain, $isDetected] = $this->getFormatChain($source, $format);

        return $this->container->createExtractor()->openEntry($source, $name, $formatChain, $isDetected, $entryOptions);
    }

    /**
     * Checks that a file is the expected one. This is done before reading its contents for anything else.
     * @param string              $source  Compressed file.
     * @param ExtractOptions|null $options Options.
     *
     * @throws Exception\IO\Input\ChecksumException
     * @throws Exception\IO\Input\FileNotReadableException
     */
    private function checkChecksum(string $source, ?ExtractOptions $options): void
    {
        // if the file cannot be read, there is a specific exception later
        if (null === $options?->sha256 || !is_file($source) || !is_readable($source)) {
            return;
        }

        $checksum = hash_file('sha256', $source);
        if (false === $checksum) {
            throw new Exception\IO\Input\FileNotReadableException($source);
        }

        $expected = strtolower($options->sha256);
        if (!hash_equals($expected, $checksum)) {
            throw new Exception\IO\Input\ChecksumException($source, $expected, $checksum);
        }
    }

    /**
     * Checks a file and gets its format.
     * @param string               $source Compressed file.
     * @param FormatInterface|null $format Format, NULL to guess it.
     *
     * @return array{0: Format\FormatChainInterface, 1: bool} Format chain, and whether it was detected from the contents.
     */
    protected function getFormatChain(string $source, ?FormatInterface $format): array
    {
        $this->initializeIfNotInitialized();

        if (false === file_exists($source)) {
            throw new Exception\IO\Input\FileNotFoundException($source);
        }

        if (false === is_readable($source)) {
            throw new Exception\IO\Input\FileNotReadableException($source);
        }

        if (0 === filesize($source)) {
            throw new Exception\IO\Input\FileEmptyException($source);
        }

        $isDetected = false;
        if (null === $format) {
            [$formatChain, $isDetected] = $this->guessFormatChain($source);
        } else {
            $formatChain = new FormatChain([$format]);
        }

        if (false === $this->isFormatChainSupported($formatChain)) {
            $unsupportedFormats = $this->getSupportChecker()->getUnsupportedFormatsFromChain($formatChain);
            throw new Exception\IO\Input\FileFormatNotSupportedException($source, $unsupportedFormats[0]);
        }

        return [$formatChain, $isDetected];
    }

    /**
     * Guesses the format from the extension, or from the contents if the extension is unknown or wrong.
     * @param string $source Compressed file.
     *
     * @throws Exception\IO\Input\FileUnknownFormatException
     *
     * @return array{0: Format\FormatChainInterface, 1: bool} Format chain, and whether it was detected from the contents.
     */
    protected function guessFormatChain(string $source): array
    {
        $detector = new SignatureDetector();
        $detected = $detector->detect($source);

        try {
            $formatChain = $this->container->createFormatGuesser()->guess($source);
            if (null === $detected || !$detector->isContradiction($formatChain->getChainFormats()[0], $detected)) {
                return [$formatChain, false];
            }
        } catch (Exception\IO\Input\FileUnknownFormatException $e) {
            if (null === $detected) {
                throw $e;
            }
        }

        return [new FormatChain([$detected]), true];
    }

    /**
     * Extracts the compressed file and copies the files from the root directory
     * only if the compressed file contains a single directory.
     * @param string                 $file   Compressed file.
     * @param string                 $path   Destination path.
     * @param Format\FormatInterface $format Format.
     *
     * @throws Exception\IO\Input\ChecksumException
     * @throws Exception\IO\Input\FileEmptyException
     * @throws Exception\IO\Input\FileFormatNotSupportedException
     * @throws Exception\IO\Input\FileNotFoundException
     * @throws Exception\IO\Input\FileNotReadableException
     * @throws Exception\IO\Output\NotSingleDirectoryException
     * @throws Exception\IO\Output\TargetDirectoryNotWritableException
     *
     * @return bool
     */
    public function extractWithoutRootDirectory(
        string $file,
        string $path,
        ?FormatInterface $format = null,
        ?ExtractOptions $options = null
    ): bool {
        $this->initializeIfNotInitialized();

        // extract to a temporary place
        $privateDirectory = $this->filesystem->createPrivateDirectory(sys_get_temp_dir());
        $tempDirectory = $privateDirectory.DIRECTORY_SEPARATOR.'output';

        try {
            $this->extract($file, $tempDirectory, $format, $options);

            $files = iterator_to_array(new \FilesystemIterator($tempDirectory, \FilesystemIterator::SKIP_DOTS), false);
            if (1 !== count($files) || $files[0]->isLink() || !$files[0]->isDir()) {
                // it is not a compressed file with a single directory
                throw new Exception\IO\Output\NotSingleDirectoryException($file);
            }

            $this->moveDirectory($files[0]->getPathname(), $path);
        } finally {
            $this->filesystem->removeTemporaryDirectory($privateDirectory);
        }

        return true;
    }

    /**
     * Moves a directory, replacing the target if it exists.
     * @param string $source Source directory.
     * @param string $target Target directory.
     *
     * @throws Exception\IO\Output\TargetDirectoryNotWritableException
     */
    protected function moveDirectory(string $source, string $target): void
    {
        // on Windows the same directory may have several paths
        $workingDirectory = realpath((string) getcwd());
        if (false === getcwd() || $workingDirectory !== realpath($target)) {
            $this->filesystem->remove($target);
            $this->filesystem->rename($source, $target);

            return;
        }

        if (dirname($workingDirectory) === $workingDirectory) {
            // root directory
            throw new TargetDirectoryNotWritableException($workingDirectory);
        }

        // the working directory itself must be kept
        $this->filesystem->removeContents($workingDirectory);
        $this->filesystem->copyDirectory($source, $workingDirectory);
    }

    /**
     * Gets the file chooser.
     *
     * @return Chooser
     */
    public function getChooser(): Chooser
    {
        $this->initializeIfNotInitialized();

        return $this->container->createChooser();
    }

    /**
     * Checks whether the format is supported.
     * @param FormatInterface $format Format to be checked.
     *
     * @return boolean
     */
    public function isFormatSupported(FormatInterface $format): bool
    {
        $this->initializeIfNotInitialized();

        return $this->getSupportChecker()->isFormatSupported($format);
    }

    /**
     * Checks whether the format chain is supported.
     * @param FormatChainInterface $formatChain Format chain to be checked.
     *
     * @return boolean Returns TRUE If the chain is supported, FALSE otherwise.
     */
    protected function isFormatChainSupported(FormatChainInterface $formatChain): bool
    {
        $this->initializeIfNotInitialized();

        return $this->getSupportChecker()->isFormatChainSupported($formatChain);
    }

    /**
     * Disables a method.
     * @param string $methodName Method name (e.g. Method\Command\Unzip::getName()).
     *
     * @return $this
     */
    public function disableMethod(string $methodName): static
    {
        $this->disabledMethods[] = $methodName;
        $this->initialized = false;

        return $this;
    }

    /**
     * Enables a method, either disabled before or by default.
     * @param string $methodName Method name.
     *
     * @return $this
     */
    public function enableMethod(string $methodName): static
    {
        $this->disabledMethods = array_values(array_diff($this->disabledMethods, [$methodName]));
        $this->initialized = false;

        return $this;
    }

    /**
     * Disables a format.
     * @param  string  $formatName Format name (e.g. Format\Zip::getName()).
     * @return $this
     */
    public function disableFormat(string $formatName): static
    {
        $this->disabledFormats[] = $formatName;
        $this->initialized = false;

        return $this;
    }

    /**
     * Gets the file chooser.
     *
     * @return SupportCheckerInterface
     */
    public function getSupportChecker(): SupportCheckerInterface
    {
        $this->initializeIfNotInitialized();

        return $this->container->getSupportChecker();
    }
}
