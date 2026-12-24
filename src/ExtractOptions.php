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

use Distill\Exception\InvalidArgumentException;

/**
 * Options to extract files.
 */
final class ExtractOptions
{
    /**
     * Constructor.
     * @param int|null       $maxSize  Maximum size of all the extracted files, in bytes.
     * @param int|null       $maxFiles Maximum number of extracted files, including directories and links.
     * @param int|float|null $maxRatio Maximum size of the extracted files, compared to the size of the compressed file.
     */
    public function __construct(
        public readonly ?int $maxSize = null,
        public readonly ?int $maxFiles = null,
        public readonly int|float|null $maxRatio = null
    ) {
        foreach (['maxSize' => $maxSize, 'maxFiles' => $maxFiles, 'maxRatio' => $maxRatio] as $name => $value) {
            if (null !== $value && !($value > 0)) {
                throw new InvalidArgumentException($name, 'It must be greater than zero');
            }
        }
    }

    /**
     * Checks whether there are not any options.
     *
     * @return bool
     */
    public function isEmpty(): bool
    {
        return null === $this->maxSize && null === $this->maxFiles && null === $this->maxRatio;
    }

    /**
     * Gets the maximum size of the files extracted from a file.
     * @param int $compressedSize Size of the compressed file.
     *
     * @return int|null Size in bytes, NULL if there is no limit.
     */
    public function getMaxExtractedSize(int $compressedSize): ?int
    {
        if (null === $this->maxRatio) {
            return $this->maxSize;
        }

        $size = $this->maxRatio * $compressedSize;

        return min($this->maxSize ?? PHP_INT_MAX, $size >= PHP_INT_MAX ? PHP_INT_MAX : (int) $size);
    }
}
