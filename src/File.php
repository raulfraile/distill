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

class File implements FileInterface
{
    /**
     * File path.
     * @var string
     */
    protected string $path;

    /**
     * File format.
     * @var FormatChainInterface
     */
    protected FormatChainInterface $formatChain;

    /**
     * Constructor.
     * @param string               $path        File path.
     * @param FormatChainInterface $formatChain Format chain.
     */
    public function __construct(string $path, FormatChainInterface $formatChain)
    {
        $this->path = $path;
        $this->formatChain = $formatChain;
    }

    /**
     * {@inheritdoc}
     */
    public function __toString(): string
    {
        return $this->path;
    }

    /**
     * {@inheritdoc}
     */
    public function setPath(string $path): static
    {
        $this->path = $path;

        return $this;
    }

    /**
     * {@inheritdoc}
     */
    public function getPath(): string
    {
        return $this->path;
    }

    /**
     * {@inheritdoc}
     */
    public function setFormatChain(FormatChainInterface $formatChain): static
    {
        $this->formatChain = $formatChain;

        return $this;
    }

    /**
     * {@inheritdoc}
     */
    public function getFormatChain(): FormatChainInterface
    {
        return $this->formatChain;
    }
}
