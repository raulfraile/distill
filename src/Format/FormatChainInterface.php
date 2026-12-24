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

namespace Distill\Format;

interface FormatChainInterface
{
    /**
     * Gets the ordered list of chained formats.
     *
     * @return FormatInterface[]
     */
    public function getChainFormats(): array;

    /**
     * Checks whether the chain is empty or not.
     *
     * @return boolean TRUE when is empty, FALSE otherwise.
     */
    public function isEmpty(): bool;

    /**
     * Gets the compression ratio level for the whole chain.
     *
     * @return integer Compression ratio level (0: low, 10: high)
     */
    public function getCompressionRatioLevel(): int;

    /**
     * Gets the number of formats contained in the chain.
     *
     * @return int Number of formats.
     */
    public function count(): int;

    /**
     * Adds a new format to the chain.
     * @param FormatInterface $format Format to be added.
     *
     * @return $this
     */
    public function add(FormatInterface $format): static;
}
