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

/**
 * A RAR file.
 *
 * RAR is a proprietary archive file format that supports data compression, error
 * recovery and file spanning.
 *
 * @see http://en.wikipedia.org/wiki/RAR
 *
 * @author Raul Fraile <raulfraile@gmail.com>
 */
class Rar extends AbstractFormat
{
    /**
     * {@inheritdoc}
     */
    public function getCompressionRatioLevel(): int
    {
        return FormatInterface::RATIO_LEVEL_MIDDLE;
    }

    /**
     * {@inheritdoc}
     */
    public function getExtensions(): array
    {
        return ['rar', 'rev', 'r00', 'r01'];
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
            self::SAMPLE_REGULAR => self::getSampleFullPath('file.rar'),
        ];
    }
}
