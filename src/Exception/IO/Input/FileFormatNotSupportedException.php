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
use Distill\Format\FormatInterface;

class FileFormatNotSupportedException extends IOException
{
    /**
     * Filename.
     * @var string
     */
    protected string $filename;

    /**
     * Format.
     * @var FormatInterface
     */
    protected FormatInterface $format;

    /**
     * Constructor
     * @param string          $filename Filename
     * @param FormatInterface $format   Format
     * @param int             $code     Exception code
     * @param \Throwable      $previous Previous exception
     */
    public function __construct(string $filename, FormatInterface $format, int $code = 0, ?\Throwable $previous = null)
    {
        $this->filename = $filename;
        $this->format = $format;

        $message = sprintf('There are no available methods to decompress format "%s"', $format->getName());

        parent::__construct($message, $code, $previous);
    }

    /**
     * Gets the empty filename.
     *
     * @return string Filename.
     */
    public function getFilename(): string
    {
        return $this->filename;
    }

    /**
     * @return FormatInterface
     */
    public function getFormat(): FormatInterface
    {
        return $this->format;
    }
}
