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
use Distill\Method\MethodInterface;

class FormatNotSupportedInMethodException extends Exception
{
    /**
     * Method.
     * @var MethodInterface
     */
    protected MethodInterface $method;

    /**
     * Format.
     * @var FormatInterface
     */
    protected FormatInterface $format;

    /**
     * Constructor.
     * @param MethodInterface $method   Method
     * @param FormatInterface $format   Format
     * @param int             $code     Exception code
     * @param \Throwable      $previous Previous exception
     */
    public function __construct(MethodInterface $method, FormatInterface $format, int $code = 0, ?\Throwable $previous = null)
    {
        $this->method = $method;
        $this->format = $format;

        $message = sprintf('Method "%s" is not supported for format %s', $method->getName(), $format->getName());

        parent::__construct($message, $code, $previous);
    }

    /**
     * @return FormatInterface
     */
    public function getFormat(): FormatInterface
    {
        return $this->format;
    }

    /**
     * @return MethodInterface
     */
    public function getMethod(): MethodInterface
    {
        return $this->method;
    }
}
