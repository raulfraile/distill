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

use Distill\ExtractOptions;
use Distill\Extractor\LimitGuard;
use Distill\Format\FormatInterface;

/**
 * Method that can extract files with options.
 */
interface OptionsMethodInterface extends MethodInterface
{
    /**
     * Checks whether the method supports all the given options.
     * @param FormatInterface $format  Format.
     * @param ExtractOptions  $options Options.
     *
     * @return bool
     */
    public function supportsOptions(FormatInterface $format, ExtractOptions $options): bool;

    /**
     * Extracts a file with options.
     * @param string          $file    Compressed file.
     * @param string          $target  Destination path.
     * @param FormatInterface $format  Format.
     * @param ExtractOptions  $options Options.
     * @param LimitGuard      $guard   Checks the limits. It must be used while the files are written.
     *
     * @return bool Returns TRUE when successful, FALSE otherwise
     */
    public function extractWithOptions(
        string $file,
        string $target,
        FormatInterface $format,
        ExtractOptions $options,
        LimitGuard $guard
    ): bool;
}
