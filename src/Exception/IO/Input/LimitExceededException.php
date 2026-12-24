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
 * The extracted files exceed one of the limits.
 */
class LimitExceededException extends IOException
{
    /**
     * Constructor
     * @param string     $filename Filename
     * @param int        $limit    Limit that was exceeded.
     * @param string     $unit     Unit of the limit: bytes or files.
     * @param int        $code     Exception code
     * @param \Throwable $previous Previous exception
     */
    public function __construct(
        protected string $filename,
        protected int $limit,
        protected string $unit,
        int $code = 0,
        ?\Throwable $previous = null
    ) {
        parent::__construct(sprintf('File "%s" exceeds the limit of %d %s', $filename, $limit, $unit), $code, $previous);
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
     * Gets the limit that was exceeded.
     *
     * @return int
     */
    public function getLimit(): int
    {
        return $this->limit;
    }

    /**
     * Gets the unit of the limit.
     *
     * @return string Either "bytes" or "files".
     */
    public function getUnit(): string
    {
        return $this->unit;
    }
}
