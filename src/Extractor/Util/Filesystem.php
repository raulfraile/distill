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
        if (!is_dir($directory) && !@mkdir($directory, 0o777, true) && !is_dir($directory)) {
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

        foreach ($this->listDirectory($source) as $file) {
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
            $removed = @unlink($path);
            if (!$removed && '\\' === DIRECTORY_SEPARATOR) {
                // on Windows, links to directories are removed with rmdir(), and read-only files cannot be removed
                $removed = is_link($path) ? @rmdir($path) : @chmod($path, 0o666) && @unlink($path);
            }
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
        foreach ($this->listDirectory($directory) as $file) {
            $this->remove($file->getPathname());
        }
    }

    /**
     * Deletes a temporary directory, even if there are extracted directories without permissions to do it.
     * @param string $directory Directory.
     */
    public function removeTemporaryDirectory(string $directory): void
    {
        $this->makeAccessible($directory);
        $this->remove($directory);
    }

    /**
     * Creates a new directory with an unpredictable name, that other users cannot access.
     * @param string $parent Parent directory, which must exist.
     *
     * @throws \RuntimeException
     *
     * @return string Path.
     */
    public function createPrivateDirectory(string $parent): string
    {
        $directory = $parent.DIRECTORY_SEPARATOR.'.distill-'.bin2hex(random_bytes(10));
        // it fails if it already exists
        if (!@mkdir($directory, 0o700)) {
            throw $this->createException(sprintf('Could not create the directory "%s"', $directory));
        }

        return $directory;
    }

    /**
     * Makes safe the contents of a directory that has just been extracted, whatever the method did. Files get the owner
     * of the directory and lose the setuid and setgid bits, and devices, pipes and sockets are removed.
     * @param string        $directory  Directory.
     * @param \Closure|null $isExcluded Function that receives a relative path, and returns whether it must be removed.
     */
    public function secureContents(string $directory, ?\Closure $isExcluded = null): void
    {
        $owner = lstat($directory);
        $this->secureDirectory($directory, '', $owner['uid'], $owner['gid'], $isExcluded);
    }

    private function secureDirectory(string $directory, string $prefix, int $uid, int $gid, ?\Closure $isExcluded): void
    {
        $stat = lstat($directory);
        // some directories cannot be read, even by their owner
        $isAccessible = 0o700 === ($stat['mode'] & 0o700);
        if (!$isAccessible) {
            @chmod($directory, 0o700);
        }

        $isRemoved = false;
        foreach ($this->listDirectory($directory) as $file) {
            $path = $file->getPathname();
            $name = $prefix.$file->getFilename();
            $fileStat = lstat($path);
            $type = $fileStat['mode'] & 0o170000;

            // files, directories and links. Windows has other types, but they are not dangerous
            $isAllowed = in_array($type, [0o100000, 0o040000, 0o120000], true) || '\\' === DIRECTORY_SEPARATOR;
            if (!$isAllowed || (null !== $isExcluded && $isExcluded($name))) {
                $isRemoved = true;
                0o040000 === $type ? $this->removeTemporaryDirectory($path) : $this->remove($path);
                continue;
            }

            if ($fileStat['uid'] !== $uid) {
                @lchown($path, $uid);
                @lchgrp($path, $gid);
            }

            if (0o100000 === $type && 0 !== ($fileStat['mode'] & 0o6000)) {
                if (!@chmod($path, $fileStat['mode'] & 0o777)) {
                    throw $this->createException(sprintf('Could not change the permissions of "%s"', $path));
                }
            } elseif (0o040000 === $type) {
                $this->secureDirectory($path, $name.'/', $uid, $gid, $isExcluded);
            }
        }

        if ($isRemoved) {
            @touch($directory, $stat['mtime']);
        }
        if (!$isAccessible) {
            @chmod($directory, $stat['mode'] & 0o777);
        }
        clearstatcache(true, $directory);
    }

    /**
     * Moves the contents of a directory to another one, replacing the files that already exist.
     * @param string $source Source directory.
     * @param string $target Target directory.
     */
    public function moveContents(string $source, string $target): void
    {
        $this->mkdir($target);

        foreach ($this->listDirectory($source) as $file) {
            $path = $file->getPathname();
            $targetPath = $target.DIRECTORY_SEPARATOR.$file->getFilename();
            $isDirectory = is_dir($path) && !is_link($path);

            // links are replaced, as they could point to any other place
            if (is_link($targetPath) || (is_file($targetPath) && $isDirectory)) {
                $this->remove($targetPath);
            }

            if (!$isDirectory) {
                $this->rename($path, $targetPath);
                continue;
            }

            clearstatcache(true, $path);
            $permissions = fileperms($path) & 0o777;
            $modificationTime = filemtime($path);
            // moving a directory needs permission to write in it
            @chmod($path, $permissions | 0o700);

            if (is_dir($targetPath)) {
                $this->moveContents($path, $targetPath);
            } else {
                $this->rename($path, $targetPath);
            }

            @touch($targetPath, $modificationTime);
            @chmod($targetPath, $permissions);
            clearstatcache(true, $targetPath);
        }
    }

    /**
     * Gets the full list of files of a directory. It is closed before using the files, as they may change, and the system
     * limits the number of directories that can be open at the same time.
     * @param string $directory Directory.
     *
     * @return \SplFileInfo[]
     */
    private function listDirectory(string $directory): array
    {
        return iterator_to_array(new \FilesystemIterator($directory, \FilesystemIterator::SKIP_DOTS), false);
    }

    /**
     * Gives the owner access to a directory and all its subdirectories.
     * @param string $directory Directory.
     */
    private function makeAccessible(string $directory): void
    {
        if (is_link($directory) || !is_dir($directory)) {
            return;
        }

        @chmod($directory, 0o700);
        foreach ($this->listDirectory($directory) as $file) {
            $this->makeAccessible($file->getPathname());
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
        @chmod($target, fileperms($source) & 0o777);
        // touch() does not always clear the cached date
        clearstatcache(true, $target);
    }

    private function createException(string $message): \RuntimeException
    {
        $error = error_get_last();

        return new \RuntimeException(null === $error ? $message : $message.': '.$error['message']);
    }
}
