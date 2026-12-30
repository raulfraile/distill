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

interface FormatInterface
{
    public const RATIO_LEVEL_LOWEST = 0;
    public const RATIO_LEVEL_LOW = 2;
    public const RATIO_LEVEL_MIDDLE = 5;
    public const RATIO_LEVEL_HIGH = 7;
    public const RATIO_LEVEL_HIGHEST = 10;

    public const SAMPLE_REGULAR = 0;

    /**
     * Gets the format key name.
     * @static
     *
     * @return string Format name
     */
    public static function getName(): string;

    /**
     * Gets the current class FQN.
     * @static
     *
     * @return string Current class FQN.
     */
    public static function getClass(): string;

    /**
     * Gets the compression ratio level for the format.
     *
     * @return integer Compression ratio level (0: low, 10: high)
     */
    public function getCompressionRatioLevel(): int;

    /**
     * Gets the list of extensions associated to the format.
     *
     * @return string[] List of extensions
     */
    public function getExtensions(): array;

    /**
     * Gets the list of samples that methods can used to test its support.
     *
     * @return string[] List of samples
     */
    public static function getSamples(): array;
}
