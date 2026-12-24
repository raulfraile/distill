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
 * Implementation of OptionsMethodInterface for methods whose extract() checks the guard.
 */
trait OptionsTrait
{
    /**
     * Checks the limits, NULL if there are not any options.
     * @var LimitGuard|null
     */
    protected ?LimitGuard $guard = null;

    /**
     * Options, NULL if there are not any.
     * @var ExtractOptions|null
     */
    protected ?ExtractOptions $options = null;

    /**
     * {@inheritdoc}
     */
    public function supportsOptions(FormatInterface $format, ExtractOptions $options): bool
    {
        // methods for a single file cannot select files, and their formats do not have passwords
        return !$options->hasFilters();
    }

    /**
     * {@inheritdoc}
     */
    public function extractWithOptions(
        string $file,
        string $target,
        FormatInterface $format,
        ExtractOptions $options,
        LimitGuard $guard
    ): bool {
        $this->guard = $guard;
        $this->options = $options;

        try {
            return $this->extract($file, $target, $format);
        } finally {
            $this->guard = null;
            $this->options = null;
        }
    }

    /**
     * Copies a stream, checking the limits.
     * @param resource $source
     * @param resource $destination
     *
     * @return int Number of bytes.
     */
    protected function copyStream($source, $destination): int
    {
        $bytes = 0;
        while (!feof($source) && false !== $data = fread($source, 65536)) {
            $this->guard?->addBytes(strlen($data));
            if (strlen($data) !== fwrite($destination, $data)) {
                throw new \RuntimeException('Failed to write the extracted file');
            }
            $bytes += strlen($data);
        }

        return $bytes;
    }
}
