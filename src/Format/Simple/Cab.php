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
 * A Cabinet file.
 *
 * Cabinet (or CAB) is an archive file format for Microsoft Windows that supports lossless
 * data compression and embedded digital certificates used for maintaining archive integrity.
 * Cabinet files have .cab file name extensions and are recognized by their first 4 bytes
 * MSCF. Cabinet files were known originally as Diamond files.
 *
 * @see http://en.wikipedia.org/wiki/Cabinet_%28file_format%29
 *
 * @author Raul Fraile <raulfraile@gmail.com>
 */
class Cab extends AbstractFormat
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
        return ['cab'];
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
            self::SAMPLE_REGULAR => self::getSampleFullPath('file.cab'),
        ];
    }
}
