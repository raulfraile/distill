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

use Distill\Exception\IO\Input\FileCorruptedException;
use Distill\Exception\IO\Input\FileFormatNotSupportedException;
use Distill\Extractor\Util\Filesystem;
use Distill\Format\ComposedFormatInterface;
use Distill\Format\FormatChain;
use Distill\Format\FormatChainInterface;
use Distill\Format\FormatInterface;
use Distill\Format\Simple\Bz2;
use Distill\Format\Simple\Gz;
use Distill\Format\Simple\Lz;
use Distill\Format\Simple\Tar;
use Distill\Format\Simple\Xz;
use Distill\Format\Simple\Z;
use Distill\Format\Simple\Zst;
use Distill\Method\MethodInterface;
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
     * Extracts a compressed file of a given format.
     * @param string $source
     * @param string $target
     * @param FormatInterface $format
     *
     * @return bool
     */
    protected function extractFormat(string $source, string $target, FormatInterface $format): bool
    {
        $success = false;
        for ($i = 0, $methodsCount = count($this->methods); $i<$methodsCount && false === $success; $i++) {
            $method = $this->methods[$i];

            if ($method->isSupported() && $method->isFormatSupported($format)) {
                $success = $method->extract($source, $target, $format);
            }
        }

        if (false === $success && $format instanceof ComposedFormatInterface) {
            // there is no method for the whole format, but there may be for each part
            $success = $this->extractChain($source, $target, $format->getComposedFormats());
        }

        return $success;
    }

    /**
     * {@inheritdoc}
     */
    public function extract(string $source, string $target, FormatChainInterface $chainFormat): bool
    {
        $chainFormats = $chainFormat->getChainFormats();
        foreach ($chainFormats as $format) {
            if (false === $this->supportChecker->isFormatSupported($format)) {
                throw new FileFormatNotSupportedException($source, $format);
            }
        }

        try {
            // some commands run in the target directory, so relative paths cannot be used
            return $this->extractChain($this->getAbsolutePath($source), $this->getAbsolutePath($target), $chainFormats);
        } catch (FileCorruptedException $e) {
            if ($source === $e->getFilename()) {
                throw $e;
            }

            // it may be a temporary file, unknown for the user
            throw new FileCorruptedException($source, $e->getSeverity(), 0, $e);
        }
    }

    /**
     * Extracts a file whose format was detected from its contents. If it is a compressed tar file, its files
     * are extracted.
     * @param string          $source Source file.
     * @param string          $target Target directory.
     * @param FormatInterface $format Detected format.
     *
     * @throws FileCorruptedException
     * @throws FileFormatNotSupportedException
     *
     * @return bool
     */
    public function extractDetected(string $source, string $target, FormatInterface $format): bool
    {
        $source = $this->getAbsolutePath($source);
        $target = $this->getAbsolutePath($target);
        $tempDirectory = $target.DIRECTORY_SEPARATOR.uniqid('.distill-', true);

        try {
            // many commands and extensions need the right extension
            $this->filesystem->mkdir($tempDirectory);
            $link = $tempDirectory.DIRECTORY_SEPARATOR.basename($source).'.'.$format->getExtensions()[0];
            if (!@symlink($source, $link)) {
                $this->filesystem->copy($source, $link);
            }

            if (!$this->isCompressor($format)) {
                return $this->extract($link, $target, new FormatChain([$format]));
            }

            $outputDirectory = $tempDirectory.DIRECTORY_SEPARATOR.'output';
            if (!$this->extract($link, $outputDirectory, new FormatChain([$format]))) {
                return false;
            }

            $file = $this->findExtractedFile($outputDirectory) ?? throw new FileCorruptedException($source);
            if ((new SignatureDetector())->detect($file) instanceof Tar) {
                $this->filesystem->rename($file, $tempDirectory.DIRECTORY_SEPARATOR.'data.tar');

                return $this->extract($tempDirectory.DIRECTORY_SEPARATOR.'data.tar', $target, new FormatChain([new Tar()]));
            }

            $this->filesystem->rename($file, $target.DIRECTORY_SEPARATOR.basename($file));

            return true;
        } catch (FileCorruptedException $e) {
            throw new FileCorruptedException($source, $e->getSeverity(), 0, $e);
        } finally {
            $this->filesystem->remove($tempDirectory);
        }
    }

    /**
     * Checks whether a format compresses a single file.
     * @param FormatInterface $format Format.
     *
     * @return bool
     */
    protected function isCompressor(FormatInterface $format): bool
    {
        foreach ([Bz2::class, Gz::class, Lz::class, Xz::class, Z::class, Zst::class] as $class) {
            if ($format instanceof $class) {
                return true;
            }
        }

        return false;
    }

    /**
     * Extracts a file compressed several times.
     * @param string            $source  Source file.
     * @param string            $target  Target directory.
     * @param FormatInterface[] $formats Formats, starting from the outermost.
     *
     * @return bool
     */
    protected function extractChain(string $source, string $target, array $formats): bool
    {
        $lastFormat = array_pop($formats);
        $tempDirectories = [];

        try {
            foreach ($formats as $format) {
                $tempDirectory = $target.DIRECTORY_SEPARATOR.uniqid('.distill-', true);
                $tempDirectories[] = $tempDirectory;

                if (false === $this->extractFormat($source, $tempDirectory, $format)) {
                    return false;
                }

                $source = $this->findExtractedFile($tempDirectory) ?? throw new FileCorruptedException($source);
            }

            return $this->extractFormat($source, $target, $lastFormat);
        } finally {
            foreach ($tempDirectories as $directory) {
                $this->filesystem->remove($directory);
            }
        }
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
