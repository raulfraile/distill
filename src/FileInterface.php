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

use Distill\Format\FormatChainInterface;

interface FileInterface extends \Stringable
{
    /**
     * Converts a file object into an string.
     *
     * @return string
     */
    public function __toString(): string;

    /**
     * Sets the file path.
     * @param string $path File path
     *
     * @return $this
     */
    public function setPath(string $path): static;

    /**
     * Gets the file path.
     *
     * @return string File path.
     */
    public function getPath(): string;

    /**
     * Sets the file format.
     * @param FormatChainInterface $formatChain Format chain.
     *
     * @return $this
     */
    public function setFormatChain(FormatChainInterface $formatChain): static;

    /**
     * Gets the file format.
     *
     * @return FormatChainInterface File format
     */
    public function getFormatChain(): FormatChainInterface;
}
