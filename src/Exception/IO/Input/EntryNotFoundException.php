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

namespace Distill\Exception\IO\Input;

use Distill\Exception\IO\Exception as IOException;

/**
 * The compressed file does not contain the requested file, or it is not a regular file.
 */
class EntryNotFoundException extends IOException
{
    /**
     * Constructor.
     * @param string          $filename Compressed file.
     * @param string          $entry    Name of the requested file.
     * @param int             $code     Exception code
     * @param \Throwable|null $previous Previous exception
     */
    public function __construct(
        protected string $filename,
        protected string $entry,
        int $code = 0,
        ?\Throwable $previous = null
    ) {
        parent::__construct(sprintf('"%s" does not contain a regular file named "%s"', $filename, $entry), $code, $previous);
    }

    /**
     * Gets the name of the compressed file.
     *
     * @return string Filename.
     */
    public function getFilename(): string
    {
        return $this->filename;
    }

    /**
     * Gets the name of the requested file.
     *
     * @return string
     */
    public function getEntry(): string
    {
        return $this->entry;
    }
}
