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

use Distill\Exception\IO\Input\LimitExceededException;

/**
 * Checks that the files extracted to a directory do not exceed the limits.
 */
class LimitGuard
{
    protected int $size = 0;

    protected int $files = 0;

    /**
     * Constructor.
     * @param string   $file      Compressed file, for the exceptions.
     * @param string   $directory Directory where the files are extracted. It should be empty.
     * @param int|null $maxSize   Maximum size in bytes, NULL if there is no limit.
     * @param int|null $maxFiles  Maximum number of files, NULL if there is no limit.
     */
    public function __construct(
        protected string $file,
        protected string $directory,
        protected ?int $maxSize,
        protected ?int $maxFiles
    ) {
    }

    /**
     * Gets the maximum size.
     *
     * @return int|null Size in bytes, NULL if there is no limit.
     */
    public function getMaxSize(): ?int
    {
        return $this->maxSize;
    }

    /**
     * Counts bytes before writing them.
     * @param int $size
     *
     * @throws LimitExceededException
     */
    public function addBytes(int $size): void
    {
        $this->size += $size;
        $this->check($this->size, $this->files);
    }

    /**
     * Checks bytes that are still in memory, without counting them.
     * @param int $size
     *
     * @throws LimitExceededException
     */
    public function checkBytes(int $size): void
    {
        $this->check($this->size + $size, $this->files);
    }

    /**
     * Counts a file before writing it.
     *
     * @throws LimitExceededException
     */
    public function addFile(): void
    {
        $this->files++;
        $this->check($this->size, $this->files);
    }

    /**
     * Checks a size and number of files.
     * @param int|float $size  A float if it does not fit in an integer.
     * @param int       $files
     *
     * @throws LimitExceededException
     */
    public function check(int|float $size, int $files): void
    {
        if (null !== $this->maxSize && $size > $this->maxSize) {
            throw new LimitExceededException($this->file, $this->maxSize, 'bytes');
        }

        if (null !== $this->maxFiles && $files > $this->maxFiles) {
            throw new LimitExceededException($this->file, $this->maxFiles, 'files');
        }
    }

    /**
     * Checks the files that are already in the directory. They may be changing.
     *
     * @throws LimitExceededException
     */
    public function checkDirectory(): void
    {
        clearstatcache();

        $size = 0;
        $files = 0;
        $links = [];
        $directories = [$this->directory];

        while (null !== $directory = array_pop($directories)) {
            foreach (@scandir($directory) ?: [] as $name) {
                $path = $directory.DIRECTORY_SEPARATOR.$name;
                if ('.' === $name || '..' === $name || false === $stat = @lstat($path)) {
                    continue;
                }

                $files++;
                if (0040000 === ($stat['mode'] & 0170000)) {
                    $directories[] = $path;
                } elseif ($stat['nlink'] < 2 || !isset($links[$stat['dev'].':'.$stat['ino']])) {
                    // the contents of a file with several hard links are only stored once
                    if ($stat['nlink'] > 1) {
                        $links[$stat['dev'].':'.$stat['ino']] = true;
                    }
                    $size += $stat['size'];
                }

                $this->check($size, $files);
            }
        }
    }
}
