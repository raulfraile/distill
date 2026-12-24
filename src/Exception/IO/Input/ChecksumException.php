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
 * The checksum of the file is not the expected one, so it is damaged or it is a different file.
 */
class ChecksumException extends IOException
{
    /**
     * Constructor
     * @param string     $filename Filename
     * @param string     $expected Expected checksum
     * @param string     $actual   Checksum of the file
     * @param int        $code     Exception code
     * @param \Throwable $previous Previous exception
     */
    public function __construct(
        protected string $filename,
        protected string $expected,
        protected string $actual,
        int $code = 0,
        ?\Throwable $previous = null
    ) {
        $message = sprintf('The checksum of the file "%s" is "%s", instead of "%s"', $filename, $actual, $expected);

        parent::__construct($message, $code, $previous);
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
     * Gets the expected checksum.
     *
     * @return string
     */
    public function getExpectedChecksum(): string
    {
        return $this->expected;
    }

    /**
     * Gets the checksum of the file.
     *
     * @return string
     */
    public function getActualChecksum(): string
    {
        return $this->actual;
    }
}
