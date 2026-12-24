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

namespace Distill\Extractor\Util;

/**
 * Basic filesystem operations. Symbolic links are never followed when removing or copying directories.
 */
class Filesystem
{
    /**
     * Creates a directory, and its parents, if it does not exist.
     * @param string $directory Directory.
     *
     * @throws \RuntimeException
     */
    public function mkdir(string $directory): void
    {
        if (!is_dir($directory) && !@mkdir($directory, 0777, true) && !is_dir($directory)) {
            throw $this->createException(sprintf('Could not create the directory "%s"', $directory));
        }
    }

    /**
     * Copies a file, keeping its permissions and modification date.
     * @param string $source Source file.
     * @param string $target Target file.
     *
     * @throws \RuntimeException
     */
    public function copy(string $source, string $target): void
    {
        if (!@copy($source, $target)) {
            throw $this->createException(sprintf('Could not copy "%s" to "%s"', $source, $target));
        }

        $this->copyAttributes($source, $target);
    }

    /**
     * Copies the contents of a directory into another one.
     * @param string $source Source directory.
     * @param string $target Target directory. It is created if it does not exist.
     *
     * @throws \RuntimeException
     */
    public function copyDirectory(string $source, string $target): void
    {
        $this->mkdir($target);

        foreach (new \FilesystemIterator($source, \FilesystemIterator::SKIP_DOTS) as $file) {
            $path = $file->getPathname();
            $targetPath = $target.DIRECTORY_SEPARATOR.$file->getFilename();

            if (is_link($path)) {
                $this->symlink(readlink($path), $targetPath);
            } elseif (is_dir($path)) {
                $this->copyDirectory($path, $targetPath);
                $this->copyAttributes($path, $targetPath);
            } else {
                $this->copy($path, $targetPath);
            }
        }
    }

    /**
     * Creates a symbolic link.
     * @param string $origin   Path the link points to.
     * @param string $location Location of the link.
     *
     * @throws \RuntimeException
     */
    public function symlink(string $origin, string $location): void
    {
        if (!@symlink($origin, $location)) {
            throw $this->createException(sprintf('Could not create the link "%s"', $location));
        }
    }

    /**
     * Removes a file, link or directory with its contents.
     * @param string $path Path.
     *
     * @throws \RuntimeException
     *
     * @return bool FALSE if there was nothing to remove, TRUE otherwise.
     */
    public function remove(string $path): bool
    {
        $path = rtrim($path, '/'.DIRECTORY_SEPARATOR);
        if ('' === $path || 1 === preg_match('/^[a-z]:$/i', $path)) {
            throw new \RuntimeException('Aborting an attempted deletion of the root directory');
        }

        if (is_dir($path) && !is_link($path)) {
            $this->removeContents($path);
            $removed = @rmdir($path);
        } elseif (file_exists($path) || is_link($path)) {
            // links to directories are removed with rmdir() on Windows
            $removed = @unlink($path) || ('\\' === DIRECTORY_SEPARATOR && @rmdir($path));
        } else {
            return false;
        }

        if (!$removed) {
            throw $this->createException(sprintf('Could not delete "%s"', $path));
        }

        return true;
    }

    /**
     * Removes the contents of a directory, but not the directory itself.
     * @param string $directory Directory.
     *
     * @throws \RuntimeException
     */
    public function removeContents(string $directory): void
    {
        // get the full list before removing anything
        $files = iterator_to_array(new \FilesystemIterator($directory, \FilesystemIterator::SKIP_DOTS), false);
        foreach ($files as $file) {
            $this->remove($file->getPathname());
        }
    }

    /**
     * Moves a file or directory, even across different partitions.
     * @param string $source Source path.
     * @param string $target Target path.
     *
     * @throws \RuntimeException
     */
    public function rename(string $source, string $target): void
    {
        if (@rename($source, $target)) {
            return;
        }

        // rename() does not support moving directories across partitions
        if (is_dir($source) && !is_link($source)) {
            $this->copyDirectory($source, $target);
            $this->copyAttributes($source, $target);
        } else {
            $this->copy($source, $target);
        }

        $this->remove($source);
    }

    private function copyAttributes(string $source, string $target): void
    {
        clearstatcache(true, $source);
        @touch($target, filemtime($source));
        @chmod($target, fileperms($source) & 0777);
        // touch() does not always clear the cached date
        clearstatcache(true, $target);
    }

    private function createException(string $message): \RuntimeException
    {
        $error = error_get_last();

        return new \RuntimeException(null === $error ? $message : $message.': '.$error['message']);
    }
}
