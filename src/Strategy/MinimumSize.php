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

namespace Distill\Strategy;

use Distill\FileInterface;

/**
 * Minimum size strategy.
 *
 * The goal of this strategy is to try to use compressed files with better
 * compression ratio.
 *
 * @author Raul Fraile <raulfraile@gmail.com>
 */
class MinimumSize extends AbstractStrategy
{
    /**
     * {@inheritdoc}
     */
    public static function getName(): string
    {
        return 'minimum_size';
    }

    /**
     * {@inheritdoc}
     */
    protected function getPriorityValueForFile(FileInterface $file, array $methods): float
    {
        $formatChain = $file->getFormatChain();

        return $formatChain->getCompressionRatioLevel() + ($this->getMaxUncompressionSpeedFormatChain($formatChain, $methods) / 10);
    }
}
