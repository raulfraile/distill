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

namespace Distill\Method;

use Distill\Entry;
use Distill\Format\FormatInterface;

/**
 * Method that can list the contents of a file without extracting it.
 */
interface ListMethodInterface extends MethodInterface
{
    /**
     * Lists the contents of a file.
     * @param string          $file   Compressed file.
     * @param FormatInterface $format Format, supported by the method.
     *
     * @return Entry[]
     */
    public function listEntries(string $file, FormatInterface $format): array;
}
