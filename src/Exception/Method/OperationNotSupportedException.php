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

namespace Distill\Exception\Method;

use Distill\Format\FormatInterface;

/**
 * There is no available method for an operation, although there may be one to extract the format.
 */
class OperationNotSupportedException extends Exception
{
    /**
     * Constructor.
     * @param FormatInterface $format    Format.
     * @param string          $operation Operation, to complete the message.
     */
    public function __construct(protected FormatInterface $format, string $operation)
    {
        parent::__construct(sprintf('There is no available method to %s "%s" files', $operation, $format->getName()));
    }

    /**
     * Gets the format.
     *
     * @return FormatInterface
     */
    public function getFormat(): FormatInterface
    {
        return $this->format;
    }
}
