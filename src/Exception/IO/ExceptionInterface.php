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

namespace Distill\Exception\IO;

use Distill\Exception\ExceptionInterface as BaseExceptionInterface;

/**
 * IOException interface for file and input/output stream related exceptions thrown by the library.
 */
interface ExceptionInterface extends BaseExceptionInterface
{
}
