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

/**
 * @implements \ArrayAccess<int, FormatInterface>
 * @implements \IteratorAggregate<int, FormatInterface>
 */
class FormatChain implements FormatChainInterface, \Countable, \ArrayAccess, \IteratorAggregate
{
    /**
     * Ordered list of the formats composing the format chain.
     * @var FormatInterface[] $formats
     */
    protected array $formats;

    /**
     * Constructor.
     * @param FormatInterface[] $formats
     */
    public function __construct(array $formats = [])
    {
        $this->formats = $formats;
    }

    /**
     * {@inheritdoc}
     */
    public function getChainFormats(): array
    {
        return $this->formats;
    }

    /**
     * {@inheritdoc}
     */
    public function count(): int
    {
        return count($this->formats);
    }

    /**
     * {@inheritdoc}
     */
    public function add(FormatInterface $format): static
    {
        $this->formats[] = $format;

        return $this;
    }

    /**
     * {@inheritdoc}
     */
    public function getCompressionRatioLevel(): int
    {
        // highest ratio level from all formats
        $maxLevel = FormatInterface::RATIO_LEVEL_LOWEST;

        foreach ($this->formats as $format) {
            $maxLevel = max($maxLevel, $format->getCompressionRatioLevel());
        }

        return $maxLevel;
    }

    /**
     * {@inheritdoc}
     */
    public function offsetExists(mixed $offset): bool
    {
        return isset($this->formats[$offset]);
    }

    /**
     * {@inheritdoc}
     */
    public function offsetGet(mixed $offset): mixed
    {
        return $this->formats[$offset];
    }

    /**
     * {@inheritdoc}
     */
    public function offsetSet(mixed $offset, mixed $value): void
    {
        $this->formats[$offset] = $value;
    }

    /**
     * {@inheritdoc}
     */
    public function offsetUnset(mixed $offset): void
    {
        unset($this->formats[$offset]);
    }

    /**
     * {@inheritdoc}
     *
     * @return \ArrayIterator<int, FormatInterface>
     */
    public function getIterator(): \ArrayIterator
    {
        return new \ArrayIterator($this->formats);
    }

    /**
     * {@inheritdoc}
     */
    public function isEmpty(): bool
    {
        return empty($this->formats);
    }
}
