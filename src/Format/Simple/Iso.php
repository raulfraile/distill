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

namespace Distill\Format\Simple;

use Distill\Format\AbstractFormat;
use Distill\Format\FormatInterface;

class Iso extends AbstractFormat
{
    /**
     * {@inheritdoc}
     */
    public function getCompressionRatioLevel(): int
    {
        return FormatInterface::RATIO_LEVEL_LOWEST;
    }

    /**
     * {@inheritdoc}
     */
    public function getExtensions(): array
    {
        return ['iso'];
    }

    /**
     * {@inheritdoc}
     */
    public static function getClass(): string
    {
        return self::class;
    }

    /**
     * {@inheritdoc}
     */
    public static function getSamples(): array
    {
        return [
            self::SAMPLE_REGULAR => self::getSampleFullPath('file.iso'),
        ];
    }
}
